<?php

namespace Tests\Modules\Format\CoreSync\Integration;

use Okay\Core\Database;
use Okay\Core\EntityFactory;
use Okay\Core\Languages;
use Okay\Core\QueryFactory;
use Okay\Core\Translit;
use Okay\Entities\FeaturesValuesEntity;
use Okay\Modules\Format\CoreSync\Core\Apply\Applier;
use Okay\Modules\Format\CoreSync\Core\Apply\ApplyStats;
use Okay\Modules\Format\CoreSync\Core\Apply\FeatureValueTranslit;
use Okay\Modules\Format\CoreSync\Core\Apply\MapGateway;
use Okay\Modules\Format\CoreSync\Core\Contract;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use Tests\Modules\Format\CoreSync\Support\MapEntityStub;
use Tests\Modules\Format\SeoFilter\Support\OkayDatabase;

require_once '/cs/tests/Modules/Format/CoreSync/Support/ApplierStubs.php';

final class FeatureValueTranslitIntegration extends TestCase
{
    public function testOptionalMetaIsOmittedAgainstActual255CharacterColumns(): void
    {
        OkayDatabase::reset();
        $pdo=OkayDatabase::pdo();
        $pdo->exec('CREATE TABLE ok_products (id int PRIMARY KEY,meta_title varchar(255))');
        $pdo->exec('CREATE TABLE ok_lang_products (product_id int,lang_id int,meta_title varchar(255))');
        $applier=(new ReflectionClass(Applier::class))->newInstanceWithoutConstructor();
        $products=OkayDatabase::service(EntityFactory::class)->get(\Okay\Entities\ProductsEntity::class);
        foreach(['map'=>new MapGateway(new MapEntityStub()),'productsEntity'=>$products] as $key=>$value) {
            $property=new ReflectionProperty(Applier::class,$key);$property->setAccessible(true);$property->setValue($applier,$value);
        }
        $method=new ReflectionMethod(Applier::class,'omitOversizedProductTexts');$method->setAccessible(true);$stats=new ApplyStats();
        $fields=$method->invoke($applier,['seo_title'=>str_repeat('Щ',300),'name'=>'Keep product'],$stats,'56367','uk');
        self::assertSame(['name'=>'Keep product'],$fields);
        self::assertSame(0,$stats->errors);
        self::assertSame(1,$stats->toArray()['text_fields_omitted']['count']);
        self::assertSame('meta_title length 300 exceeds target column limit 255',$stats->toArray()['text_fields_omitted']['samples'][0]['reason']);
    }

