<?php

namespace Tests\Modules\Format\CoreSync\Integration;

use Okay\Core\EntityFactory;
use Okay\Core\Languages;
use Okay\Core\Settings;
use Okay\Entities\FeaturesEntity;
use Okay\Modules\Format\CoreSync\Core\Apply\CategoryFeatureSettingsResolver;
use Okay\Modules\Format\CoreSync\Core\Apply\CategoryFeatureSettingsStore;
use Okay\Modules\Format\CoreSync\Core\Apply\FilterSeoApplier;
use Okay\Modules\Format\CoreSync\Core\Apply\FilterSeoRowValidator;
use Okay\Modules\Format\CoreSync\Core\Apply\FilterSeoSiteReader;
use Okay\Modules\Format\CoreSync\Core\Apply\MapGateway;
use Okay\Modules\Format\CoreSync\Core\Contract;
use Okay\Modules\Format\CoreSync\Core\FilterSeoCapability;
use Okay\Modules\Format\CoreSync\Core\ProductContentLanguageCatalog;
use Tests\Modules\Format\CoreSync\Support\FakeFilterSeoSiteReader;
use Tests\Modules\Format\CoreSync\Support\MapEntityStub;
use Tests\Modules\Format\SeoFilter\Support\DbTestCase;
use Tests\Modules\Format\SeoFilter\Support\OkayDatabase;

require_once '/cs/tests/Modules/Format/CoreSync/Support/ApplierStubs.php';
require_once '/cs/tests/Modules/Format/CoreSync/Support/FakeFilterSeoSiteReader.php';
require_once '/cs/tests/Modules/Format/CoreSync/Support/BuildsNativeFullHarness.php';

/**
 * FilterSeoApplier против настоящего ExchangeApi канонического Format/SeoFilter на MySQL (golden
 * контракта filter-seo/v1, b2bCRM 5814a34a). Запуск только через tools/filter-seo-integration/run.sh:
 * нужна база и хост OkayCMS 4.5.2, поэтому имя файла без суффикса Test.php (основной сьют его не
 * исполняет). Карта CoreSync и "свойство в фильтре" — двойники в памяти, всё остальное настоящее:
 * установка модуля штатным Installer, таблицы, проверка схемы, транзакции и коды отказа API.
 */
class FilterSeoExchangeApiIntegration extends DbTestCase
{
    use \Tests\Modules\Format\CoreSync\Support\BuildsNativeFullHarness;
    private const FIXTURES = '/cs/tests/Modules/Format/CoreSync/fixtures/golden-filter-seo/';

    /** @var string */
    private $staging;

