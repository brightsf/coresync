<?php

declare(strict_types=1);

namespace Tests\Modules\Format\CoreSync;

use Okay\Core\EntityFactory;
use Okay\Core\Languages;
use Okay\Core\Settings;
use Okay\Modules\Format\CoreSync\Core\Apply\FeatureValueTranslit;
use Okay\Entities\BrandsEntity;
use Okay\Entities\CategoriesEntity;
use Okay\Entities\FeaturesEntity;
use Okay\Entities\FeaturesValuesEntity;
use Okay\Entities\ImagesEntity;
use Okay\Entities\ProductsEntity;
use Okay\Entities\VariantsEntity;
use Okay\Modules\Format\CoreSync\Core\Apply\Applier;
use Okay\Modules\Format\CoreSync\Core\Apply\ApplyStats;
use Okay\Modules\Format\CoreSync\Core\Apply\FilterSeoRowValidator;
use Okay\Modules\Format\CoreSync\Core\Apply\V5AdoptionPlan;
use Okay\Modules\Format\CoreSync\Core\Contract;
use Okay\Modules\Format\CoreSync\Core\Exceptions\ManifestException;
use Okay\Modules\Format\CoreSync\Core\NdjsonGzReader;
use Okay\Modules\Format\CoreSync\Core\ProductContentLanguageCatalog;
use Okay\Modules\Format\CoreSync\Core\ProductV3Validator;
use Okay\Modules\Format\CoreSync\Entities\CoreSyncCategoryImagesEntity;
use Okay\Modules\Format\CoreSync\Entities\CoreSyncImagesEntity;
use Okay\Modules\Format\CoreSync\Entities\CoreSyncMapEntity;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Tests\Modules\Format\CoreSync\Support\BrandsEntityStub;
use Tests\Modules\Format\CoreSync\Support\CategoriesEntityStub;
use Tests\Modules\Format\CoreSync\Support\CoreSyncCategoryImagesEntityStub;
use Tests\Modules\Format\CoreSync\Support\CoreSyncImagesEntityStub;
use Tests\Modules\Format\CoreSync\Support\FeaturesEntityStub;
use Tests\Modules\Format\CoreSync\Support\ImagesEntityStub;
use Tests\Modules\Format\CoreSync\Support\InMemoryCheckpointStore;
use Tests\Modules\Format\CoreSync\Support\MapEntityStub;
use Tests\Modules\Format\CoreSync\Support\ProductsEntityStub;
use Tests\Modules\Format\CoreSync\Support\RedirectsEntityStub;
use Tests\Modules\Format\CoreSync\Support\VariantsEntityStub;

require_once __DIR__ . '/Support/ApplierStubs.php';
require_once __DIR__ . '/Support/InMemoryCheckpointStore.php';

/**
 * A created option value is named by the snapshot base value, which is written in the manifest
 * language. The adoption plan, its source checks and the value writer must use that one base, while
 * the Russian display stays the RU label of the value.
 */
final class V5OptionBaseLanguageApplyTest extends TestCase
{
    private const RU = 'Душевая кабина';
    private const UK = 'Душова кабіна';
    private const PARENT_ID = 75;
    private const LANG_IDS = ['ru' => 1, 'uk' => 2];

