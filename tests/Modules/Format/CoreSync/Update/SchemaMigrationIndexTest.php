<?php
namespace Tests\Modules\Format\CoreSync\Update;

use Okay\Core\Database;
use Okay\Core\QueryFactory;
use Okay\Core\QueryFactory\SqlQuery;
use Okay\Modules\Format\CoreSync\Core\Update\SchemaMigration;
use Okay\Modules\Format\CoreSync\Core\Update\UpdateException;
use Okay\Modules\Format\CoreSync\Init\Init;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__,5).'/Okay/Core/config/constants.php';

final class SchemaMigrationIndexTest extends TestCase
{
    private function index(string $name, array $columns, array $extra=[]): array
    {
        $rows=[];
        foreach($columns as $i=>$column)$rows[]=(object)($extra+['Key_name'=>$name,'Seq_in_index'=>$i+1,'Column_name'=>$column,'Sub_part'=>null,'Index_type'=>'BTREE','Visible'=>'YES']);
        return $rows;
    }

    /** @dataProvider existingIndexes */
    public function testIndexIsAddedOnlyWithoutUsableCoveringPrefix(array $columns, array $extra, bool $add): void
    {
        $rows=$columns ? $this->index('different_name',$columns,$extra) : [];
        $ddl=[];$qf=$this->createMock(QueryFactory::class);$qf->method('newSqlQuery')->willReturnCallback(static function(){return new SqlQuery();});
        $db=$this->createMock(Database::class);
        $db->method('query')->willReturnCallback(function($q)use(&$rows,&$ddl){$s=$q->getStatement();if(strpos($s,'ALTER TABLE')===0){$ddl[]=$s;$rows=array_merge($rows,$this->index('entity_local',['entity_type','local_id']));}return true;});
        $db->method('results')->willReturnCallback(static function()use(&$rows){return $rows;});
        $migration=new SchemaMigration($db,$qf);
        $migration->addIndexIfMissing('__format__coresync_map','entity_local',['entity_type','local_id']);
        $migration->addIndexIfMissing('__format__coresync_map','entity_local',['entity_type','local_id']);
        self::assertCount($add?1:0,$ddl);
        if($add)self::assertSame('ALTER TABLE `__format__coresync_map` ADD INDEX `entity_local` (`entity_type`, `local_id`)',$ddl[0]);
    }

    public function existingIndexes(): array
    {
        return [
            'missing'=>[[],[],true],
            'other name'=>[['entity_type','local_id'],[],false],
            'identifier case'=>[['ENTITY_TYPE','LOCAL_ID'],[],false],
            'wider index'=>[['entity_type','local_id','id'],[],false],
            'reverse order'=>[['local_id','entity_type'],[],true],
            'prefix truncated'=>[['entity_type','local_id'],['Sub_part'=>8],true],
            'invisible'=>[['entity_type','local_id'],['Visible'=>'NO'],true],
            'ignored'=>[['entity_type','local_id'],['Ignored'=>'YES'],true],
        ];
    }

    /** @dataProvider failures */
    public function testMetadataDdlAndReadbackFailuresAreClosed(string $failure): void
    {
        $qf=$this->createMock(QueryFactory::class);$qf->method('newSqlQuery')->willReturnCallback(static function(){return new SqlQuery();});
        $db=$this->createMock(Database::class);$db->method('results')->willReturn([]);
        $db->method('query')->willReturnCallback(static function($q)use($failure){$s=$q->getStatement();return !(($failure==='read'&&strpos($s,'SHOW INDEX')===0)||($failure==='ddl'&&strpos($s,'ALTER TABLE')===0));});
        $this->expectException(UpdateException::class);
        (new SchemaMigration($db,$qf))->addIndexIfMissing('__format__coresync_map','entity_local',['entity_type','local_id']);
    }
    public function failures():array{return [['read'],['ddl'],['missing readback']];}

    public function testUpgradeUsesCheckedIndexMigrationForMapAndImageOwners(): void
    {
        $migration=$this->createMock(SchemaMigration::class);
        $migration->expects(self::exactly(2))->method('addIndexIfMissing')->withConsecutive(
            [Init::MAP_TABLE,'entity_type_local_id',['entity_type','local_id']],
            [Init::IMAGES_TABLE,'image_id_lookup',['image_id']]
        );
        $init=new class($migration)extends Init{
            private $migration;
            public function __construct($m){$this->migration=$m;}
            protected function installSchemaMigration():SchemaMigration{return $this->migration;}
        };
        $init->update_1_10_8();
    }
}