    protected function setUp(): void
    {
        parent::setUp();
        $this->installModule();
        // Значения второго свойства (в базе сьюта SeoFilter у свойства 8 одно значение 50).
        $this->pdo()->exec("INSERT INTO ok_features_values (id,feature_id,value,translit,position) VALUES
            (51,8,'100','100',2)");
        $this->staging = sys_get_temp_dir() . '/coresync_fseo_it_' . uniqid('', true);
        mkdir($this->staging, 0775, true);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->staging . '/*') ?: []);
        @rmdir($this->staging);
        parent::tearDown();
    }

    public function testGoldenFullThenEmptyAgainstRealExchangeApi(): void
    {
        $manual = $this->seedManualLanding();
        $map = $this->seedMap();
        $applier = $this->applier();

        // full: отчёт ровно как golden, записи в таблицах модуля.
        $block = $applier->apply($this->stage('full'), $this->staging, new MapGateway($map));
        $this->assertSame($this->report('full'), $block);
        $l41 = $this->rows("SELECT id,category_id,brand_id,visible,robots,external_id FROM ok_format__seo_pages WHERE url='pedrollo-nerzhaveyushchie'")[0];
        $this->assertSame(['4', '5', '1', 'index,follow', '41'],
            [$l41['category_id'], $l41['brand_id'], $l41['visible'], $l41['robots'], $l41['external_id']]);
        $this->assertSame([['feature_id' => '7', 'feature_value_id' => '42']],
            $this->rows('SELECT feature_id,feature_value_id FROM ok_format__seo_pages_features WHERE page_id=' . $l41['id']));
        $this->assertSame([['url' => 'nerzhaveyushchie-pedrollo']],
            $this->rows('SELECT url FROM ok_format__seo_page_redirects WHERE page_id=' . $l41['id']));
        $this->assertSame('44', $this->api()->getLanding($manual)['external_id'], 'ручная перенята под 44');
        $this->assertSame('Поверхностные насосы Grundfos', $this->api()->getLanding($manual)['translations'][1]['name_h1']);
        $general = $this->rows("SELECT id,category_id,scope FROM ok_format__seo_meta WHERE external_id='8'")[0];
        $this->assertSame(['0', 'listed'], [$general['category_id'], $general['scope']]);
        $this->assertSame(['3', '4', '5'], array_column($this->rows(
            'SELECT category_id FROM ok_format__seo_meta_categories WHERE meta_id=' . $general['id'] . ' ORDER BY category_id'), 'category_id'));

        // Повтор: ничего не пишется.
        $before = $this->rows('SELECT * FROM ok_format__seo_pages ORDER BY id');
        $again = $applier->apply($this->stage('full'), $this->staging, new MapGateway($map));
        $this->assertSame(4, $again['landings']['unchanged']);
        $this->assertSame(5, $again['meta']['unchanged']);
        $this->assertSame($before, $this->rows('SELECT * FROM ok_format__seo_pages ORDER BY id'));

        // empty: свои удалены, перенятая освобождена и осталась ручной с адресом.
        $block = $applier->apply($this->stage('empty'), $this->staging, new MapGateway($map));
        $this->assertSame($this->report('empty'), $block);
        $this->assertSame([['id' => (string) $manual, 'url' => 'grundfos-poverhnostnye', 'external_id' => null]],
            $this->rows('SELECT id,url,external_id FROM ok_format__seo_pages ORDER BY id'));
        $this->assertSame(0, $this->countRows('SELECT COUNT(*) FROM ok_format__seo_meta'));
        $this->assertSame([], $map->find(['entity_type' => Contract::ENTITY_FILTER_LANDING]));
    }

    public function testPublishedManagedPolicyCreatesLandingWithoutNativeCategoryFeatureRelation(): void
    {
        $settings = $this->createMock(Settings::class);
        $settings->method('get')->willReturnCallback(static function ($key) {
            if ($key === CategoryFeatureSettingsResolver::ENABLED || $key === CategoryFeatureSettingsResolver::READY) {
                return true;
            }
            return [];
        });
        $store = $this->createMock(CategoryFeatureSettingsStore::class);
        $store->method('generation')->willReturn(['version' => 1, 'categories' => [
            3 => [['feature_id' => 7, 'show_in_filter' => true], ['feature_id' => 8, 'show_in_filter' => true]],
            4 => [['feature_id' => 7, 'show_in_filter' => true], ['feature_id' => 8, 'show_in_filter' => true]],
        ]]);
        $features = $this->createMock(FeaturesEntity::class);
        $features->method('findOne')->willReturnCallback(static function ($filter) {
            return (object) ['id' => $filter['id'], 'visible' => 1, 'in_filter' => 0];
        });
        $features->expects(self::never())->method('getFeatureCategories');
        $factory = $this->createMock(EntityFactory::class);
        $factory->method('get')->with(FeaturesEntity::class)->willReturn($features);
        $languages = $this->createMock(ProductContentLanguageCatalog::class);
        $languages->method('localIdsByHrefLang')->willReturn(['ru' => 1, 'uk' => 2]);
        $reader = new FilterSeoSiteReader($factory, $languages, new CategoryFeatureSettingsResolver($settings, $store));
        $result = $this->applier($reader)->apply($this->stage('full'), $this->staging, new MapGateway($this->seedMap()));
        self::assertSame(4, $result['landings']['created']);
        self::assertSame(0, $result['landings']['disabled']);
        self::assertSame(0, $result['landings']['failed']);
        self::assertSame(4, $this->countRows('SELECT COUNT(*) FROM ok_format__seo_pages'));
    }

    /** Свойства ядра 101 и 102 сведены в местное 7 после применения: прежняя посадочная сохраняется, мета выключается. */
    public function testMergedFeaturesKeepOwnLandingAndDisableMeta(): void
    {
        $map = $this->seedMap();
        $applier = $this->applier();
        $applier->apply($this->stage('full'), $this->staging, new MapGateway($map));
        $conditions = 'SELECT feature_id,feature_value_id FROM ok_format__seo_pages_features f'
            . " JOIN ok_format__seo_pages p ON p.id=f.page_id WHERE p.external_id='43' ORDER BY feature_id";
        $before = $this->rows($conditions);
        $landingId = (int) $map->findOne(['entity_type' => Contract::ENTITY_FILTER_LANDING, 'external_id' => '43'])->local_id;
        $landing = $this->api()->getLanding($landingId);
        foreach ($map->rows as $id => $row) {
            if ($row['entity_type'] === 'feature' && $row['external_id'] === '102') {
                $map->rows[$id]['local_id'] = 7;
            }
        }

        $block = $applier->apply($this->stage('full'), $this->staging, new MapGateway($map));

        $this->assertSame(0, $block['landings']['disabled']);
        $this->assertSame(2, $block['landings']['skipped']);
        $this->assertSame(1, $block['meta']['disabled']);
        $this->assertContains(['file' => 'landings', 'external_id' => '43', 'code' => 'unmapped_feature', 'ref' => '101+102'], $block['issues']);
        $this->assertContains(['file' => 'meta', 'external_id' => '10', 'code' => 'unmapped_feature', 'ref' => '101+102'], $block['issues']);
        $this->assertSame($landing, $this->api()->getLanding($landingId));
        $this->assertSame([['enabled' => '0', 'disabled_reason' => 'feature_merged', 'feature_id' => '7', 'second_feature_id' => '8']],
            $this->rows("SELECT enabled,disabled_reason,feature_id,second_feature_id FROM ok_format__seo_meta WHERE external_id='10'"));
        $this->assertSame($before, $this->rows($conditions), 'условия не перезаписаны');
    }

    public function testNonfilterableFeatureKeepsPublishedLandingOnMysql(): void
    {
        $map = $this->seedMap();
        $site = new FakeFilterSeoSiteReader(['ru' => 1, 'uk' => 2]);
        $applier = $this->applier($site);
        $applier->apply($this->stage('full'), $this->staging, new MapGateway($map));
        $id = (int) $map->findOne(['entity_type' => Contract::ENTITY_FILTER_LANDING, 'external_id' => '42'])->local_id;
        $before = $this->api()->getLanding($id);
        $this->assertTrue($before['visible']);
        $this->assertSame([['feature_id' => 8, 'value_ids' => [50, 51]]], $before['conditions']);
        $site->notFilterable[8] = true;

        $report = $applier->apply($this->stage('full'), $this->staging, new MapGateway($map));

        $this->assertSame(3, $report['landings']['skipped']);
        $this->assertSame(0, $report['landings']['disabled']);
        $this->assertSame($before, $this->api()->getLanding($id));
        $this->assertContains(['file' => 'landings', 'external_id' => '42', 'code' => 'feature_not_filterable',
            'ref' => '102'], $report['issues']);
        $this->assertSame('', $map->findOne(['entity_type' => Contract::ENTITY_FILTER_LANDING, 'external_id' => '42'])->applied_hash);
        unset($site->notFilterable[8]);
        $retry = $applier->apply($this->stage('full'), $this->staging, new MapGateway($map));
        $this->assertSame(2, $retry['landings']['updated']);
        $this->assertTrue($this->api()->getLanding($id)['visible']);
    }

    public function testProjectionDefersSeoFilterWritesUntilTheFacetIsPublishedOnMysql(): void
    {
        $map = $this->seedMap();
        $manual = $this->seedManualLanding(['brand_id' => 5, 'redirect_from' => ['old-manual-landing']]);
        $before = $this->api()->getLanding($manual);
        $settings = $this->createMock(Settings::class);
        $settings->method('get')->willReturnMap([
            [CategoryFeatureSettingsResolver::ENABLED, '1'],
            [CategoryFeatureSettingsResolver::READY, '1'],
        ]);
        $store = $this->createMock(CategoryFeatureSettingsStore::class);
        $store->method('generation')->willReturn(['categories' => [3 => [], 5 => []]]);
        $resolver = new CategoryFeatureSettingsResolver($settings, $store);
        $factory = $this->createMock(EntityFactory::class);
        $features = $this->createMock(FeaturesEntity::class);
        $features->method('findOne')->willReturn((object) ['visible' => 1]);
        $factory->method('get')->willReturnCallback(static function (string $class) use ($features) {
            return $class === FeaturesEntity::class ? $features : OkayDatabase::service(EntityFactory::class)->get($class);
        });
        $site = new FilterSeoSiteReader($factory, new ProductContentLanguageCatalog(OkayDatabase::service(Languages::class)), $resolver);
        $applier = $this->applier($site);
        $manifest = $this->stageOnlyManualAdoption(true);
        $rule = [['feature_id' => 8, 'show_in_filter' => true]];
        $candidate = [3 => $rule, 5 => $rule];
        $stats = [];
        $apply = function () use ($applier, $manifest, $map, &$stats): void {
            $stats = $applier->apply($manifest, $this->staging, new MapGateway($map), true);
        };

        $resolver->withinProjection($candidate, $apply);
        $this->assertSame(2, $stats['landings']['skipped']);
        foreach (['42', '44'] as $id) {
            $this->assertContains(['file' => 'landings', 'external_id' => $id, 'code' => 'feature_not_filterable', 'ref' => '102'],
                $stats['issues']);
        }
        $this->assertSame([], $map->find(['entity_type' => Contract::ENTITY_FILTER_LANDING]));
        $this->assertSame($before, $this->api()->getLanding($manual));
        $this->assertSame(1, $this->countRows('SELECT COUNT(*) FROM ok_format__seo_pages'));

        $resolver->publish(2, $candidate);
        $resolver->withinProjection($candidate, $apply);
        $this->assertSame(1, $stats['landings']['created']);
        $this->assertSame(1, $stats['landings']['adopted']);
        $this->assertSame('44', $this->api()->getLanding($manual)['external_id']);
        $this->assertSame(1, $this->countRows("SELECT COUNT(*) FROM ok_format__seo_pages WHERE external_id='42' AND visible=1"));
    }

    public function testAdoptionMapFailuresBeforeAndAfterRealLandingWrite(): void
    {
        $api = $this->api();
        $manual = $this->seedManualLanding();
        $before = $api->getLanding($manual);
        $map = $this->seedMap();
        $applier = $this->applier();
        $manifest = $this->stageOnlyManualAdoption();

        $map->throwOnPhase = 'add';
        $first = $applier->apply($manifest, $this->staging, new MapGateway($map));

        $this->assertSame(1, $first['landings']['failed']);
        $this->assertSame($before, $api->getLanding($manual));
        $this->assertEmpty($map->find(['entity_type' => Contract::ENTITY_FILTER_LANDING]));

        $map->throwOnPhase = 'update';
        $second = $applier->apply($manifest, $this->staging, new MapGateway($map));

        $this->assertSame(1, $second['landings']['failed']);
        $after = $api->getLanding($manual);
        $this->assertSame('44', $after['external_id']);
        $state = $map->findOne(['entity_type' => Contract::ENTITY_FILTER_LANDING, 'external_id' => '44']);
        $this->assertSame(FilterSeoApplier::MAP_ADOPTION_PENDING, $state->image_state);
        $this->assertSame('', $state->applied_hash);

        $map->throwOnPhase = null;
        $empty = $applier->apply($this->stage('empty'), $this->staging, new MapGateway($map));

        $this->assertSame(1, $empty['landings']['released']);
        $this->assertSame(array_merge($after, ['external_id' => null]), $api->getLanding($manual));
        $this->assertEmpty($map->find(['entity_type' => Contract::ENTITY_FILTER_LANDING]));
    }

    public function testSiteReaderLoadsOnlyVisibleManualExactSetsInRequestedCategory(): void
    {
        $this->seedManualLanding([
            'brand_id' => 5,
            'url' => 'manual-match',
            'conditions' => [['feature_id' => 7, 'value_ids' => [43, 42]]],
        ]);
        $this->seedManualLanding(['url' => 'manual-hidden', 'visible' => false]);
        $this->seedManualLanding(['url' => 'exchange-owned', 'external_id' => '99']);
        $this->seedManualLanding(['url' => 'another-category', 'category_id' => 3]);
        $reader = new FilterSeoSiteReader(
            OkayDatabase::service(EntityFactory::class),
            new ProductContentLanguageCatalog(OkayDatabase::service(Languages::class))
        );

        $this->assertSame(['5|7:42,43' => true], $reader->visibleManualLandingSets(4));
        $this->assertSame([6 => true], $reader->visibleManualLandingSets(3));
        $this->assertSame([], $reader->visibleManualLandingSets(5));
    }

    public function testDeferredSeoAndGenerationCommitOrRollbackTogetherOnNativeMysql(): void
    {
        $this->pdo()->exec('CREATE TABLE ok_format__coresync_category_feature_settings (scope_key varchar(64) PRIMARY KEY,snapshot_version bigint,projection longtext) ENGINE=InnoDB');
        $this->pdo()->exec('CREATE TABLE ok_format__coresync_map (id int AUTO_INCREMENT PRIMARY KEY,external_id varchar(64),local_id int) ENGINE=InnoDB');
        $settings = $this->createMock(Settings::class);
        $settings->method('get')->willReturnMap([
            [CategoryFeatureSettingsResolver::ENABLED, '1'], [CategoryFeatureSettingsResolver::READY, '1'],
            [Contract::SETTINGS_KEY, ['source_instance' => 'test', 'channel_code' => '10']],
        ]);
        $store = new CategoryFeatureSettingsStore(OkayDatabase::service(\Okay\Core\Database::class),
            OkayDatabase::service(\Okay\Core\QueryFactory::class), OkayDatabase::service(\Aura\Sql\ExtendedPdo::class),
            OkayDatabase::service(\Okay\Core\Config::class));
        $resolver = new CategoryFeatureSettingsResolver($settings, $store);
        $resolver->publish(1, []);
        $candidate = [4 => [['feature_id' => 8, 'show_in_filter' => true]]];
        $write = function (): void {
            $id = $this->seedManualLanding(['url' => 'atomic-first-full', 'external_id' => '77',
                'conditions' => [['feature_id' => 8, 'value_ids' => [50]]]]);
            $query = OkayDatabase::service(\Okay\Core\QueryFactory::class)->newSqlQuery();
            $query->setStatement("INSERT INTO __format__coresync_map (external_id,local_id) VALUES ('77',:id)");
            $query->bindValue('id',$id);
            self::assertTrue(OkayDatabase::service(\Okay\Core\Database::class)->query($query));
        };
        try {
            $resolver->publishAndApply(2, $candidate, function () use ($write): void {
                $write(); throw new \RuntimeException('injected final SEO failure');
            });
            self::fail('The failed final pass must roll back');
        } catch (\RuntimeException $error) { self::assertSame('injected final SEO failure', $error->getMessage()); }
        self::assertSame([], $resolver->active());
        self::assertSame(1, (int)$this->pdo()->query('SELECT snapshot_version FROM ok_format__coresync_category_feature_settings')->fetchColumn());
        self::assertNull($this->api()->findLandingByUrl('atomic-first-full'));
        self::assertSame(0, $this->countRows('SELECT COUNT(*) FROM ok_format__coresync_map'));
        $resolver->publishAndApply(2, $candidate, $write);
        self::assertSame($candidate, $resolver->active());
        self::assertNotNull($this->api()->findLandingByUrl('atomic-first-full'));
        self::assertSame(1, $this->countRows('SELECT COUNT(*) FROM ok_format__coresync_map'));
        $this->pdo()->exec('ALTER TABLE ok_format__coresync_map ENGINE=MyISAM');
        $called = false;
        try {
            $resolver->publishAndApply(3, [], function () use (&$called): void { $called = true; });
            self::fail('Nontransactional ownership must fail before writes');
        } catch (\Okay\Modules\Format\CoreSync\Core\Exceptions\CoreSyncException $error) {
            self::assertStringContainsString('InnoDB', $error->getMessage());
        }
        self::assertFalse($called);
        self::assertSame($candidate, $resolver->active());
    }

    public function testFirstFullDefersAndPublishesLandingThroughNativeApi(): void
    {
        $pdo = $this->pdo();
        $pdo->exec('CREATE TABLE ok_format__coresync_category_feature_settings (scope_key varchar(64) PRIMARY KEY,snapshot_version bigint,projection longtext) ENGINE=InnoDB');
        $pdo->exec('CREATE TABLE ok_format__coresync_map (id int AUTO_INCREMENT PRIMARY KEY,entity_type varchar(64),external_id varchar(64),local_id int,applied_hash varchar(64),image_state varchar(255),UNIQUE KEY identity (entity_type,external_id)) ENGINE=InnoDB');
        $columns = $pdo->query('SHOW COLUMNS FROM ok_features')->fetchAll(\PDO::FETCH_COLUMN);
        foreach (array_diff(FeaturesEntity::getFields(), $columns) as $column) {
            $pdo->exec("ALTER TABLE ok_features ADD `$column` varchar(512) NOT NULL DEFAULT ''");
        }
        $pdo->exec("UPDATE ok_features SET external_id='101',visible=1,in_filter=0 WHERE id=7");
        $pdo->exec('CREATE TABLE ok_lang_features (feature_id int,lang_id int,name varchar(255),description text)');
        $pdo->exec("INSERT INTO ok_lang_features VALUES (7,1,'Material',''),(7,2,'Material','')");
        $pdo->exec('CREATE TABLE ok_products_features_values (product_id int,value_id int)');
        $pdo->exec('CREATE TABLE ok_categories_features (category_id int,feature_id int)');
        $pdo->exec('ALTER TABLE ok_features_values ADD to_index tinyint DEFAULT 1, ADD external_id varchar(64)');
        $pdo->exec('CREATE TABLE ok_lang_features_values (feature_value_id int,lang_id int,value varchar(255),translit varchar(255),position int DEFAULT 0,PRIMARY KEY(feature_value_id,lang_id))');
        $env = $this->nativeFullEnv();
        $map = new MapGateway(OkayDatabase::service(EntityFactory::class)->get(\Okay\Modules\Format\CoreSync\Entities\CoreSyncMapEntity::class));
        $map->recordCreate(Contract::ENTITY_FEATURE,'101',7,'old');
        $map->recordCreate(Contract::ENTITY_FEATURE_VALUE,'101:9011',42,'old');
        $map->recordCreate(Contract::ENTITY_CATEGORY,'12',4,'old');
        $env->cat->rows[4]=['id'=>4,'external_id'=>'12','name'=>'Category','url'=>'category-12'];
        $settings = $this->createMock(Settings::class);
        $settings->method('get')->willReturnCallback(static function($key) {
            if ($key===Contract::SETTINGS_KEY) { return ['currency_map'=>['UAH'=>7],'lang_id'=>1,'source_instance'=>'i18n-fixture','channel_code'=>'test']; }
            return in_array($key,[CategoryFeatureSettingsResolver::ENABLED,CategoryFeatureSettingsResolver::READY],true)?'1':null;
        });
        $store = new CategoryFeatureSettingsStore(OkayDatabase::service(\Okay\Core\Database::class),OkayDatabase::service(\Okay\Core\QueryFactory::class),OkayDatabase::service(\Aura\Sql\ExtendedPdo::class),OkayDatabase::service(\Okay\Core\Config::class));
        $resolver = new CategoryFeatureSettingsResolver($settings,$store);
        $site = new FilterSeoSiteReader(OkayDatabase::service(EntityFactory::class),new ProductContentLanguageCatalog(OkayDatabase::service(Languages::class)),$resolver);
        foreach (['settings'=>$settings,'categoryFeatureSettings'=>$resolver,'categoryFeatureSite'=>$site,'filterSeoApplier'=>$this->applier($site)] as $key=>$value) {
            $property=new \ReflectionProperty($env->applier,$key);$property->setAccessible(true);$property->setValue($env->applier,$value);
        }
        $feature=['external_id'=>'101','data'=>['name'=>'Material','type'=>'list','unit'=>null,'filterable'=>false,'options'=>['Steel'],
            'translations'=>[['language'=>'ru','name'=>'Material'],['language'=>'uk','name'=>'Material']],
            'option_records'=>[['external_id'=>'9011','value'=>'Steel','translations'=>[['language'=>'ru','value'=>'Steel'],['language'=>'uk','value'=>'Steel']]]]]];
        $category=['external_id'=>'12','data'=>['parent_external_id'=>null,'position'=>0,'is_active'=>true,'image'=>null,
            'source_identity'=>['namespace'=>'okaysat','instance'=>'i18n-fixture','entity'=>'category','id'=>'12'],
            'translations'=>[['language'=>'ru','name'=>'Category','slug'=>'category-12'],['language'=>'uk','name'=>'Category','slug'=>'category-12']]]];
        $map->recordUpdateChecked($map->find(Contract::ENTITY_CATEGORY,'12'),4,FilterSeoRowValidator::canonicalHash($category['data']));
        $package=$this->nativeFull([$feature],[],[$category]);
        $package[0]['filter_seo']=['version'=>'1.0.0'];$package[0]['category_feature_settings']=['version'=>'1.0.0'];
        $landing=json_decode(explode("\n",gzdecode(file_get_contents(self::FIXTURES.'full/filter-landings.ndjson.gz')))[0],true);
        $landing['data']['category_external_id']='12';$landing['data']['brand_external_id']=null;$landing['data']['slug']='native-first-full';$landing['data']['redirect_from']=[];
        $landing['data']['conditions']=[['feature_external_id'=>'101','value_external_ids'=>['9011']]];
        $rules=['external_id'=>'12','data'=>['features'=>[['feature_external_id'=>'101','position'=>0,'show_in_filter'=>true,'show_in_preview'=>false]]]];
        foreach (['category-feature-settings'=>[$rules],'filter-landings'=>[$landing],'filter-meta'=>[]] as $name=>$rows) {
            $lines=[];foreach($rows as $row){$row['hash']=FilterSeoRowValidator::canonicalHash($row['data']);$lines[]=json_encode($row,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);}
            $bytes=gzencode(implode("\n",$lines).($lines?"\n":''));$name.='.ndjson.gz';file_put_contents($package[1].'/'.$name,$bytes);
            $package[0]['files'][]=['name'=>$name,'bytes'=>strlen($bytes),'sha256'=>hash('sha256',$bytes),'rows'=>count($rows)];
        }
        try {
            self::assertSame([], $resolver->active());
            [$status,$stats]=$this->runNativeFull($env->applier,$package);
            self::assertSame(Contract::STATUS_APPLIED,$status);
            self::assertSame(1,$stats->filterSeo['landings']['created'],json_encode($stats->toArray(),JSON_UNESCAPED_UNICODE));
            self::assertSame(0,$stats->filterSeo['landings']['skipped']);
            self::assertNotNull($this->api()->findLandingByUrl('native-first-full'));
            self::assertSame(0,(int)$pdo->query('SELECT in_filter FROM ok_features WHERE id=7')->fetchColumn());
            self::assertSame(0,(int)$pdo->query('SELECT COUNT(*) FROM ok_categories_features')->fetchColumn());
        } finally { $this->removeNativePackage($package); }
    }

    private function seedManualLanding(array $overrides = []): int
    {
        return $this->api()->saveLanding(null, array_replace([
            'category_id' => 4, 'brand_id' => 6, 'url' => 'grundfos-poverhnostnye', 'redirect_from' => [],
            'position' => 3, 'visible' => true, 'robots' => null, 'external_id' => null, 'disabled_reason' => null,
            'visible_products' => null, 'conditions' => [],
            'translations' => [1 => ['name' => 'Ручная', 'name_h1' => 'Ручная H1', 'meta_title' => '',
                'meta_description' => '', 'meta_keywords' => '', 'annotation' => '', 'description' => '<p>старое</p>']],
        ], $overrides));
    }

    private function seedMap(): MapEntityStub
    {
        $map = new MapEntityStub();
        foreach ([
            ['category', '6460', 3], ['category', '6464', 4], ['category', '6469', 5],
            ['brand', '6', 5], ['brand', '7', 6], ['feature', '101', 7], ['feature', '102', 8],
            ['feature_value', '101:9011', 42], ['feature_value', '101:9012', 43],
            ['feature_value', '102:9021', 50], ['feature_value', '102:9022', 51],
        ] as [$type, $externalId, $localId]) {
            $map->add(['entity_type' => $type, 'external_id' => $externalId, 'local_id' => $localId,
                'applied_hash' => 'seeded', 'image_state' => null]);
        }
        return $map;
    }

    private function applier(?FilterSeoSiteReader $site = null): FilterSeoApplier
    {
        $capability = new FilterSeoCapability(
            static function (): bool { return true; },
            function () { return $this->api(); },
            null
        );
        $this->assertTrue($capability->declared(), 'реальный API: версия 1 и schemaReady');
        return new FilterSeoApplier($capability, $site ?? new FakeFilterSeoSiteReader(['ru' => 1, 'uk' => 2]));
    }

    private function stageOnlyManualAdoption(bool $withFeature = false): array
    {
        $manifest = $this->stage('full');
        $path = $this->staging . '/' . Contract::FILTER_SEO_LANDINGS_FILE;
        $lines = explode("\n", gzdecode(file_get_contents($path)));
        $selected = [$lines[3]];
        if ($withFeature) {
            $row = json_decode($lines[3], true);
            $row['data']['conditions'] = [['feature_external_id' => '102', 'value_external_ids' => ['9021']]];
            $row['hash'] = FilterSeoRowValidator::canonicalHash($row['data']);
            $selected = [$lines[1], json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)];
        }
        $gz = gzencode(implode("\n", $selected) . "\n");
        file_put_contents($path, $gz);
        foreach ($manifest['files'] as &$file) {
            if ($file['name'] === Contract::FILTER_SEO_LANDINGS_FILE) {
                $file['rows'] = count($selected);
                $file['bytes'] = strlen($gz);
                $file['sha256'] = hash('sha256', $gz);
                break;
            }
        }
        unset($file);

        return $manifest;
    }

    /** @return array<string, mixed> манифест пакета с файлами SEO фильтра в staging */
    private function stage(string $variant): array
    {
        foreach (Contract::FILTER_SEO_FILES as $name) {
            copy(self::FIXTURES . $variant . '/' . $name, $this->staging . '/' . $name);
        }

        return json_decode((string) file_get_contents(self::FIXTURES . $variant . '/manifest.json'), true);
    }

    /** @return array<string, mixed> */
    private function report(string $variant): array
    {
        return json_decode((string) file_get_contents(self::FIXTURES . $variant . '/apply-report.json'), true)['filter_seo'];
    }
}