    /** @var string */
    private $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/coresync-v5-base-' . bin2hex(random_bytes(8));
        mkdir($this->dir, 0700);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->dir);
    }

    public function testUkrainianManifestSharedGroupCreatesOneValueFromUkrainianBase(): void
    {
        $env = $this->environment($this->sharedGroupPlan(['option_base_language' => 'uk']));

        self::assertSame(Contract::STATUS_APPLIED, $this->apply($env, $this->manifest('uk')));
        $this->assertOneCreatedValue($env, self::UK);

        // Replay passes the existing-group target check on the same Ukrainian base.
        self::assertSame(Contract::STATUS_APPLIED, $this->apply($env, $this->manifest('uk', 2)));
        $this->assertOneCreatedValue($env, self::UK);
    }

    public function testUkrainianManifestLegacyCreateGroupCreatesOneValueFromUkrainianBase(): void
    {
        $env = $this->environment($this->legacyGroupPlan(['option_base_language' => 'uk']));

        self::assertSame(Contract::STATUS_APPLIED, $this->apply($env, $this->manifest('uk', 1, true)));
        $this->assertOneCreatedValue($env, self::UK, ['101:9011', '101:9013']);

        self::assertSame(Contract::STATUS_APPLIED, $this->apply($env, $this->manifest('uk', 2, true)));
        $this->assertOneCreatedValue($env, self::UK, ['101:9011', '101:9013']);
    }

    public function testRussianManifestSharedGroupKeepsRussianBase(): void
    {
        $env = $this->environment($this->sharedGroupPlan());

        self::assertSame(Contract::STATUS_APPLIED, $this->apply($env, $this->manifest('ru')));
        $this->assertOneCreatedValue($env, self::RU);
        self::assertSame(Contract::STATUS_APPLIED, $this->apply($env, $this->manifest('ru', 2)));
        $this->assertOneCreatedValue($env, self::RU);
    }

    public function testRussianManifestLegacyCreateGroupKeepsRussianBase(): void
    {
        $env = $this->environment($this->legacyGroupPlan());

        self::assertSame(Contract::STATUS_APPLIED, $this->apply($env, $this->manifest('ru', 1, true)));
        $this->assertOneCreatedValue($env, self::RU, ['101:9011', '101:9013']);
    }

    public function testDeclaredBaseLanguageMustBeTheManifestLanguage(): void
    {
        $env = $this->environment($this->sharedGroupPlan(['option_base_language' => 'uk']));

        $this->expectException(ManifestException::class);
        $this->expectExceptionMessage('v5 adoption option base language differs from manifest language');
        $this->apply($env, $this->manifest('ru'));
    }

    public function testLegacyPlanWithoutBaseLanguageCannotCreateBilingualValueOnUkrainianManifest(): void
    {
        $env = $this->environment($this->sharedGroupPlan());

        $this->expectException(ManifestException::class);
        $this->expectExceptionMessage('v5 adoption created option needs option_base_language for the manifest language');
        $this->apply($env, $this->manifest('uk'));
    }

    public function testPinnedOptionOnUkrainianManifestKeepsItsTargetAndTranslit(): void
    {
        $plan = $this->basePlan([
            $this->pinnedOption('101:9011', 500),
            $this->pinnedOption('102:9022', 500),
        ], ['option_base_language' => 'uk']);
        $env = $this->environment($plan);
        $env->fv->seed(500, self::PARENT_ID, 'pinned-legacy-slug', ['ru' => self::RU, 'uk' => self::UK]);
        $env->map->add(['entity_type' => Contract::ENTITY_FEATURE_VALUE, 'external_id' => '101:9011',
            'local_id' => 500, 'applied_hash' => null]);

        self::assertSame(Contract::STATUS_APPLIED, $this->apply($env, $this->manifest('uk')));
        self::assertSame([], array_values(array_filter($env->fv->addCalls, static function (array $add): bool {
            return in_array($add['value'], [self::RU, self::UK], true);
        })));
        self::assertSame('pinned-legacy-slug', $env->fv->rows[500]['translit']);
        self::assertSame(['ru' => self::RU, 'uk' => self::UK], $env->fv->labelsOf(500));
        foreach (['101:9011', '102:9022'] as $key) {
            self::assertSame(500, (int) $env->map->findOne([
                'entity_type' => Contract::ENTITY_FEATURE_VALUE, 'external_id' => $key,
            ])->local_id);
        }
    }

    public function testPlanSlotsUseTheDeclaredBaseLanguage(): void
    {
        // Two groups on one physical parent: Russian labels differ, Ukrainian base translit is shared.
        $uk = $this->planWithTwoGroups('Кран', 'Крана', 'Кран', 'Кран', 'uk');
        try {
            $this->loadPlan($uk);
            self::fail('Ukrainian base slots must collide');
        } catch (ManifestException $e) {
            self::assertSame('v5 adoption new-option groups collide physically', $e->getMessage());
        }

        // Russian labels share a translit, Ukrainian bases do not: a Ukrainian plan is valid.
        $this->loadPlan($this->planWithTwoGroups('Кран', 'Кран', 'Кран', 'Крани', 'uk'));
        try {
            $this->loadPlan($this->planWithTwoGroups('Кран', 'Кран', 'Кран', 'Крани', null));
            self::fail('Russian base slots must collide');
        } catch (ManifestException $e) {
            self::assertSame('v5 adoption new-option groups collide physically', $e->getMessage());
        }
        $this->addToAssertionCount(1);
    }

    public function testPlanRejectsUnknownBaseLanguage(): void
    {
        $this->expectException(ManifestException::class);
        $this->expectExceptionMessage('v5 adoption plan header invalid');
        $this->loadPlan($this->sharedGroupPlan(['option_base_language' => 'en']));
    }

    // ------------------------------------------------------------------ fixtures

    private function assertOneCreatedValue(object $env, string $base, array $keys = ['101:9011', '102:9022']): void
    {
        $created = array_values(array_filter($env->fv->rows, static function (array $row) use ($env): bool {
            return (int) $row['feature_id'] === self::PARENT_ID
                && array_intersect($env->fv->labelsOf((int) $row['id']), [self::RU, self::UK]) !== [];
        }));
        self::assertCount(1, $created);
        $id = (int) $created[0]['id'];
        self::assertSame(FeatureValueTranslit::fromValue($base), $created[0]['translit']);
        self::assertSame(['ru' => self::RU, 'uk' => self::UK], $env->fv->labelsOf($id));
        foreach ($keys as $key) {
            self::assertSame($id, (int) $env->map->findOne([
                'entity_type' => Contract::ENTITY_FEATURE_VALUE, 'external_id' => $key,
            ])->local_id);
        }
    }

    private function sharedGroupPlan(array $header = []): array
    {
        return $this->basePlan([
            $this->createdOption('101:9011', ['share_create_group' => 'shower']),
            $this->createdOption('102:9022', ['share_create_group' => 'shower']),
        ], $header);
    }

    private function legacyGroupPlan(array $header = []): array
    {
        return $this->basePlan([
            $this->createdOption('101:9011', ['create_group' => 'shower']),
            $this->createdOption('101:9013', ['create_group' => 'shower']),
        ], $header);
    }

    private function planWithTwoGroups(string $ruA, string $ruB, string $ukA, string $ukB, ?string $base): array
    {
        $options = [];
        foreach ([['101:9011', 'a', $ruA, $ukA], ['102:9022', 'a', $ruA, $ukA],
            ['101:9012', 'b', $ruB, $ukB], ['102:9021', 'b', $ruB, $ukB]] as [$key, $group, $ru, $uk]) {
            $labels = ['ru' => $ru, 'uk' => $uk];
            $options[] = ['key' => $key, 'local_id' => null, 'expected_source' => $labels,
                'expected_target' => null, 'display' => $labels, 'share_create_group' => $group];
        }

        return $this->basePlan($options, $base === null ? [] : ['option_base_language' => $base]);
    }

    private function createdOption(string $key, array $group): array
    {
        $labels = ['ru' => self::RU, 'uk' => self::UK];

        return ['key' => $key, 'local_id' => null, 'expected_source' => $labels, 'expected_target' => null,
            'display' => $labels] + $group;
    }

    private function pinnedOption(string $key, int $localId): array
    {
        $labels = ['ru' => self::RU, 'uk' => self::UK];

        return ['key' => $key, 'local_id' => $localId, 'expected_source' => $labels,
            'expected_target' => ['id' => $localId, 'feature_id' => self::PARENT_ID] + $labels
                + ['translit' => 'pinned-legacy-slug', 'owner_keys' => ['101:9011']],
            'display' => $labels];
    }

    private function basePlan(array $options, array $header): array
    {
        $parents = [];
        foreach (['101', '102'] as $source) {
            $parents[] = [
                'source_id' => $source,
                'local_id' => self::PARENT_ID,
                'expected_source' => ['ru' => 'Тип изделия', 'uk' => 'Тип виробу', 'type' => 'select', 'unit' => null],
                'expected_target' => ['id' => self::PARENT_ID, 'external_id' => '', 'url' => 'tip',
                    'owner_source_ids' => [], 'ru' => 'Тип', 'uk' => 'Тип'],
                'display' => ['ru' => 'Тип', 'uk' => 'Тип'],
            ];
        }

        return ['schema' => 1, 'source_instance' => 'i18n-fixture', 'channel_code' => 'site-a',
            'parents' => $parents, 'options' => $options, 'holds' => [],
            'preserve_mapped_stock' => false] + $header;
    }

    private function loadPlan(array $plan): V5AdoptionPlan
    {
        [$path, $sha] = $this->writePlan($plan);

        return V5AdoptionPlan::load($path, $sha);
    }

    private function writePlan(array $plan): array
    {
        $raw = json_encode($plan, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $path = $this->dir . '/plan-' . bin2hex(random_bytes(4)) . '.json';
        file_put_contents($path, $raw);

        return [$path, hash('sha256', $raw)];
    }

    /**
     * Golden v5 package with two source parents (101, 102) that both carry the bilingual option.
     * With $legacy, parent 101 also carries a second source option 9013 with the same labels.
     */
    private function manifest(string $language, int $version = 1, bool $legacy = false): array
    {
        $fixture = __DIR__ . '/fixtures/golden-filter-seo/full/';
        $manifest = json_decode((string) file_get_contents($fixture . 'manifest.json'), true);
        unset($manifest['filter_seo']);
        $labels = [
            '9011' => [self::RU, self::UK], '9022' => [self::RU, self::UK], '9013' => [self::RU, self::UK],
            '9012' => ['Чугун', 'Чавун'], '9021' => ['75 мм', '75 мм'],
        ];
        if ($legacy) {
            // The legacy group lives in one source parent; the other parent keeps an unrelated value.
            $labels['9022'] = ['100 мм', '100 мм'];
        }
        $pick = static function (array $pair) use ($language): string {
            return $language === 'ru' ? $pair[0] : $pair[1];
        };
        $features = [];
        foreach (['101' => ['9011', '9012'], '102' => ['9021', '9022']] as $id => $options) {
            if ($legacy && (string) $id === '101') {
                $options[] = '9013';
            }
            $records = [];
            foreach ($options as $option) {
                $records[] = ['external_id' => $option, 'translations' => [
                    ['language' => 'ru', 'value' => $labels[$option][0]],
                    ['language' => 'uk', 'value' => $labels[$option][1]],
                ], 'value' => $pick($labels[$option])];
            }
            $data = ['filterable' => true, 'name' => $pick(['Тип изделия', 'Тип виробу']),
                'option_records' => $records, 'options' => array_column($records, 'value'),
                'translations' => [['language' => 'ru', 'name' => 'Тип изделия'], ['language' => 'uk', 'name' => 'Тип виробу']],
                'type' => 'select', 'unit' => null];
            $features[] = ['external_id' => (string) $id, 'hash' => FilterSeoRowValidator::canonicalHash($data), 'data' => $data];
        }
        $products = [];
        foreach (explode("\n", trim((string) gzdecode((string) file_get_contents($fixture . 'products-0001.ndjson.gz')))) as $line) {
            $row = json_decode($line, true);
            if ($legacy && $row['external_id'] === '1002') {
                $row['data']['feature_values'][0]['option_external_id'] = '9013';
            }
            foreach ($row['data']['feature_values'] as &$pair) {
                $pair['value'] = $pick($labels[$pair['option_external_id']]);
            }
            unset($pair);
            $name = $row['data']['name'];
            $row['data']['translations'] = [
                ['description_html' => '', 'language' => 'ru', 'name' => $name],
                ['description_html' => '', 'language' => 'uk', 'name' => $name],
            ];
            $row['hash'] = FilterSeoRowValidator::canonicalHash($row['data']);
            $products[] = $row;
        }
        $categories = [];
        foreach (explode("\n", trim((string) gzdecode((string) file_get_contents($fixture . 'categories.ndjson.gz')))) as $line) {
            $row = json_decode($line, true);
            $row['data']['source_identity'] = ['namespace' => 'okaysat', 'instance' => 'i18n-fixture',
                'entity' => 'category', 'id' => $row['external_id']];
            foreach ($row['data']['translations'] as &$translation) {
                $translation['slug'] = $row['data']['translations'][0]['slug'];
            }
            unset($translation);
            $row['hash'] = FilterSeoRowValidator::canonicalHash($row['data']);
            $categories[] = $row;
        }
        $files = [];
        foreach ($manifest['files'] as $file) {
            if ($file['name'] === 'features.ndjson.gz') {
                $files[] = $this->archive($file['name'], $features);
            } elseif ($file['name'] === 'products-0001.ndjson.gz') {
                $files[] = $this->archive($file['name'], $products);
            } elseif ($file['name'] === 'categories.ndjson.gz') {
                $files[] = $this->archive($file['name'], $categories);
            } elseif (in_array($file['name'], ['brands.ndjson.gz', 'redirects.ndjson.gz'], true)) {
                copy($fixture . $file['name'], $this->dir . '/' . $file['name']);
                $files[] = $file;
            }
        }

        return array_replace($manifest, ['language' => $language, 'channel_code' => 'site-a',
            'snapshot_version' => $version, 'files' => $files]);
    }

    private function archive(string $name, array $rows): array
    {
        $lines = array_map(static function (array $row): string {
            return (string) json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }, $rows);
        $compressed = (string) gzencode(implode("\n", $lines) . "\n");
        file_put_contents($this->dir . '/' . $name, $compressed);

        return ['name' => $name, 'sha256' => hash('sha256', $compressed), 'bytes' => strlen($compressed),
            'rows' => count($rows)];
    }

    private function apply(object $env, array $manifest): string
    {
        $env->log->lines = [];
        $status = $env->applier->apply($manifest, $this->dir, new InMemoryCheckpointStore(), static function (): bool {
            return false;
        }, new ApplyStats());
        if ($status !== Contract::STATUS_APPLIED) {
            return $status . ' ' . implode(' | ', $env->log->lines);
        }

        return $status;
    }

    private function environment(array $plan): object
    {
        [$planPath, $planSha] = $this->writePlan($plan);
        $state = (object) ['lang' => 1];
        $languages = $this->createMock(Languages::class);
        $languages->method('getAllLanguages')->willReturn([
            (object) ['id' => 1, 'href_lang' => 'ru'], (object) ['id' => 2, 'href_lang' => 'uk'],
        ]);
        $languages->method('getLangId')->willReturnCallback(static function () use ($state): int {
            return $state->lang;
        });
        $languages->method('setLangId')->willReturnCallback(static function ($id) use ($state): void {
            $state->lang = (int) $id;
        });
        $map = new MapEntityStub();
        $cat = new CategoriesEntityStub();
        $brand = new BrandsEntityStub();
        $feat = new FeaturesEntityStub();
        $feat->rows[self::PARENT_ID] = ['id' => self::PARENT_ID, 'name' => 'Тип', 'url' => 'tip',
            'external_id' => '', 'in_filter' => 1, 'visible' => 1];
        $fv = new LocalizedFeatureValuesStub(static function () use ($state): int {
            return $state->lang;
        });
        $prod = new ProductsEntityStub();
        $prod->languageIdResolver = static function () use ($state): int {
            return $state->lang;
        };
        $entities = [
            CoreSyncMapEntity::class => $map, CategoriesEntity::class => $cat, BrandsEntity::class => $brand,
            FeaturesEntity::class => $feat, FeaturesValuesEntity::class => $fv, ProductsEntity::class => $prod,
            VariantsEntity::class => new VariantsEntityStub(), ImagesEntity::class => new ImagesEntityStub(),
            CoreSyncImagesEntity::class => new CoreSyncImagesEntityStub(),
            CoreSyncCategoryImagesEntity::class => new CoreSyncCategoryImagesEntityStub(),
            Applier::REDIRECTS_ENTITY_CLASS => new RedirectsEntityStub(),
        ];
        $factory = $this->createMock(EntityFactory::class);
        $factory->method('get')->willReturnCallback(static function (string $class) use ($entities) {
            if (!isset($entities[$class])) {
                throw new \InvalidArgumentException('Unexpected entity: ' . $class);
            }
            return $entities[$class];
        });
        $settings = $this->createMock(Settings::class);
        $settings->method('get')->willReturnCallback(static function (string $key) use ($planPath, $planSha) {
            if ($key === Contract::SETTINGS_KEY) {
                return ['currency_map' => ['UAH' => 7], 'lang_id' => 1, 'source_instance' => 'i18n-fixture',
                    'channel_code' => 'site-a', 'v5_adoption_plan_path' => $planPath,
                    'v5_adoption_plan_sha256' => $planSha];
            }
            if ($key === 'product_routes_template__default') {
                return 'products';
            }
            if ($key === 'category_routes_template__default') {
                return 'catalog';
            }
            return null;
        });
        $log = new class extends AbstractLogger {
            /** @var list<string> */
            public $lines = [];

            public function log($level, $message, array $context = []): void
            {
                $this->lines[] = $level . ': ' . $message;
            }
        };
        $applier = new Applier($factory, $settings, new NdjsonGzReader(), $languages, $log, null, null, null, null,
            new ProductContentLanguageCatalog($languages), new ProductV3Validator());

        return (object) compact('map', 'feat', 'fv', 'applier', 'log');
    }
}

