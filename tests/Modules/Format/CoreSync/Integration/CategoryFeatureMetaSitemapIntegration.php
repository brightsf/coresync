<?php

namespace Tests\Modules\Format\CoreSync\Integration;

use Okay\Core\Database;
use Okay\Core\Design;
use Okay\Core\EntityFactory;
use Okay\Core\FrontTranslations;
use Okay\Core\Modules\Extender\ChainExtender;
use Okay\Core\Modules\ModulesEntitiesFilters;
use Okay\Core\QueryFactory;
use Okay\Core\Request;
use Okay\Core\Router;
use Okay\Core\Settings;
use Okay\Entities\FeaturesEntity;
use Okay\Entities\FeaturesValuesEntity;
use Okay\Helpers\CategoriesHelper;
use Okay\Helpers\FilterHelper;
use Okay\Helpers\SiteMapHelper;
use Okay\Modules\Format\CoreSync\Core\Apply\CategoryFeatureSettingsResolver;
use Okay\Modules\Format\CoreSync\Core\Apply\CategoryFeatureSettingsStore;
use Okay\Modules\Format\CoreSync\Frontend\CategoryFeatureSettingsExtender;
use Okay\Modules\Format\CoreSync\Frontend\CategoryFeatureValuesFilter;
use Okay\Modules\Format\CoreSync\Frontend\Okay452CategoryFeatureAdapter;
use Okay\Modules\Format\SeoFilter\Helpers\SeoFilterHelper;
use Okay\Modules\Format\SeoFilter\Services\MetaProductGroups;
use Okay\Modules\Format\SeoFilter\Services\MetaSitemap;
use Psr\Log\LoggerInterface;
use Tests\Modules\Format\SeoFilter\Support\DbTestCase;
use Tests\Modules\Format\SeoFilter\Support\OkayDatabase;

