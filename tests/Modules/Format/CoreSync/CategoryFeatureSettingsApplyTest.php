<?php

declare(strict_types=1);

namespace Tests\Modules\Format\CoreSync;

use Aura\Sql\ExtendedPdo;
use Okay\Core\Config;
use Okay\Core\EntityFactory;
use Okay\Core\Languages;
use Okay\Core\Modules\Modules;
use Okay\Core\Settings;
use Okay\Entities\FeaturesEntity;
use Okay\Modules\Format\CoreSync\Core\Apply\CategoryFeatureSettingsProjection;
use Okay\Modules\Format\CoreSync\Core\Apply\CategoryFeatureSettingsResolver;
use Okay\Modules\Format\CoreSync\Core\Apply\CategoryFeatureSettingsStore;
use Okay\Modules\Format\CoreSync\Core\Apply\FeatureLifecycleLock;
use Okay\Modules\Format\CoreSync\Core\Apply\FilterSeoApplier;
use Okay\Modules\Format\CoreSync\Core\Apply\FilterSeoReport;
use Okay\Modules\Format\CoreSync\Core\Apply\FilterSeoRowValidator;
use Okay\Modules\Format\CoreSync\Core\Apply\FilterSeoSiteReader;
use Okay\Modules\Format\CoreSync\Core\Contract;
use Okay\Modules\Format\CoreSync\Core\Describer;
use Okay\Modules\Format\CoreSync\Core\Exceptions\CoreSyncException;
use Okay\Modules\Format\CoreSync\Core\Exceptions\ManifestException;
use Okay\Modules\Format\CoreSync\Core\FilterSeoCapability;
use Okay\Modules\Format\CoreSync\Core\ManifestValidator;
use Okay\Modules\Format\CoreSync\Core\NdjsonGzReader;
use Okay\Modules\Format\CoreSync\Core\ProductContentLanguageCatalog;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Tests\Modules\Format\CoreSync\Support\BuildsApplierEnv;
use Tests\Modules\Format\CoreSync\Support\FakeSeoFilterExchangeApi;

require_once __DIR__ . '/Support/BuildsApplierEnv.php';
require_once __DIR__ . '/Support/FakeSeoFilterExchangeApi.php';