/** Feature values with per-language labels, as ok_features_values plus its language table. */
final class LocalizedFeatureValuesStub
{
    /** @var array<int, array<string, mixed>> language-neutral rows */
    public $rows = [];
    /** @var array<int, array<int, string>> value id => language id => label */
    public $labels = [];
    /** @var list<array<string, mixed>> */
    public $addCalls = [];
    /** @var list<array{product_id:int, value_id:int}> */
    public $productValues = [];
    /** @var callable(): int */
    private $language;
    /** @var int */
    private $nextId = 1000;

    public function __construct(callable $language)
    {
        $this->language = $language;
    }

    public function seed(int $id, int $featureId, string $translit, array $labels): void
    {
        $this->rows[$id] = ['id' => $id, 'feature_id' => $featureId, 'translit' => $translit];
        foreach ($labels as $language => $label) {
            $this->labels[$id][$language === 'ru' ? 1 : 2] = $label;
        }
    }

    public function labelsOf(int $id): array
    {
        return ['ru' => $this->labels[$id][1] ?? null, 'uk' => $this->labels[$id][2] ?? null];
    }

    public function add($object)
    {
        $object = (array) $object;
        $this->addCalls[] = $object;
        $id = $this->nextId++;
        $value = $object['value'] ?? null;
        unset($object['value']);
        $this->rows[$id] = ['id' => $id] + $object;
        if ($value !== null) {
            $this->labels[$id][($this->language)()] = (string) $value;
        }

        return $id;
    }

