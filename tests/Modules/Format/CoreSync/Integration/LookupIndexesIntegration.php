<?php
namespace Tests\Modules\Format\CoreSync\Integration;

use Okay\Core\Config;
use Okay\Core\Database;
use Okay\Core\QueryFactory;
use Okay\Modules\Format\CoreSync\Core\Update\SchemaMigration;
use Okay\Modules\Format\CoreSync\Core\Update\UpdateException;
use Okay\Modules\Format\CoreSync\Init\Init;
use PHPUnit\Framework\TestCase;
use Tests\Modules\Format\SeoFilter\Support\OkayDatabase;

final class LookupIndexesIntegration extends TestCase
{
    private function migration():SchemaMigration
    {
        return new SchemaMigration(OkayDatabase::service(Database::class),OkayDatabase::service(QueryFactory::class),OkayDatabase::service(Config::class));
    }
    private function indexes(string $table):array
    {
        $result=[];foreach(OkayDatabase::pdo()->query('SHOW INDEX FROM '.$table)->fetchAll(\PDO::FETCH_ASSOC)as$r)$result[$r['Key_name']][(int)$r['Seq_in_index']]=$r['Column_name'];
        return $result;
    }
    public function testNativeDdlReadbackRepeatAndAlternateCoveringIndex():void
    {
        OkayDatabase::reset();$pdo=OkayDatabase::pdo();
        $pdo->exec('CREATE TABLE ok_p4_lookup (id int PRIMARY KEY, entity_type varchar(16), local_id int) ENGINE=InnoDB');
        $migration=$this->migration();$migration->addIndexIfMissing('__p4_lookup','entity_local',['entity_type','local_id']);
        $first=$this->indexes('ok_p4_lookup');self::assertSame(['entity_type','local_id'],array_values($first['entity_local']));
        $migration->addIndexIfMissing('__p4_lookup','entity_local',['entity_type','local_id']);self::assertSame($first,$this->indexes('ok_p4_lookup'));
        $pdo->exec('ALTER TABLE ok_p4_lookup DROP INDEX entity_local, ADD INDEX site_owned_name (entity_type,local_id,id)');
        $migration->addIndexIfMissing('__p4_lookup','entity_local',['entity_type','local_id']);
        self::assertArrayNotHasKey('entity_local',$this->indexes('ok_p4_lookup'));self::assertArrayHasKey('site_owned_name',$this->indexes('ok_p4_lookup'));
    }
    public function testActualUpgradeCreatesMapAndImageOwnerIndexesOnce():void
    {
        OkayDatabase::reset();$pdo=OkayDatabase::pdo();
        $pdo->exec('CREATE TABLE ok_format__coresync_map (id int PRIMARY KEY, entity_type varchar(16), local_id int, external_id varchar(64), UNIQUE KEY entity_type_external_id(entity_type,external_id)) ENGINE=InnoDB');
        $pdo->exec('CREATE TABLE ok_format__coresync_images (id int PRIMARY KEY, image_id int) ENGINE=InnoDB');
        $init=new class($this->migration())extends Init{
            private $migration;
            public function __construct($m){$this->migration=$m;}
            protected function installSchemaMigration():SchemaMigration{return $this->migration;}
        };
        $init->update_1_10_8();$first=[$this->indexes('ok_format__coresync_map'),$this->indexes('ok_format__coresync_images')];
        self::assertSame(['entity_type','local_id'],array_values($first[0]['entity_type_local_id']));self::assertSame(['image_id'],array_values($first[1]['image_id_lookup']));
        $init->update_1_10_8();self::assertSame($first,[$this->indexes('ok_format__coresync_map'),$this->indexes('ok_format__coresync_images')]);
    }
    public function testConflictingSiteIndexFailsClosedWithoutDroppingIt():void
    {
        OkayDatabase::reset();$pdo=OkayDatabase::pdo();
        $pdo->exec('CREATE TABLE ok_p4_lookup (id int PRIMARY KEY, entity_type varchar(16), local_id int, KEY entity_local(id)) ENGINE=InnoDB');
        $before=$this->indexes('ok_p4_lookup');$failed=false;
        try{$this->migration()->addIndexIfMissing('__p4_lookup','entity_local',['entity_type','local_id']);}catch(UpdateException $e){$failed=true;}
        self::assertTrue($failed);self::assertSame($before,$this->indexes('ok_p4_lookup'));
    }
}