final class CategoryFeatureMetaSitemapIntegration extends DbTestCase
{
    public function testRealPolicyAndValueQueriesIncludeManagedUrlsAndPreserveNativeFallback(): void
    {
        $this->installModule();
        $pdo = $this->pdo();
        $columns = $pdo->query('SHOW COLUMNS FROM ok_features')->fetchAll(\PDO::FETCH_COLUMN);
        foreach (array_diff(FeaturesEntity::getFields(), $columns) as $column) {
            $pdo->exec("ALTER TABLE ok_features ADD `$column` varchar(512) NOT NULL DEFAULT ''");
        }
        $pdo->exec('UPDATE ok_features SET visible=1');
        $pdo->exec('CREATE TABLE ok_lang_features (feature_id int, lang_id int, name varchar(255), description text)');
        $pdo->exec("INSERT INTO ok_lang_features SELECT id,1,name,'' FROM ok_features");
        $pdo->exec('ALTER TABLE ok_features_values ADD to_index tinyint DEFAULT 1, ADD external_id varchar(64) DEFAULT NULL');
        $pdo->exec('CREATE TABLE ok_lang_features_values (feature_value_id int, lang_id int, value varchar(255), translit varchar(255), position int)');
        $pdo->exec("UPDATE ok_features_values SET translit='futurejet' WHERE id=42");
        $pdo->exec('INSERT INTO ok_lang_features_values SELECT id,1,value,translit,position FROM ok_features_values');
        $pdo->exec('CREATE TABLE ok_products (id int PRIMARY KEY, visible tinyint, brand_id int)');
        $pdo->exec('CREATE TABLE ok_products_categories (product_id int, category_id int)');
        $pdo->exec('CREATE TABLE ok_products_features_values (product_id int, value_id int)');
        $pdo->exec('CREATE TABLE ok_categories_features (category_id int, feature_id int)');
        $pdo->exec('INSERT INTO ok_products VALUES (100,1,5),(101,1,5),(102,1,5),(103,1,5),(104,1,5),(105,1,5)');
        $pdo->exec('INSERT INTO ok_products_categories VALUES (100,3),(101,3),(102,3),(103,3),(104,4),(105,4)');
        $pdo->exec('INSERT INTO ok_products_features_values VALUES (100,42),(101,42),(102,43),(103,43),(100,50),(101,50),(104,50),(105,50)');
        $pdo->exec("INSERT INTO ok_format__seo_meta (id,category_id,scope,type,feature_id,enabled,robots,annotation,description) VALUES
            (1,3,'all','feature',7,1,'index,follow','',''),(2,4,'all','feature',8,1,'index,follow','','')");
        $pdo->exec('INSERT INTO ok_categories_features VALUES (4,8)');
        $pdo->exec('CREATE TABLE ok_format__coresync_category_feature_settings (scope_key char(64) PRIMARY KEY, snapshot_version bigint unsigned, projection json)');
        $settings = OkayDatabase::service(Settings::class);
        $settings->set(CategoryFeatureSettingsResolver::ENABLED, 1);
        $settings->set(CategoryFeatureSettingsResolver::READY, 1);
        $store = new CategoryFeatureSettingsStore(OkayDatabase::service(Database::class), OkayDatabase::service(QueryFactory::class));
        $resolver = new CategoryFeatureSettingsResolver($settings, $store);
        $resolver->publish(1, [3 => [
            ['feature_id' => 7, 'show_in_filter' => true],
            ['feature_id' => 8, 'show_in_filter' => false],
        ]]);
        $factory = OkayDatabase::service(EntityFactory::class);
        OkayDatabase::container()->bindService(CategoryFeatureSettingsExtender::class, [
            'class' => CategoryFeatureSettingsExtender::class,
            'arguments' => [$resolver, new Okay452CategoryFeatureAdapter($factory), $this->createMock(Design::class)],
        ]);
        $chains = new ChainExtender();
        $chains->newExtension(MetaSitemap::class, 'catalogFeaturesForCategory', CategoryFeatureSettingsExtender::class, 'sitemapFeatures');
        $chains->newExtension(MetaSitemap::class, 'valuesFilterForCategory', CategoryFeatureSettingsExtender::class, 'sitemapValuesFilter');
        OkayDatabase::service(ModulesEntitiesFilters::class)->registerFilter(FeaturesValuesEntity::class, 'coresync_category_features', CategoryFeatureValuesFilter::class, 'apply');
        $filter = new FilterHelper(
            $factory,
            $settings,
            $this->createMock(Request::class),
            $this->createMock(Router::class),
            $this->createMock(Design::class),
            $this->createMock(FrontTranslations::class)
        );
        $native = $this->createMock(CategoriesHelper::class);
        $native->method('getCatalogFeatures')->willReturnCallback(static function ($category) {
            return $category->id === 4 ? [8 => (object)['id' => 8, 'url' => 'diametr']] : [];
        });
        $urls = [];
        $sink = $this->createMock(SiteMapHelper::class);
        $sink->method('write')->willReturnCallback(static function ($row) use (&$urls) { $urls[] = $row['url']; });
        $groups = new MetaProductGroups(OkayDatabase::service(Database::class), OkayDatabase::service(QueryFactory::class));
        $landingHelper = $this->createConfiguredMock(SeoFilterHelper::class, ['getCategorySeoPages' => []]);
        $writer = new class($factory, $settings, $native, $filter, $groups, $landingHelper, $sink,
            $this->createMock(LoggerInterface::class)) extends MetaSitemap {
            protected function categoryUrl(string $slug): string { return 'https://example.test/catalog/' . $slug; }
        };
        $categories = [3 => (object)['id' => 3, 'url' => 'nasosy', 'visible' => 1, 'children' => [3]], 4 => (object)['id' => 4, 'url' => 'stancii', 'visible' => 1, 'children' => [4]]];
        $writer->write($categories);
        sort($urls);
        self::assertSame(['https://example.test/catalog/nasosy/seriya-futurejet', 'https://example.test/catalog/nasosy/seriya-jsw', 'https://example.test/catalog/stancii/diametr-40'], $urls);
        $settings->set(CategoryFeatureSettingsResolver::ENABLED, 0);
        $urls = [];
        $writer->write($categories);
        self::assertSame(['https://example.test/catalog/stancii/diametr-40'], $urls);
        self::assertSame(0, (int)$pdo->query('SELECT COUNT(*) FROM ok_categories_features WHERE category_id=3')->fetchColumn());
    }
}