    public function update($id, $object)
    {
        $object = (array) $object;
        if (!isset($this->rows[(int) $id])) {
            return true;
        }
        if (array_key_exists('value', $object)) {
            $this->labels[(int) $id][($this->language)()] = (string) $object['value'];
            unset($object['value']);
        }
        $this->rows[(int) $id] = array_merge($this->rows[(int) $id], $object);

        return true;
    }

    public function find(array $filter = [])
    {
        $out = [];
        foreach (array_keys($this->rows) as $id) {
            $row = $this->view($id);
            foreach ($filter as $key => $expected) {
                $actual = $row[$key] ?? null;
                $match = is_array($expected)
                    ? in_array((string) $actual, array_map('strval', $expected), true)
                    : $actual !== null && (string) $actual === (string) $expected;
                if (!$match) {
                    continue 2;
                }
            }
            $out[] = (object) $row;
        }

        return $out;
    }

    public function findOne(array $filter = [])
    {
        return $this->find($filter)[0] ?? false;
    }

    public function getProductValuesIds(array $productIds): array
    {
        $ids = array_map('intval', $productIds);
        $rows = [];
        foreach ($this->productValues as $link) {
            if (in_array($link['product_id'], $ids, true)) {
                $rows[] = (object) $link;
            }
        }

        return $rows;
    }

    public function deleteProductValue($productsIds, $valuesIds = null, $featuresIds = null)
    {
        $products = array_map('intval', (array) $productsIds);
        $values = $valuesIds === null ? [] : array_map('intval', (array) $valuesIds);
        $features = empty($featuresIds) ? [] : array_map('intval', (array) $featuresIds);
        foreach ($this->productValues as $index => $link) {
            if (($products !== [] && !in_array($link['product_id'], $products, true))
                || ($values !== [] && !in_array($link['value_id'], $values, true))
                || ($features !== [] && !in_array((int) ($this->rows[$link['value_id']]['feature_id'] ?? 0), $features, true))) {
                continue;
            }
            unset($this->productValues[$index]);
        }
        $this->productValues = array_values($this->productValues);

        return true;
    }

    public function addProductValue($productId, $valueId)
    {
        $this->productValues[] = ['product_id' => (int) $productId, 'value_id' => (int) $valueId];

        return true;
    }

    /** Okay falls back to the main-table value when the current language has no translation. */
    private function view(int $id): array
    {
        $labels = $this->labels[$id] ?? [];
        $value = $labels[($this->language)()] ?? (reset($labels) === false ? null : reset($labels));

        return $this->rows[$id] + ['value' => $value];
    }
}