final class CategoryFeatureSettingsApplyTest extends TestCase
{
    use BuildsApplierEnv;
    private $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/coresync-settings-' . bin2hex(random_bytes(8));
        mkdir($this->dir, 0700);
        $this->stagingDir = $this->dir;
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') as $file) {
            unlink($file);
        }
        rmdir($this->dir);
    }

    public function testProjectionAcceptsKeyOrderAndSeparatesEmptyNodeFromNoFile(): void
    {
        $setting = ['show_in_preview' => true, 'position' => 2, 'show_in_filter' => false, 'feature_external_id' => '45'];
        $manifest = $this->package(['12' => [$setting], '13' => []]);
        $projection = new CategoryFeatureSettingsProjection(new NdjsonGzReader());
        $mapped = $projection->prepare($manifest, $this->dir, $this->mappedIds());
        self::assertSame([
            10 => [['feature_id' => 75, 'position' => 2, 'show_in_filter' => false, 'show_in_preview' => true]],
            11 => [],
        ], $mapped);
        self::assertNull($projection->prepare(['files' => []], $this->dir, $this->mappedIds()));
        self::assertSame([], $projection->prepare($this->package([]), $this->dir, $this->mappedIds()));
    }

    public function testScopeCollisionsKeepPreviousGenerationInsteadOfOr(): void
    {
        $rule = ['feature_external_id' => '45', 'position' => 0, 'show_in_filter' => true, 'show_in_preview' => false];
        $map = $this->mappedIds(true);
        $projection = new CategoryFeatureSettingsProjection(new NdjsonGzReader());
        self::assertCount(1, $projection->prepare($this->package(['12' => [$rule], '13' => [$rule]]), $this->dir, $map));
        $this->expectException(ManifestException::class);
        $projection->prepare($this->package(['12' => [$rule], '13' => []]), $this->dir, $map);
    }

    public function testPresentDictionaryRowStillRequiresALocalMapping(): void
    {
        $rule = ['feature_external_id' => '45', 'position' => 0, 'show_in_filter' => true, 'show_in_preview' => false];
        $manifest = $this->package(['12' => [$rule]]);
        $projection = new CategoryFeatureSettingsProjection(new NdjsonGzReader());
        $this->expectException(ManifestException::class);
        $this->expectExceptionMessage('mapping missing for feature 45');
        $projection->prepare($manifest, $this->dir, static function (string $kind): ?int {
            return $kind === Contract::ENTITY_CATEGORY ? 10 : null;
        });
    }

    public function testV5FullPublishesAfterApplyAndReplayKeepsGeneration(): void
    {
        $rule = ['feature_external_id' => '45', 'position' => 3, 'show_in_filter' => true, 'show_in_preview' => true];
        $manifest = $this->full(['12' => [$rule], '13' => []]);
        [$env, $resolver, $store] = $this->environment();
        self::assertSame(Contract::STATUS_APPLIED, $this->runApply($env, $manifest)[0]);
        $categoryId = (int) $env->map->findOne(['entity_type' => 'category', 'external_id' => '12'])->local_id;
        $emptyId = (int) $env->map->findOne(['entity_type' => 'category', 'external_id' => '13'])->local_id;
        $featureId = (int) $env->map->findOne(['entity_type' => 'feature', 'external_id' => '45'])->local_id;
        self::assertSame([
            ['feature_id' => $featureId, 'position' => 3, 'show_in_filter' => true, 'show_in_preview' => true],
        ], $resolver->forCategory($categoryId));
        self::assertSame([], $resolver->forCategory($emptyId));
        self::assertSame(0, $env->feat->rows[$featureId]['in_filter'], 'Legacy flag is independent');
        self::assertSame(Contract::STATUS_APPLIED, $this->runApply($env, $manifest)[0]);
        self::assertSame(1, $store->writes);

        $manifest['snapshot_version']++;
        unset($manifest['category_feature_settings']);
        $manifest['files'] = array_values(array_filter($manifest['files'], static function (array $file): bool {
            return $file['name'] !== 'category-feature-settings.ndjson.gz';
        }));
        self::assertSame(Contract::STATUS_APPLIED, $this->runApply($env, $manifest)[0]);
        self::assertSame(1, $store->writes);

        $priceStock = array_replace($manifest, ['sync_mode' => 'price_stock', 'files' => []]);
        self::assertSame(Contract::STATUS_APPLIED, $this->runApply($env, $priceStock)[0]);
        self::assertSame(1, $store->writes);

        $empty = $this->full([]);
        $empty['snapshot_version'] = $manifest['snapshot_version'] + 1;
        self::assertSame(Contract::STATUS_APPLIED, $this->runApply($env, $empty)[0]);
        self::assertNull($resolver->forCategory($categoryId));
        self::assertNull($resolver->forCategory($emptyId));
        self::assertSame(2, $store->writes);
    }

    public function testInvalidReferenceKeepsProjectionWhileCatalogPricesStocksAndAbsentApply(): void
    {
        [$env, $resolver, $store] = $this->environment();
        $initial = $this->full(['12' => []]);
        $initial['files'][] = $this->catalog([1, 2, 3, 4, 5], '1000.00', 4);
        self::assertSame(Contract::STATUS_APPLIED, $this->runApply($env, $initial)[0]);
        $before = $resolver->active();
        $next = $this->full(['12' => [['feature_external_id' => '999', 'position' => 0,
            'show_in_filter' => true, 'show_in_preview' => false]]]);
        $next['snapshot_version']++;
        $next['files'][] = $this->catalog([1, 2, 3, 4], '1125.00', 8);
        $next['absent_policy'] = 'out_of_stock';
        [$status, $stats] = $this->runApply($env, $next);
        self::assertSame(Contract::STATUS_APPLIED, $status);
        self::assertStringContainsString('feature in category settings', $stats->toArray()['category_feature_settings']['warning']);
        self::assertSame(Contract::STATUS_HELD, $stats->toArray()['category_feature_settings']['status']);
        self::assertSame(1, $stats->deactivated);
        $retained = $env->map->findOne(['entity_type' => 'variant', 'external_id' => '1'])->local_id;
        $absent = $env->map->findOne(['entity_type' => 'variant', 'external_id' => '5'])->local_id;
        self::assertSame('1125.00', (string) $env->var->rows[$retained]['price']);
        self::assertSame(8, $env->var->rows[$retained]['stock']);
        self::assertSame(0, $env->var->rows[$absent]['stock']);
        self::assertSame($before, $resolver->active());
        self::assertSame(1, $store->writes);
        self::assertSame(Contract::STATUS_CANCELLED, $this->runApplyWithCancel($env, $next, static function (): bool {
            return true;
        })[0]);
        self::assertSame($before, $resolver->active());
        self::assertSame(1, $store->writes);
    }

    public function testCuratedListWithoutDictionaryOptionsDoesNotPublish(): void
    {
        [$env, $resolver, $store] = $this->environment();
        $initial = $this->full(['12' => []]);
        self::assertSame(Contract::STATUS_APPLIED, $this->runApply($env, $initial)[0]);
        $before = $resolver->active();
        $next = $this->full(['12' => [['feature_external_id' => '45', 'position' => 0,
            'show_in_filter' => true, 'show_in_preview' => false]]]);
        $next['snapshot_version']++;
        $feature = json_decode(trim(gzdecode(file_get_contents($this->dir . '/features.ndjson.gz'))), true);
        $feature['data']['option_records'] = [];
        $feature['data']['options'] = [];
        $feature['hash'] = FilterSeoRowValidator::canonicalHash($feature['data']);
        $next['files'][1] = $this->writeArchive('features.ndjson.gz', [json_encode($feature)]);
        try {
            $this->runApply($env, $next);
            self::fail('A list with no options is outside V5');
        } catch (ManifestException $e) {
            self::assertStringContainsString('curated option set empty', $e->getMessage());
        }
        self::assertSame($before, $resolver->active());
        self::assertSame(1, $store->writes);
    }

    public function testSeoReadsCandidateWithoutChangingStorefrontOrLeakingAfterError(): void
    {
        [, $resolver] = $this->environment();
        $resolver->publish(1, [10 => []]);
        $wanted = [['feature_id' => 75, 'position' => 0, 'show_in_filter' => true, 'show_in_preview' => false]];
        try {
            $resolver->withinProjection([10 => $wanted], function () use ($resolver, $wanted): void {
                self::assertSame([], $resolver->forCategory(10));
                self::assertSame($wanted, $resolver->forFilterSeo(10));
                throw new \LogicException('SEO error');
            });
            self::fail('The fixture must raise an exception');
        } catch (\LogicException $e) {
            self::assertSame('SEO error', $e->getMessage());
        }
        self::assertSame([], $resolver->forFilterSeo(10));
    }

    public function testFilterSeoFailureRetainsThePublishedPolicy(): void
    {
        [$env, $resolver, $store] = $this->environment();
        self::assertSame(Contract::STATUS_APPLIED, $this->runApply($env, $this->full(['12' => []]))[0]);
        $published = $resolver->active();
        $features = $this->createMock(FeaturesEntity::class);
        $features->method('findOne')->willReturn((object) ['visible' => 1, 'in_filter' => 0]);
        $features->method('getFeatureCategories')->willReturn([1]);
        $factory = $this->createMock(EntityFactory::class);
        $factory->method('get')->with(FeaturesEntity::class)->willReturn($features);
        $site = new FilterSeoSiteReader($factory, $this->createMock(ProductContentLanguageCatalog::class), $resolver);
        $categoryId = (int) $env->map->findOne(['entity_type' => 'category', 'external_id' => '12'])->local_id;
        $featureId = (int) $env->map->findOne(['entity_type' => 'feature', 'external_id' => '45'])->local_id;
        $seo = $this->createMock(FilterSeoApplier::class);
        $seo->method('hasFailures')->willReturn(true);
        $seen = [];
        $seo->expects(self::exactly(2))->method('apply')->willReturnCallback(static function () use ($site, $categoryId, $featureId, &$seen): array {
            $candidate = $site->featureFilterable($featureId, $categoryId);
            $seen[] = $candidate;
            $report = new FilterSeoReport();
            $report->add('landings', $candidate ? 'failed' : 'disabled');

            return $report->toArray();
        });
        $property = new \ReflectionProperty($env->applier, 'filterSeoApplier');
        $property->setAccessible(true);
        $property->setValue($env->applier, $seo);
        $next = $this->full(['12' => [['feature_external_id' => '45', 'position' => 0,
            'show_in_filter' => true, 'show_in_preview' => false]]]);
        $next['snapshot_version']++;
        $next['filter_seo'] = ['version' => '1.0.0'];
        [$status, $stats] = $this->runApply($env, $next);
        self::assertSame(Contract::STATUS_APPLIED, $status);
        self::assertSame([true, false], $seen);
        self::assertSame(0, $stats->filterSeo['landings']['failed']);
        self::assertSame(1, $stats->filterSeo['landings']['disabled']);
        self::assertStringContainsString('filter_seo failed', $stats->toArray()['category_feature_settings']['warning']);
        self::assertFalse($site->featureFilterable($featureId, $categoryId));
        self::assertSame($published, $resolver->active());
        self::assertSame(1, $store->writes);
    }

    public function testSeoRepeatKeepsUniqueReferenceEventsBeforeApplyingDisplayLimit(): void
    {
        $first = new FilterSeoReport();
        $first->issue('landings', '1', 'released');
        for ($id = 2; $id <= 52; $id++) {
            $first->issue('landings', (string) $id, 'adopted');
        }
        $first->issue('landings', '53', 'released');
        $first->issue('landings', '54', 'write_failed');
        $retry = new FilterSeoReport();
        $retry->issue('landings', '1', 'released');
        $retry->add('landings', 'released');
        $retry->add('landings', 'unchanged');
        $retry->add('landings', 'received');
        $retry->retainReferenceEvents($first);
        $retry->retainReferenceEvents($first);
        $report = $retry->toArray();
        self::assertSame(53, $report['issues_total']);
        self::assertCount(FilterSeoReport::MAX_ISSUES, $report['issues']);
        self::assertSame(2, $report['landings']['released']);
        self::assertSame(1, $report['landings']['unchanged']);
        self::assertSame(0, $report['landings']['adopted']);
        self::assertFalse($retry->hasFailures());
    }

    public function testSeoWriteFailureBeyondReportDisplayLimitIsStillDetected(): void
    {
        $report = new FilterSeoReport();
        for ($i = 1; $i <= FilterSeoReport::MAX_ISSUES; $i++) {
            $report->issue('landings', (string) $i, 'released');
        }
        $report->issue('landings', '501', 'write_failed');
        self::assertNotContains('write_failed', array_column($report->toArray()['issues'], 'code'));
        self::assertTrue($report->hasFailures());
    }

    public function testFullRemovesLandingAndFacetTogether(): void
    {
        [$env, $resolver, $store] = $this->environment();
        $initial = $this->full(['12' => [['feature_external_id' => '45', 'position' => 0,
            'show_in_filter' => true, 'show_in_preview' => false]]]);
        self::assertSame(Contract::STATUS_APPLIED, $this->runApply($env, $initial)[0]);
        $category = (int) $env->map->findOne(['entity_type' => 'category', 'external_id' => '12'])->local_id;
        $pages = new class {
            public $visible = [];

            public function find(array $filter): array
            {
                return $this->visible;
            }
        };
        $pages->visible = [(object) ['id' => 71]];
        $factory = $this->createMock(EntityFactory::class);
        $factory->method('get')->willReturn($pages);
        $modules = $this->createMock(Modules::class);
        $modules->method('isActiveModule')->with('Format', 'SeoFilter')->willReturn(true);
        $site = new FilterSeoSiteReader($factory, $this->createMock(ProductContentLanguageCatalog::class), $resolver, $modules);
        $seo = $this->createMock(FilterSeoApplier::class);
        $seo->expects(self::once())->method('apply')->willReturnCallback(static function (array $manifest) use ($resolver, $category, $pages): array {
            self::assertSame([], $resolver->forFilterSeo($category));
            self::assertNotEmpty($resolver->forCategory($category));
            self::assertSame(0, array_column($manifest['files'], 'rows', 'name')['filter-landings.ndjson.gz']);
            $pages->visible = [];
            $report = new FilterSeoReport();
            $report->add('landings', 'deleted');

            return $report->toArray();
        });
        foreach (['filterSeoApplier' => $seo, 'categoryFeatureSite' => $site] as $name => $value) {
            $field = new \ReflectionProperty($env->applier, $name);
            $field->setAccessible(true);
            $field->setValue($env->applier, $value);
        }
        $next = $this->full(['12' => []]);
        $next['snapshot_version']++;
        $next['filter_seo'] = ['version' => '1.0.0'];
        $next['files'][] = $this->writeArchive('filter-landings.ndjson.gz', []);
        $next['files'][] = $this->writeArchive('filter-meta.ndjson.gz', []);
        [$status, $stats] = $this->runApply($env, $next);
        self::assertSame(Contract::STATUS_APPLIED, $status);
        self::assertSame(1, $stats->filterSeo['landings']['deleted']);
        self::assertSame([], $resolver->forCategory($category));
        self::assertSame(2, $store->writes);
    }

    public function testCleanFirstFullCreatesLandingWithoutNativeRelations(): void
    {
        [$env, $resolver, $store] = $this->environment();
        $api = new FakeSeoFilterExchangeApi();
        $features = $this->createMock(FeaturesEntity::class);
        $features->method('findOne')->willReturn((object)['visible'=>1, 'in_filter'=>0]);
        $empty = new class { public function find(array $filter): array { return []; } };
        $factory = $this->createMock(EntityFactory::class);
        $factory->method('get')->willReturnCallback(static function(string $class) use($features,$empty) { return $class===FeaturesEntity::class?$features:$empty; });
        $languages = $this->createMock(ProductContentLanguageCatalog::class);
        $languages->method('localIdsByHrefLang')->willReturn(['ru'=>1,'uk'=>2]);
        $site = new FilterSeoSiteReader($factory,$languages,$resolver);
        $capability = $this->createMock(FilterSeoCapability::class);
        $capability->method('api')->willReturnCallback(static function()use($api,$env) {
            $feature = (int)$env->map->findOne(['entity_type'=>'feature','external_id'=>'45'])->local_id;
            $key=['entity_type'=>Contract::ENTITY_FEATURE_VALUE,'external_id'=>'45:9011'];
            if (!$env->map->findOne($key)) {
                $valueId=$env->fv->add(['feature_id'=>$feature,'value'=>'Steel']);
                $env->map->add($key+['local_id'=>$valueId,'applied_hash'=>'fixture']);
            }
            return $api;
        });
        $this->setSeoFixtures($env->applier,['filterSeoApplier'=>new FilterSeoApplier($capability,$site),'categoryFeatureSite'=>$site]);
        $rule=['feature_external_id'=>'45','position'=>0,'show_in_filter'=>true,'show_in_preview'=>false];
        $full=$this->full(['12'=>[$rule]]);
        $full['filter_seo']=['version'=>'1.0.0'];
        $row=json_decode(explode("\n",gzdecode(file_get_contents(__DIR__.'/fixtures/golden-filter-seo/full/filter-landings.ndjson.gz')))[0],true);
        $row['external_id']='41';$row['data']['category_external_id']='12';$row['data']['brand_external_id']=null;
        $row['data']['redirect_from']=[];$row['data']['slug']='first-full-landing';
        $row['data']['conditions'][0]['feature_external_id']='45';
        $row['hash']=FilterSeoRowValidator::canonicalHash($row['data']);
        $full['files'][]=$this->writeArchive('filter-landings.ndjson.gz',[json_encode($row,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)]);
        $full['files'][]=$this->writeArchive('filter-meta.ndjson.gz',[]);
        [$status,$stats]=$this->runApply($env,$full);
        self::assertSame(Contract::STATUS_APPLIED,$status);
        self::assertSame(1,$stats->filterSeo['landings']['created']);
        self::assertTrue($api->landingByExternal('41')['visible']);
        self::assertSame(1,$store->writes);
        self::assertSame(0,$stats->filterSeo['landings']['skipped']);
        [$status,$retry]=$this->runApply($env,$full);
        self::assertSame(Contract::STATUS_APPLIED,$status);
        self::assertSame(1,$retry->filterSeo['landings']['unchanged']);
        self::assertSame(1,$store->writes);
    }

    /** @dataProvider projectionOutcomes */
    public function testProjectionAppliesNewLandingsInSameFullUnlessHeld(bool $hold): void
    {
        [$env, $resolver, $store] = $this->environment();
        $rule = ['feature_external_id' => '45', 'position' => 0, 'show_in_filter' => true, 'show_in_preview' => false];
        $initial = $this->full(['12' => [$rule], '13' => []]);
        self::assertSame(Contract::STATUS_APPLIED, $this->runApply($env, $initial)[0]);
        $published = $resolver->active();
        $old = (int) $env->map->findOne(['entity_type' => 'category', 'external_id' => '12'])->local_id;
        $feature = (int) $env->map->findOne(['entity_type' => 'feature', 'external_id' => '45'])->local_id;
        $manual = new class {
            public $page;
            public $observeCandidate;

            public function find(array $filter): array
            {
                if (!isset($filter['source'])) {
                    ($this->observeCandidate)();
                }

                return $this->page->category_id === $filter['category_id'] ? [$this->page] : [];
            }

            public function bindFeatures(array $pages): array
            {
                return $pages;
            }
        };
        $api = new FakeSeoFilterExchangeApi();
        $manualId = $api->seedManualLanding('manual-landing', ['category_id' => $old]);
        $adopted = $api->seedManualLanding('material-13', ['category_id' => 2, 'brand_id' => 77,
            'redirect_from' => ['manual-history'], 'conditions' => [['feature_id' => 90, 'value_ids' => [91]]]]);
        $original = $api->getLanding($adopted);
        $existing = $api->seedManualLanding('existing-13', ['category_id' => 2, 'external_id' => '47']);
        $existingBeforeReplay = null;
        $manual->observeCandidate = static function () use ($api, $existing, &$existingBeforeReplay): void {
            $existingBeforeReplay = $api->getLanding($existing);
        };
        $env->map->add(['entity_type' => Contract::ENTITY_FILTER_LANDING, 'external_id' => '47', 'local_id' => $existing,
            'applied_hash' => 'existing', 'image_state' => null]);
        $released = $api->seedManualLanding('retired-landing', ['category_id' => $old, 'external_id' => '43']);
        $env->map->add(['entity_type' => Contract::ENTITY_FILTER_LANDING, 'external_id' => '43', 'local_id' => $released,
            'applied_hash' => 'fixture', 'image_state' => FilterSeoApplier::MAP_ADOPTED]);
        $manual->page = (object) ['id' => $manualId, 'category_id' => $old, 'brand_id' => null, 'features' => [
            (object) ['feature_id' => $feature, 'feature_value_id' => 1, 'feature_url' => 'material', 'value_url' => 'steel'],
        ]];
        $features = $this->createMock(FeaturesEntity::class);
        $features->method('findOne')->willReturn((object) ['visible' => 1]);
        $factory = $this->createMock(EntityFactory::class);
        $factory->method('get')->willReturnCallback(static function (string $class) use ($features, $manual) {
            return $class === FeaturesEntity::class ? $features : $manual;
        });
        $modules = $this->createMock(Modules::class);
        $modules->method('isActiveModule')->willReturn(true);
        $languages = $this->createMock(ProductContentLanguageCatalog::class);
        $languages->method('localIdsByHrefLang')->willReturn(['ru' => 1, 'uk' => 2]);
        $site = $this->siteReaderWithLandingCondition($factory, $languages, $resolver, $modules, $manualId, $feature);
        $capability = $this->createMock(FilterSeoCapability::class);
        $capability->method('api')->willReturnCallback(static function () use ($api, $env, $feature): FakeSeoFilterExchangeApi {
            // The exchange starts after dictionary application. Supply the site's existing option map.
            $key = ['entity_type' => Contract::ENTITY_FEATURE_VALUE, 'external_id' => '45:9011'];
            if (!$env->map->findOne($key)) {
                $valueId = $env->fv->add(['feature_id' => $feature, 'value' => 'Нержавеющая сталь']);
                $env->map->add($key + ['local_id' => $valueId, 'applied_hash' => 'fixture']);
            }

            return $api;
        });
        $this->setSeoFixtures($env->applier, [
            'filterSeoApplier' => new FilterSeoApplier($capability, $site),
            'categoryFeatureSite' => $site,
        ]);
        $next = $this->full(['12' => $hold ? [] : [$rule], '13' => [$rule]]);
        $next['snapshot_version']++;
        $next['filter_seo'] = ['version' => '1.0.0'];
        $golden = gzdecode(file_get_contents(__DIR__ . '/fixtures/golden-filter-seo/full/filter-landings.ndjson.gz'));
        $row = json_decode(explode("\n", $golden)[0], true);
        $row['data']['brand_external_id'] = null;
        $row['data']['redirect_from'] = [];
        $row['data']['conditions'][0]['feature_external_id'] = '45';
        $lines = [];
        foreach (['41' => 12, '42' => 13, '46' => 13, '47' => 13] as $id => $category) {
            $id = (string) $id;
            $row['external_id'] = $id;
            $row['data']['category_external_id'] = (string) $category;
            $row['data']['slug'] = ['41' => 'material-12', '42' => 'material-13', '46' => 'new-13', '47' => 'existing-13'][$id];
            $row['data']['adopt_existing'] = $id === '42';
            $row['hash'] = FilterSeoRowValidator::canonicalHash($row['data']);
            $lines[] = json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        $next['files'][] = $this->writeArchive('filter-landings.ndjson.gz', $lines);
        $next['files'][] = $this->writeArchive('filter-meta.ndjson.gz', []);
        [$status, $stats] = $this->runApply($env, $next);
        self::assertSame(Contract::STATUS_APPLIED, $status);
        if (!$hold) {
            self::assertSame(4, $stats->filterSeo['landings']['received']);
            self::assertSame(1, $stats->filterSeo['landings']['updated']);
            self::assertSame(2, $stats->filterSeo['landings']['created']);
            self::assertSame(1, $stats->filterSeo['landings']['adopted']);
            self::assertTrue($api->landingByExternal('46')['visible']);
            self::assertSame('42', $api->getLanding($adopted)['external_id']);
            self::assertSame(2, $store->writes);
            self::assertTrue($resolver->active()[2][0]['show_in_filter']);
            $next['snapshot_version']++;
            [$status, $retry] = $this->runApply($env, $next);
            self::assertSame(Contract::STATUS_APPLIED, $status);
            self::assertSame(0, $retry->filterSeo['landings']['created']);
            self::assertSame(0, $retry->filterSeo['landings']['adopted']);
            return;
        }
        self::assertNull($api->landingByExternal('46'));
        self::assertSame($original, $api->getLanding($adopted));
        self::assertNotContains('saveLanding:' . $adopted, $api->writes);
        self::assertTrue($api->getLanding($existing)['visible']);
        self::assertSame(0, $stats->filterSeo['landings']['disabled']);
        self::assertSame(0, $stats->filterSeo['landings']['deleted']);
        self::assertSame([], array_values(array_filter($env->map->writeLog, static function (array $write): bool {
            return $write['entity_type'] === Contract::ENTITY_FILTER_LANDING
                && in_array($write['external_id'], ['42', '46'], true);
        })));
        foreach (['42', '46'] as $id) {
            self::assertEmpty($env->map->findOne(['entity_type' => Contract::ENTITY_FILTER_LANDING, 'external_id' => $id]));
            self::assertContains(['file' => 'landings', 'external_id' => $id, 'code' => 'feature_not_filterable', 'ref' => '45'],
                $stats->filterSeo['issues']);
        }
        self::assertNull($api->getLanding($released)['external_id']);
        self::assertSame(['released:43'], array_values(array_map(static function (array $issue): string {
            return $issue['code'] . ':' . $issue['external_id'];
        }, array_filter($stats->filterSeo['issues'], static function (array $issue): bool {
            return in_array($issue['code'], FilterSeoReport::REFERENCE_CODES, true);
        }))));
        self::assertSame(1, $stats->filterSeo['landings']['released']);
        self::assertTrue($api->landingByExternal('41')['visible']);

        if ($hold) {
            self::assertStringContainsString('landing ' . $manualId, $stats->categoryFeatureSettings['warning']);
            self::assertSame(3, $stats->filterSeo['landings']['skipped']);
            self::assertSame($existingBeforeReplay, $api->getLanding($existing));
            self::assertSame($published, $resolver->active());
            self::assertSame(1, $store->writes);

            return;
        }

    }

    public function projectionOutcomes(): array
    {
        return ['held' => [true], 'published' => [false]];
    }

    public function testUnexpectedSeoFailureLogsCauseLocallyAndRetriesWithPublishedPolicy(): void
    {
        [$env, $resolver] = $this->environment();
        $details = 'adoption readback mismatch';
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning')->with(self::callback(static function (string $warning) use ($details): bool {
            return strpos($warning, 'RuntimeException') !== false && strpos($warning, $details) !== false;
        }));
        $calls = [];
        $seo = $this->createMock(FilterSeoApplier::class);
        $seo->method('apply')->willReturnCallback(static function () use ($resolver, $details, &$calls): array {
            $calls[] = $resolver->forFilterSeo(1);
            if (count($calls) === 1) {
                throw new \RuntimeException($details);
            }

            return (new FilterSeoReport())->toArray();
        });
        $this->setSeoFixtures($env->applier, ['filterSeoApplier' => $seo, 'logger' => $logger]);
        $manifest = $this->full(['12' => []]);
        $manifest['filter_seo'] = ['version' => '1.0.0'];
        [$status, $stats] = $this->runApply($env, $manifest);
        self::assertSame(Contract::STATUS_APPLIED, $status);
        self::assertSame('Unexpected category feature settings failure', $stats->categoryFeatureSettings['warning']);
        self::assertSame([[], null], $calls);
    }

    public function testPublicationFailureAlsoReappliesSeoToPublishedPolicy(): void
    {
        [$env, $resolver, $store] = $this->environment();
        self::assertSame(Contract::STATUS_APPLIED, $this->runApply($env, $this->full(['12' => []]))[0]);
        $published = $resolver->active();
        $category = (int) $env->map->findOne(['entity_type' => 'category', 'external_id' => '12'])->local_id;
        $store->rejectPublication = true;
        $calls = [];
        $lockHeld = false;
        $pdo = $this->createMock(ExtendedPdo::class);
        $pdo->method('fetchValue')->willReturnCallback(static function (string $sql) use (&$lockHeld) {
            if ($sql === 'SELECT DATABASE()') {
                return 'test_db';
            }
            $lockHeld = strpos($sql, 'GET_LOCK') !== false;

            return '1';
        });
        $seo = $this->createMock(FilterSeoApplier::class);
        $seo->method('apply')->willReturnCallback(static function () use ($resolver, $category, &$calls, &$lockHeld): array {
            $calls[] = [$resolver->forFilterSeo($category), $lockHeld];

            return (new FilterSeoReport())->toArray();
        });
        $this->setSeoFixtures($env->applier, ['filterSeoApplier' => $seo, 'featureLifecycleLock' => new FeatureLifecycleLock($pdo)]);
        $next = $this->full([]);
        $next['snapshot_version']++;
        $next['filter_seo'] = ['version' => '1.0.0'];
        [$status, $stats] = $this->runApply($env, $next);
        self::assertSame(Contract::STATUS_APPLIED, $status);
        self::assertSame('Publication rejected', $stats->categoryFeatureSettings['warning']);
        self::assertSame([[null, true], [[], true]], $calls);
        self::assertFalse($lockHeld);
        self::assertSame($published, $resolver->active());
    }

    public function testMediaExceptionAfterCandidateReappliesSeoAndPreservesOriginalError(): void
    {
        [$env, $resolver, $store] = $this->environment();
        $calls = [];
        $seo = $this->createMock(FilterSeoApplier::class);
        $seo->method('apply')->willReturnCallback(static function () use ($resolver, &$calls): array {
            $calls[] = $resolver->forFilterSeo(1);

            return (new FilterSeoReport())->toArray();
        });
        $this->setSeoFixtures($env->applier, ['filterSeoApplier' => $seo]);
        $env->csimg->rows[1] = ['id' => 1, 'product_local_id' => 1, 'product_external_id' => '1'];
        $manifest = $this->full(['12' => []]);
        $manifest['filter_seo'] = ['version' => '1.0.0'];
        $error = new \RuntimeException('media phase interrupted');
        $phase = [];
        try {
            $this->runApplyWithCancel($env, $manifest, static function () use (&$calls, $error, &$phase): bool {
                if ($calls !== []) {
                    $phase = array_column(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS), 'function');
                    throw $error;
                }

                return false;
            });
            self::fail('Expected the media exception');
        } catch (\RuntimeException $caught) {
            self::assertSame($error, $caught);
            self::assertContains('runImagesPhase', $phase);
        }
        self::assertSame([[], null], $calls);
        self::assertSame(0, $store->writes);
    }

    private function setSeoFixtures(object $applier, array $fixtures): void
    {
        foreach ($fixtures as $name => $value) {
            $property = new \ReflectionProperty($applier, $name);
            $property->setAccessible(true);
            $property->setValue($applier, $value);
        }
    }

    public function testOkay421SeoUsesNativeCategoryFacetWithoutCapabilityAndKeepsAvailability(): void
    {
        [, $resolver] = $this->environment();
        $config = $this->createMock(Config::class);
        $config->version = '4.2.1';
        $settings = $this->createMock(Settings::class);
        $settings->method('get')->with('format__filter_available_feature')->willReturn(81);
        $features = $this->createMock(FeaturesEntity::class);
        $features->expects(self::never())->method('findOne');
        $features->expects(self::exactly(3))->method('find')->willReturnCallback(static function (array $filter): array {
            self::assertSame(['id', 'category_id', 'in_filter', 'visible'], array_keys($filter));
            self::assertSame(1, $filter['in_filter']);
            self::assertSame(1, $filter['visible']);

            return $filter['category_id'] === 10 ? [(object) ['id' => $filter['id']]] : [];
        });
        $factory = $this->createMock(EntityFactory::class);
        $factory->method('get')->with(FeaturesEntity::class)->willReturn($features);
        $site = new FilterSeoSiteReader($factory, $this->createMock(ProductContentLanguageCatalog::class), $resolver,
            null, $config, $settings);
        self::assertTrue($site->featureFilterable(80, 10));
        self::assertFalse($site->featureFilterable(80, 11));
        $resolver->publish(1, [10 => []]);
        self::assertFalse($site->featureFilterable(80, 10));
        self::assertTrue($site->featureFilterable(81, 10));
    }

    public function testPublishedLandingBlocksRemovalOfItsFacet(): void
    {
        [, $resolver] = $this->environment();
        $landings = new class {
            public $queries = [];

            public function find(array $filter): array
            {
                $this->queries[] = $filter;

                return [(object) ['id' => 71]];
            }
        };
        $factory = $this->createMock(EntityFactory::class);
        $factory->method('get')->willReturn($landings);
        $modules = $this->createMock(Modules::class);
        $modules->method('isActiveModule')->with('Format', 'SeoFilter')->willReturn(true);
        $site = $this->siteReaderWithLandingCondition(
            $factory,
            $this->createMock(ProductContentLanguageCatalog::class),
            $resolver,
            $modules,
            71,
            75
        );
        $before = [10 => [['feature_id' => 75, 'show_in_filter' => true]]];
        $site->assertCategoryFeatureTransition($before, $before);
        try {
            $site->assertCategoryFeatureTransition($before, [10 => []]);
            self::fail('The visible landing needs its current facet');
        } catch (ManifestException $e) {
            self::assertStringContainsString('category 10, feature 75, landing 71', $e->getMessage());
        }
        self::assertSame([['category_id' => 10, 'visible' => 1]], $landings->queries);
    }

    private function siteReaderWithLandingCondition(
        EntityFactory $factory,
        ProductContentLanguageCatalog $languages,
        CategoryFeatureSettingsResolver $resolver,
        Modules $modules,
        int $pageId,
        int $featureId
    ): FilterSeoSiteReader {
        $site = $this->getMockBuilder(FilterSeoSiteReader::class)
            ->setConstructorArgs([$factory, $languages, $resolver, $modules])
            ->onlyMethods(['readLandingConditions'])
            ->getMock();
        $site->method('readLandingConditions')
            ->with([$pageId])
            ->willReturn([(object) ['page_id' => $pageId, 'feature_id' => $featureId, 'feature_value_id' => 1,
                'min' => '0.00', 'max' => '0.00']]);

        return $site;
    }

    public function testDescribeRequiresBothTheSwitchAndTheStore(): void
    {
        $languages = $this->createMock(ProductContentLanguageCatalog::class);
        $languages->method('hrefLangs')->willReturn(['ru']);
        foreach ([[false, false], [true, false], [false, true], [true, true]] as [$enabled, $ready]) {
            $settings = $this->createMock(Settings::class);
            $settings->method('get')->willReturnCallback(static function (string $key) use ($enabled, $ready) {
                return [
                    Contract::SETTINGS_KEY => ['storefront_base_url' => 'https://shop.example'],
                    CategoryFeatureSettingsResolver::ENABLED => $enabled,
                    CategoryFeatureSettingsResolver::READY => $ready,
                ][$key] ?? null;
            });
            $describer = new class($settings, new ManifestValidator(), $languages) extends Describer {
                protected function routePath(string $routeName, string $slugToken): string
                {
                    return '/' . $routeName . '/' . $slugToken;
                }
            };
            $capabilities = $describer->describe()['capabilities'];
            self::assertSame($enabled && $ready ? ['version' => '1.0.0'] : null,
                $capabilities['category_feature_settings'] ?? null);
        }
    }

    public function testManifestAcceptsOnlyV5FullWithMatchingFileAndMarker(): void
    {
        $validator = new ManifestValidator();
        $valid = $this->full([]);
        self::assertSame($valid, $validator->validate($validator->parse(json_encode($valid))));
        $withoutMarker = $valid;
        unset($withoutMarker['category_feature_settings']);
        $withoutFile = $valid;
        array_pop($withoutFile['files']);
        $legacy = json_decode(file_get_contents(__DIR__ . '/fixtures/golden/manifest.json'), true);
        $legacyMarked = $legacy + ['category_feature_settings' => ['version' => '1.0.0']];
        $legacyWithFile = $legacy;
        $legacyWithFile['files'][] = end($valid['files']);
        self::assertSame($legacy, $validator->validate($legacy));
        $invalid = [$withoutMarker, $withoutFile, $legacyMarked, $legacyWithFile, array_replace($valid, ['sync_mode' => 'price_stock']),
            array_replace($valid, ['category_feature_settings' => ['version' => '1.1.0']])];
        foreach ($invalid as $manifest) {
            try {
                $validator->validate($manifest);
                self::fail('Expected a rejected category feature settings manifest');
            } catch (ManifestException $e) {
                self::assertStringContainsString('category_feature_settings', $e->getMessage());
            }
        }
    }

    private function environment(): array
    {
        $languages = $this->createMock(Languages::class);
        $languages->method('getAllLanguages')->willReturn([
            (object) ['id' => 1, 'href_lang' => 'ru'], (object) ['id' => 2, 'href_lang' => 'uk'],
        ]);
        $languages->method('getLangId')->willReturn(1);
        $env = $this->buildEnv(['UAH' => 7], $languages);
        $settings = $this->createMock(Settings::class);
        $settings->method('get')->willReturnCallback(static function (string $key) {
            if ($key === Contract::SETTINGS_KEY) {
                return ['currency_map' => ['UAH' => 7], 'lang_id' => 1, 'source_instance' => 'i18n-fixture',
                    'channel_code' => 'site-a'];
            }
            return in_array($key, [CategoryFeatureSettingsResolver::ENABLED, CategoryFeatureSettingsResolver::READY], true)
                ? '1' : null;
        });
        $store = new class extends CategoryFeatureSettingsStore {
            public $writes = 0;
            public $rejectPublication = false;
            private $data = [];

            public function __construct()
            {
            }

            public function transaction(callable $apply): void
            {
                $before = $this->data; $writes = $this->writes;
                try { $apply(); }
                catch (\Throwable $e) { $this->data = $before; $this->writes = $writes; throw $e; }
            }

            public function generation(string $scope): ?array
            {
                return $this->data[$scope] ?? null;
            }

            public function publish(string $scope, int $version, array $categories): void
            {
                if ($this->rejectPublication) {
                    throw new CoreSyncException('Publication rejected');
                }
                $value = ['version' => $version, 'categories' => $categories];
                if ($this->generation($scope) !== $value) {
                    $this->data[$scope] = $value;
                    ++$this->writes;
                }
            }
        };
        $resolver = new CategoryFeatureSettingsResolver($settings, $store);
        foreach (['settings' => $settings, 'categoryFeatureSettings' => $resolver] as $name => $value) {
            $field = new \ReflectionProperty($env->applier, $name);
            $field->setAccessible(true);
            $field->setValue($env->applier, $value);
        }

        return [$env, $resolver, $store];
    }

    private function full(array $settings): array
    {
        $package = $this->package($settings);
        $base = json_decode(file_get_contents(__DIR__ . '/fixtures/golden-filter-seo/full/manifest.json'), true);
        unset($base['filter_seo']);
        $files = $package['files'];
        $categories = [];
        foreach (['12', '13'] as $id) {
            $categories[] = json_encode(['external_id' => $id, 'hash' => hash('sha256', $id), 'data' => [
                'parent_external_id' => null, 'position' => 0, 'is_active' => true,
                'source_identity' => ['namespace' => 'okaysat', 'instance' => 'i18n-fixture', 'entity' => 'category', 'id' => $id],
                'translations' => [
                    ['language' => 'ru', 'name' => 'Category ' . $id, 'slug' => 'category-' . $id],
                    ['language' => 'uk', 'name' => 'Category ' . $id, 'slug' => 'category-' . $id],
                ],
                'image' => null,
            ]]);
        }
        $files[0] = $this->writeArchive('categories.ndjson.gz', $categories);
        $features = gzdecode(file_get_contents(__DIR__ . '/fixtures/golden-filter-seo/full/features.ndjson.gz'));
        $feature = json_decode(explode("\n", $features)[0], true);
        $feature['external_id'] = '45';
        $feature['data']['type'] = 'list';
        $feature['data']['filterable'] = false;
        $feature['hash'] = FilterSeoRowValidator::canonicalHash($feature['data']);
        $files[1] = $this->writeArchive('features.ndjson.gz', [json_encode($feature, JSON_UNESCAPED_UNICODE)]);

        return array_replace($base, $package, ['channel_code' => 'site-a', 'snapshot_version' => 2, 'files' => $files]);
    }

    private function catalog(array $ids, string $price, int $stock): array
    {
        $fixture = file_get_contents(__DIR__ . '/fixtures/golden-variant-old-price/full/products-0001.ndjson.gz');
        $row = json_decode(explode("\n", gzdecode($fixture))[0], true);
        $lines = [];
        foreach ($ids as $id) {
            $variant = $row['data']['variants'][0];
            unset($variant['old_price']);
            $variant['external_id'] = (string) $id;
            $variant['source_identity']['instance'] = 'i18n-fixture';
            $variant['source_identity']['id'] = (string) (100 + $id);
            $variant['sku'] = 'SKU-' . $id;
            $variant['price']['amount'] = $price;
            $variant['stock'] = $stock;
            $data = $row['data'];
            $data['brand_external_id'] = null;
            $data['categories']['primary'] = '12';
            $data['source_identity']['instance'] = 'i18n-fixture';
            $data['source_identity']['id'] = (string) (200 + $id);
            $data['slug'] = 'catalog-product-' . $id;
            $data['variants'] = [$variant];
            $data['translations'][] = array_replace($data['translations'][0], ['language' => 'uk']);
            $lines[] = json_encode(['external_id' => (string) $id,
                'hash' => FilterSeoRowValidator::canonicalHash($data), 'data' => $data]);
        }

        return $this->writeArchive('products-0001.ndjson.gz', $lines);
    }

    private function writeArchive(string $name, array $lines): array
    {
        $compressed = gzencode(implode("\n", $lines) . "\n");
        file_put_contents($this->dir . '/' . $name, $compressed);

        return ['name' => $name, 'rows' => count($lines), 'sha256' => hash('sha256', $compressed), 'bytes' => strlen($compressed)];
    }

    private function mappedIds(bool $collapse = false): callable
    {
        return static function (string $kind, string $external) use ($collapse): ?int {
            if ($kind === Contract::ENTITY_CATEGORY) {
                return $external === '12' || $collapse ? 10 : 11;
            }
            return $external === '45' ? 75 : null;
        };
    }

    private function package(array $rows): array
    {
        $files = [];
        foreach (['categories' => ['12', '13'], 'features' => ['45']] as $file => $ids) {
            $body = '';
            foreach ($ids as $id) {
                $body .= json_encode(['external_id' => $id, 'hash' => str_repeat('a', 64), 'data' => ['type' => 'list']]) . "\n";
            }
            $name = $file . '.ndjson.gz';
            file_put_contents($this->dir . '/' . $name, gzencode($body));
            $files[] = ['name' => $name];
        }
        $body = '';
        foreach ($rows as $id => $features) {
            $canonical = array_map(static function (array $item): array {
                ksort($item);
                return $item;
            }, $features);
            $body .= json_encode(['data' => ['features' => $features], 'external_id' => (string) $id,
                'hash' => hash('sha256', json_encode(['features' => $canonical], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE))]) . "\n";
        }
        $name = 'category-feature-settings.ndjson.gz';
        $archive = gzencode($body);
        file_put_contents($this->dir . '/' . $name, $archive);
        $files[] = ['name' => $name, 'rows' => count($rows), 'sha256' => hash('sha256', $archive), 'bytes' => strlen($archive)];

        return ['schema_version' => '5.0.0', 'sync_mode' => 'full',
            'category_feature_settings' => ['version' => '1.0.0'], 'files' => $files];
    }
}
