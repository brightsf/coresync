<?php

declare(strict_types=1);

namespace Tests\Modules\Format\CoreSync\Integration;

use Okay\Core\Database;
use Okay\Core\QueryFactory;
use Okay\Modules\Format\CoreSync\Core\Update\SchemaMigration;
use Okay\Modules\Format\CoreSync\Core\Update\SchemaMigrationCatalog;
use Okay\Modules\Format\CoreSync\Init\Init;
use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Modules\Format\SeoFilter\Support\OkayDatabase;

final class MainImageRepairIntegration extends TestCase
{
    public function testRegisteredMigrationRepairsOnlyInvalidMappedPointersAndIsIdempotent(): void
    {
        OkayDatabase::reset();
        $pdo = OkayDatabase::pdo();
        $pdo->exec('CREATE TABLE ok_products (id INT PRIMARY KEY, main_image_id INT NULL)');
        $pdo->exec('CREATE TABLE ok_images (id INT PRIMARY KEY, product_id INT NOT NULL)');
        $pdo->exec('CREATE TABLE ok_format__coresync_map (entity_type VARCHAR(20), local_id INT)');
        $pdo->exec('CREATE TABLE ok_format__coresync_images (id INT PRIMARY KEY, product_local_id INT, image_id INT, '
            . 'state VARCHAR(20), sort INT)');
        $pdo->exec('INSERT INTO ok_products VALUES (1,999),(2,11),(3,999),(4,41),(5,999),(6,NULL),(7,0)');
        $pdo->exec('INSERT INTO ok_images VALUES (11,1),(12,1),(13,1),(14,1),(21,2),(41,4),(61,6)');
        $pdo->exec("INSERT INTO ok_format__coresync_map VALUES ('product',1),('product',1),('product',2),('product',3),"
            . "('product',4),('variant',5),('product',6),('product',7)");
        $pdo->exec("INSERT INTO ok_format__coresync_images VALUES (1,1,11,'done',2),(2,1,12,'done',1),"
            . "(3,1,13,'done',1),(4,1,14,'pending',0),(5,1,21,'done',0),(6,1,999,'done',0),"
            . "(7,2,21,'done',0),(8,3,21,'done',0),(9,6,61,'done',0)");
        $pdo->exec('CREATE TABLE main_image_updates (id INT NOT NULL)');
        $pdo->exec('CREATE TRIGGER track_main_image_repair BEFORE UPDATE ON ok_products '
            . 'FOR EACH ROW INSERT INTO main_image_updates VALUES (OLD.id)');
        $database = OkayDatabase::service(Database::class);
        $queries = OkayDatabase::service(QueryFactory::class);
        $init = new class(new SchemaMigration($database, $queries)) extends Init {
            private $migration;

            public function __construct(SchemaMigration $migration)
            {
                $this->migration = $migration;
            }

            protected function installSchemaMigration(): SchemaMigration
            {
                return $this->migration;
            }
        };
        $migrations = SchemaMigrationCatalog::discover($init);
        self::assertArrayHasKey('1.10.3', $migrations);
        $migrations['1.10.3']();
        $expected = [12, 21, null, 41, 999, null, null];
        self::assertSame($expected, $this->mainImageIds($pdo));
        self::assertSame(4, (int) $pdo->query('SELECT COUNT(*) FROM main_image_updates')->fetchColumn());
        $migrations['1.10.3']();
        self::assertSame($expected, $this->mainImageIds($pdo));
        self::assertSame(4, (int) $pdo->query('SELECT COUNT(*) FROM main_image_updates')->fetchColumn());
    }

    private function mainImageIds(PDO $pdo): array
    {
        return array_map(static function ($id): ?int {
            return $id === null ? null : (int) $id;
        }, $pdo->query('SELECT main_image_id FROM ok_products ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
    }
}
