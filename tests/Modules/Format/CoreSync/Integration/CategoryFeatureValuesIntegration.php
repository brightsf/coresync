<?php

namespace Tests\Modules\Format\CoreSync\Integration;

use Okay\Core\EntityFactory;
use Okay\Core\Modules\ModulesEntitiesFilters;
use Okay\Entities\FeaturesValuesEntity;
use Okay\Modules\Format\CoreSync\Frontend\CategoryFeatureValuesFilter;
use PHPUnit\Framework\TestCase;
use Tests\Modules\Format\SeoFilter\Support\OkayDatabase;

/** Real Okay 4.5.2 value queries, with no native dictionary/category links. */
final class CategoryFeatureValuesIntegration extends TestCase
{
    public function testManagedValuesKeepProductScopeAndSelectedFacetConstraints(): void
    {
        OkayDatabase::reset();
        $pdo = OkayDatabase::pdo();
        $pdo->exec('ALTER TABLE ok_features_values ADD to_index tinyint DEFAULT 1, ADD external_id varchar(64) DEFAULT NULL');
        $pdo->exec('CREATE TABLE ok_lang_features_values (feature_value_id int, lang_id int, value varchar(255), translit varchar(255), position int)');
        $pdo->exec('INSERT INTO ok_lang_features_values SELECT id, 1, value, translit, position FROM ok_features_values');
        $pdo->exec('CREATE TABLE ok_products (id int PRIMARY KEY, visible tinyint)');
        $pdo->exec('CREATE TABLE ok_products_features_values (product_id int, value_id int)');
        $pdo->exec('CREATE TABLE ok_products_categories (product_id int, category_id int)');
        $pdo->exec('CREATE TABLE ok_categories_features (category_id int, feature_id int)');
        $pdo->exec('INSERT INTO ok_products VALUES (100,1),(101,1),(102,0),(103,1)');
        $pdo->exec('INSERT INTO ok_products_categories VALUES (100,3),(101,3),(102,3),(103,4)');
        $pdo->exec('INSERT INTO ok_products_features_values VALUES (100,42),(100,50),(101,43),(102,50),(103,50)');
        $filters = OkayDatabase::service(ModulesEntitiesFilters::class);
        $filters->registerFilter(FeaturesValuesEntity::class, 'coresync_category_features', CategoryFeatureValuesFilter::class, 'apply');
        $entity = OkayDatabase::service(EntityFactory::class)->get(FeaturesValuesEntity::class);
        $managed = ['coresync_category_features' => ['category_ids' => [3], 'feature_ids' => [7]], 'visible' => 1];

        self::assertSame([42, 43], $this->ids($entity->find($managed)));
        self::assertSame([], $entity->find(['category_id' => [3], 'visible' => 1]), 'Native category still requires its own relation');
        $managed['coresync_category_features']['feature_ids'] = [8];
        self::assertSame([50], $this->ids($entity->find($managed)));
        self::assertSame([], $entity->find($managed + ['features' => [7 => ['jsw']]]), 'Other selected facet constrains values');
        self::assertSame([50], $this->ids($entity->find($managed + ['features' => [7 => ['future-jet']]])));
        $managed['coresync_category_features']['category_ids'] = [5];
        self::assertSame([], $entity->find($managed), 'Values in other categories must not leak');
        $managed['coresync_category_features'] = ['category_ids' => [3], 'feature_ids' => []];
        self::assertSame([], $entity->find($managed), 'Empty managed policy hides all features');
        $pdo->exec('INSERT INTO ok_categories_features VALUES (3,8)');
        $managed['coresync_category_features']['feature_ids'] = [7];
        self::assertSame([42, 43], $this->ids($entity->find($managed)), 'Native links cannot reintroduce a feature outside policy');
        self::assertSame([50], $this->ids($entity->find(['category_id' => [3], 'visible' => 1])), 'Native path remains unchanged');
        self::assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM ok_categories_features')->fetchColumn(), 'Reads never materialize native links');
    }

    private function ids(array $rows): array
    {
        $ids = array_map('intval', array_column($rows, 'id'));
        sort($ids);
        return $ids;
    }
}