    public function testNativeV5ValueWriteReadbackAndReplayOn255ByteColumns(): void
    {
        OkayDatabase::reset();
        $pdo = OkayDatabase::pdo();
        $pdo->exec('ALTER TABLE ok_features_values MODIFY value varchar(1024), ADD to_index tinyint DEFAULT 1, ADD external_id varchar(64)');
        $pdo->exec('CREATE TABLE ok_lang_features_values (feature_value_id int, lang_id int, value varchar(1024), translit varchar(255), position int DEFAULT 0, PRIMARY KEY(feature_value_id,lang_id))');
        $pdo->exec('CREATE TABLE ok_products_features_values (product_id int, value_id int)');
        $query = OkayDatabase::service(QueryFactory::class)->newSqlQuery();
        $query->setStatement("SET SESSION sql_mode=''");
        self::assertTrue(OkayDatabase::service(Database::class)->query($query));
        $values = OkayDatabase::service(EntityFactory::class)->get(FeaturesValuesEntity::class);
        $languages = OkayDatabase::service(Languages::class);
        $languages->setLangId(1);
        $mapEntity = new MapEntityStub();
        $map = new MapGateway($mapEntity);
        $map->recordCreate(Contract::ENTITY_FEATURE, '58', 7, 'feature-hash');
        $applier = (new ReflectionClass(Applier::class))->newInstanceWithoutConstructor();
        foreach ([
            'map' => $map, 'languages' => $languages, 'featuresValuesEntity' => $values,
            'schemaMajor' => 5, 'manifestLanguage' => 'ru', 'productContentLanguageIds' => ['ru' => 1, 'uk' => 2],
            'v5FeaturePlan' => ['58' => 7], 'v5OptionPlan' => ['58:1' => 0, '58:2' => 0],
            'v5MaterializedOptionKeys' => ['58:1' => true, '58:2' => true],
        ] as $name => $value) {
            $property = new ReflectionProperty(Applier::class, $name);
            $property->setAccessible(true);
            $property->setValue($applier, $value);
        }
        $first = str_repeat('Щ', 240) . 'A';
        $second = str_repeat('Щ', 240) . 'B';
        $line = ['external_id' => '58', 'hash' => 'feature-hash', 'data' => [
            'translations' => [['language' => 'ru', 'name' => 'Состав']],
            'option_records' => [
                ['external_id' => '1', 'value' => $first, 'translations' => [['language' => 'ru', 'value' => $first]]],
                ['external_id' => '2', 'value' => $second, 'translations' => [['language' => 'ru', 'value' => $second]]],
            ],
        ]];
        $method = new ReflectionMethod(Applier::class, 'applyFeatureV5Line');
        $method->setAccessible(true);
        $method->invoke($applier, $line, new ApplyStats());
        $before = $pdo->query('SELECT * FROM ok_lang_features_values WHERE lang_id=1 ORDER BY feature_value_id,lang_id')->fetchAll();
        self::assertCount(2, $before);
        self::assertSame(255, strlen($before[0]['translit']));
        self::assertNotSame($before[0]['translit'], $before[1]['translit']);
        self::assertSame(FeatureValueTranslit::fromValue($first), $before[0]['translit']);
        self::assertSame($first, $before[0]['value']);
        $stats = new ApplyStats();
        $method->invoke($applier, $line, $stats);
        self::assertSame($before, $pdo->query('SELECT * FROM ok_lang_features_values WHERE lang_id=1 ORDER BY feature_value_id,lang_id')->fetchAll());
        self::assertSame(1, $stats->skipped);

        // A pre-CoreSync row can retain its truncated URL token and still be found by exact value.
        $legacy = str_repeat('Щ', 239) . 'legacy';
        $legacyId = $values->add(['feature_id' => 7, 'value' => $legacy, 'translit' => substr(Translit::translitAlpha($legacy), 0, 255)]);
        $finder = new ReflectionMethod(Applier::class, 'findFeatureValueId');
        $finder->setAccessible(true);
        self::assertSame((int)$legacyId, $finder->invoke($applier, 7, $legacy, FeatureValueTranslit::fromValue($legacy)));
        $line['data']['option_records'][] = ['external_id' => '4', 'value' => $legacy,
            'translations' => [['language' => 'ru', 'value' => $legacy]]];
        $plans = new ReflectionProperty(Applier::class, 'v5OptionPlan');
        $plans->setAccessible(true);
        $plans->setValue($applier, ['58:1' => $map->localId(Contract::ENTITY_FEATURE_VALUE, '58:1'),
            '58:2' => $map->localId(Contract::ENTITY_FEATURE_VALUE, '58:2'), '58:4' => (int)$legacyId]);
        $selected = new ReflectionProperty(Applier::class, 'v5MaterializedOptionKeys');
        $selected->setAccessible(true);
        $selected->setValue($applier, ['58:1' => true, '58:2' => true, '58:4' => true]);
        $method->invoke($applier, $line, new ApplyStats());
        self::assertSame((int)$legacyId, $map->localId(Contract::ENTITY_FEATURE_VALUE, '58:4'));
        self::assertSame(3, (int)$pdo->query('SELECT COUNT(*) FROM ok_lang_features_values WHERE lang_id=1')->fetchColumn());
        self::assertSame(substr(Translit::translitAlpha($legacy), 0, 255),
            $pdo->query('SELECT translit FROM ok_lang_features_values WHERE lang_id=1 AND feature_value_id=' . (int)$legacyId)->fetchColumn());

        self::assertNull($map->stringLengthError($values, 'value', str_repeat('a', 800)));
        $pdo->exec('ALTER TABLE ok_lang_features_values MODIFY value varchar(255)');
        $narrowMap = new MapGateway($mapEntity);
        $error = $narrowMap->stringLengthError($values, 'value', str_repeat('a', 800));
        self::assertSame('value length 800 exceeds target column limit 255', $error);
        $rejected = new ReflectionProperty(Applier::class, 'v5RejectedOptions');
        $rejected->setAccessible(true);
        $rejected->setValue($applier, ['58:3' => $error]);
        $selected->setValue($applier, ['58:1' => true, '58:2' => true, '58:3' => true, '58:4' => true]);
        $line['data']['option_records'][] = ['external_id' => '3', 'value' => str_repeat('a', 800),
            'translations' => [['language' => 'ru', 'value' => str_repeat('a', 800)]]];
        $stats = new ApplyStats();
        $method->invoke($applier, $line, $stats);
        self::assertSame(1, $stats->errors, 'A narrow value column rejects only the unsupported row');
        self::assertNull($map->localId(Contract::ENTITY_FEATURE_VALUE, '58:3'));
        $productMethod = new ReflectionMethod(Applier::class, 'applyProductLine');
        $productMethod->setAccessible(true);
        $productStats = new ApplyStats();
        $productMethod->invoke($applier, ['external_id' => '100', 'data' => ['feature_values' => [
            ['feature_external_id' => '58', 'option_external_id' => '3'],
        ]]], $productStats);
        self::assertSame(1, $productStats->errors, 'Dependent product is rejected before changing its existing links');
        $pdo->exec('ALTER TABLE ok_features_values MODIFY value text');
        $pdo->exec('ALTER TABLE ok_lang_features_values MODIFY value text');
        $textMap = new MapGateway($mapEntity);
        self::assertSame('value byte length 80000 exceeds target column limit 65535',
            $textMap->stringLengthError($values, 'value', str_repeat('Щ', 40000)));

    }
}
