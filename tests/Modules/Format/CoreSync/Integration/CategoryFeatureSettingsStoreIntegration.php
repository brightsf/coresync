<?php

declare(strict_types=1);

namespace Tests\Modules\Format\CoreSync\Integration;

use Okay\Core\Database;
use Okay\Core\QueryFactory;
use Okay\Core\Settings;
use Okay\Modules\Format\CoreSync\Core\Apply\CategoryFeatureSettingsResolver;
use Okay\Modules\Format\CoreSync\Core\Apply\CategoryFeatureSettingsStore;
use Okay\Modules\Format\CoreSync\Core\Exceptions\CoreSyncException;
use Okay\Modules\Format\CoreSync\Core\Update\SchemaMigration;
use Okay\Modules\Format\CoreSync\Core\Update\SchemaMigrationCatalog;
use Okay\Modules\Format\CoreSync\Init\Init;
use PHPUnit\Framework\TestCase;
use Tests\Modules\Format\SeoFilter\Support\OkayDatabase;

final class CategoryFeatureSettingsStoreIntegration extends TestCase
{
    public function testRealMySqlRoundTripAndMonotonicGeneration(): void
    {
        OkayDatabase::reset();
        $database = OkayDatabase::service(Database::class);
        $queries = OkayDatabase::service(QueryFactory::class);
        $settings = OkayDatabase::service(Settings::class);
        $init = new class extends Init {
            public function __construct()
            {
                // This DDL step uses only the suite's isolated database and settings.
            }

            protected function installSchemaMigration(): SchemaMigration
            {
                return new SchemaMigration(OkayDatabase::service(Database::class), OkayDatabase::service(QueryFactory::class));
            }

            protected function installSettings(): Settings
            {
                return OkayDatabase::service(Settings::class);
            }
        };
        self::assertFalse(CategoryFeatureSettingsResolver::ready($settings));
        $migrations = SchemaMigrationCatalog::discover($init);
        self::assertArrayHasKey('1.10.0', $migrations);
        $migrations['1.10.0']();
        $migrations['1.10.0']();
        self::assertTrue(CategoryFeatureSettingsResolver::ready($settings));
        $store = new CategoryFeatureSettingsStore($database, $queries);
        $reader = new CategoryFeatureSettingsStore($database, $queries);
        $scope = hash('sha256', 'source|channel');
        $otherScope = hash('sha256', 'source|other');
        $rules = [10 => [['feature_id' => 75, 'position' => 0, 'show_in_filter' => true, 'show_in_preview' => false]], 11 => []];
        self::assertNull($reader->generation($scope));
        $store->publish($scope, 5, $rules);
        self::assertSame(['version' => 5, 'categories' => $rules], $reader->generation($scope));
        $store->publish($otherScope, 1, [12 => []]);

        // A trigger makes replay observable even if the server reports zero changed columns.
        $pdo = OkayDatabase::pdo();
        $pdo->exec('CREATE TABLE generation_updates (observed_version BIGINT UNSIGNED)');
        $pdo->exec('CREATE TRIGGER track_generation_replay BEFORE UPDATE ON ok_format__coresync_category_feature_settings'
            . ' FOR EACH ROW INSERT INTO generation_updates VALUES (NEW.snapshot_version)');
        $store->publish($scope, 5, $rules);
        self::assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM generation_updates')->fetchColumn());

        foreach ([4, 5] as $version) {
            try {
                $store->publish($scope, $version, [12 => []]);
                self::fail('Older or conflicting generation overwrote the source');
            } catch (CoreSyncException $e) {
                self::assertStringContainsString('generation changed', $e->getMessage());
            }
            self::assertSame(['version' => 5, 'categories' => $rules], $reader->generation($scope));
        }
        $store->publish($scope, 6, []);
        self::assertSame(['version' => 6, 'categories' => []], $reader->generation($scope));
        self::assertSame(['version' => 1, 'categories' => [12 => []]], $reader->generation($otherScope));
    }
}
