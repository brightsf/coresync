<?php

namespace Tests\Modules\Format\CoreSync\Integration;

use Okay\Core\EntityFactory;
use Okay\Core\Languages;
use Okay\Entities\FeaturesEntity;
use Okay\Entities\FeaturesValuesEntity;
use Okay\Modules\Format\CoreSync\Core\Apply\Applier;
use Okay\Modules\Format\CoreSync\Core\Apply\ApplyStats;
use Okay\Modules\Format\CoreSync\Core\Apply\MapGateway;
use Okay\Modules\Format\CoreSync\Core\Apply\V5AdoptionPlan;
use Okay\Modules\Format\CoreSync\Core\Contract;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use Tests\Modules\Format\CoreSync\Support\MapEntityStub;
use Tests\Modules\Format\SeoFilter\Support\OkayDatabase;

require_once '/cs/tests/Modules/Format/CoreSync/Support/ApplierStubs.php';
require_once '/cs/tests/Modules/Format/CoreSync/Support/BuildsNativeFullHarness.php';

final class FeatureOptionAliasesIntegration extends TestCase
{
    use \Tests\Modules\Format\CoreSync\Support\BuildsNativeFullHarness;
    /** @dataProvider orders */
    public function testAliasesShareOnePhysicalValueAndCanonicalLabels(array $ids): void
    {
        [$applier, $map] = $this->environment();
        $line = $this->line($ids);
        $this->apply($applier, $line);
        $firstId = $map->localId(Contract::ENTITY_FEATURE_VALUE, '58:2');
        self::assertSame($firstId, $map->localId(Contract::ENTITY_FEATURE_VALUE, '58:10'));
        self::assertSame(1, (int)OkayDatabase::pdo()->query('SELECT COUNT(*) FROM ok_features_values WHERE feature_id=7')->fetchColumn());
        $this->assertProductLinks($applier, (int) $firstId);
        $before = OkayDatabase::pdo()->query('SELECT * FROM ok_lang_features_values ORDER BY lang_id')->fetchAll();
        self::assertSame(['Да', 'Так'], array_column($before, 'value'));
        $stats = $this->apply($applier, $line);
        self::assertSame(1, $stats->skipped);
        self::assertSame($before, OkayDatabase::pdo()->query('SELECT * FROM ok_lang_features_values ORDER BY lang_id')->fetchAll());
    }

    public function testAnUnselectedAliasReceivesTheSameMapWithoutAnotherPhysicalValue(): void
    {
        [$applier, $map] = $this->environment();
        $line = $this->line(['2', '10']);
        $this->apply($applier, $line, 0, ['58:2' => true]);
        self::assertNotNull($map->localId(Contract::ENTITY_FEATURE_VALUE, '58:2'));
        self::assertSame($map->localId(Contract::ENTITY_FEATURE_VALUE, '58:2'), $map->localId(Contract::ENTITY_FEATURE_VALUE, '58:10'));
        self::assertSame(1, (int)OkayDatabase::pdo()->query('SELECT COUNT(*) FROM ok_features_values WHERE feature_id=7')->fetchColumn());
    }

    public function testLateOlderAliasReusesTheExistingValueAndChangesLabelsOnce(): void
    {
        [$applier, $map] = $this->environment();
        $this->apply($applier, $this->line(['10']));
        $existing = $map->localId(Contract::ENTITY_FEATURE_VALUE, '58:10');
        $this->apply($applier, $this->line(['10', '2']));
        self::assertSame($existing, $map->localId(Contract::ENTITY_FEATURE_VALUE, '58:2'));
        self::assertSame($existing, $map->localId(Contract::ENTITY_FEATURE_VALUE, '58:10'));
        self::assertSame(1, (int)OkayDatabase::pdo()->query('SELECT COUNT(*) FROM ok_features_values WHERE feature_id=7')->fetchColumn());
        self::assertSame(['Да', 'Так'], OkayDatabase::pdo()->query('SELECT value FROM ok_lang_features_values ORDER BY lang_id')->fetchAll(\PDO::FETCH_COLUMN));
        self::assertSame(1, $this->apply($applier, $this->line(['2', '10']))->skipped);
    }

    public function testUnsupportedAlphabetGetsStableNonemptyTokensInsteadOfAbortingPreflight(): void
    {
        [$applier, $map] = $this->environment();
        $line = $this->line(['2', '10']);
        foreach ($line['data']['option_records'] as $index => &$option) {
            $option['value'] = $index === 0 ? '😀' : '😁';
            foreach ($option['translations'] as &$translation) { $translation['value'] = $option['value']; }
            unset($translation);
        }
        unset($option);
        $this->apply($applier, $line);
        $tokens = OkayDatabase::pdo()->query('SELECT DISTINCT translit FROM ok_lang_features_values ORDER BY translit')->fetchAll(\PDO::FETCH_COLUMN);
        self::assertCount(2, $tokens);
        foreach ($tokens as $token) { self::assertMatchesRegularExpression('/^h[a-f0-9]{32}$/D', $token); }
        self::assertNotSame($map->localId(Contract::ENTITY_FEATURE_VALUE, '58:2'), $map->localId(Contract::ENTITY_FEATURE_VALUE, '58:10'));
    }

    public function testNewReviewedGroupsWithTheSameTokenShareOneValue(): void
    {
        [$applier, $map] = $this->environment();
        $line = $this->line(['2', '3', '10', '11']);
        $line['data']['option_records'][1] = $line['data']['option_records'][0];
        $line['data']['option_records'][1]['external_id'] = '3';
        $options = [];
        foreach ($line['data']['option_records'] as $record) {
            $display = array_column($record['translations'], 'value', 'language');
            $options[] = ['key' => '58:' . $record['external_id'], 'local_id' => null,
                'expected_source' => $display, 'expected_target' => null, 'display' => $display,
                'create_group' => (int)$record['external_id'] < 10 ? 'older' : 'newer'];
        }
        $this->set($applier, 'v5AdoptionPlan', $this->plan($options));
        $this->apply($applier, $line);
        $valueId = $map->localId(Contract::ENTITY_FEATURE_VALUE, '58:2');
        foreach (['3', '10', '11'] as $id) { self::assertSame($valueId, $map->localId(Contract::ENTITY_FEATURE_VALUE, '58:' . $id)); }
        self::assertSame(1, (int)OkayDatabase::pdo()->query('SELECT COUNT(*) FROM ok_features_values WHERE feature_id=7')->fetchColumn());
        self::assertSame(['Да', 'Так'], OkayDatabase::pdo()->query('SELECT value FROM ok_lang_features_values ORDER BY lang_id')->fetchAll(\PDO::FETCH_COLUMN));
        self::assertSame(1, $this->apply($applier, $line)->skipped);
    }

    /** @dataProvider pinnedModes */
    public function testFixedTargetsAndManualLinksRemainSeparate(bool $split): void
    {
        [$applier, $map] = $this->environment();
        $line = $this->line(['2', '10']);
        $values = OkayDatabase::service(EntityFactory::class)->get(FeaturesValuesEntity::class);
        $languages = OkayDatabase::service(Languages::class);
        $options = [];
        $expectedLinks = [];
        foreach ($line['data']['option_records'] as $index => $record) {
            $display = array_column($record['translations'], 'value', 'language');
            $languages->setLangId(1);
            $id = (int)$values->add(['feature_id' => 7, 'value' => $display['ru'], 'translit' => 'da']);
            $languages->setLangId(2);
            $values->update($id, ['value' => $display['uk'], 'translit' => 'da']);
            $languages->setLangId(1);
            $key = '58:' . $record['external_id'];
            if (!$split) { $map->recordCreate(Contract::ENTITY_FEATURE_VALUE, $key, $id, 'initial'); }
            $options[] = ['key' => $key, 'local_id' => $id,
                'expected_source' => $display, 'display' => $display,
                'expected_target' => ['id' => $id, 'feature_id' => 7, 'ru' => $display['ru'],
                    'uk' => $display['uk'], 'translit' => 'da', 'owner_keys' => [$key]]];
            if ($split) {
                $fixed = array_pop($options);
                $target = $fixed['expected_target']; $target['owner_keys'] = [];
                $options[] = ['key' => $key, 'mode' => 'preserve_existing_equivalent_set',
                    'local_ids' => [$id], 'expected_source' => $display, 'expected_targets' => [$target]];
            }
            OkayDatabase::pdo()->exec('INSERT INTO ok_products_features_values VALUES (' . (101+$index) . ',' . $id . ')');
            $expectedLinks[] = [101+$index, $id];
        }
        $this->set($applier, 'v5AdoptionPlan', $this->plan($options));
        $this->apply($applier, $line);
        if (!$split) { self::assertNotSame($map->localId(Contract::ENTITY_FEATURE_VALUE, '58:2'), $map->localId(Contract::ENTITY_FEATURE_VALUE, '58:10')); }
        else { self::assertNull($map->localId(Contract::ENTITY_FEATURE_VALUE, '58:2')); self::assertNull($map->localId(Contract::ENTITY_FEATURE_VALUE, '58:10')); }
        self::assertSame(2, (int)OkayDatabase::pdo()->query('SELECT COUNT(*) FROM ok_features_values WHERE feature_id=7')->fetchColumn());
        $links = OkayDatabase::pdo()->query('SELECT product_id,value_id FROM ok_products_features_values ORDER BY product_id')->fetchAll(\PDO::FETCH_NUM);
        self::assertSame($expectedLinks, array_map(static function (array $row): array { return array_map('intval', $row); }, $links));
        self::assertSame(1, $this->apply($applier, $line)->skipped);
    }

    public function pinnedModes(): array { return [[false], [true]]; }

    private function plan(array $options): V5AdoptionPlan
    {
        $parent = OkayDatabase::pdo()->query('SELECT url FROM ok_features WHERE id=7')->fetchColumn();
        $data = ['schema' => 1, 'source_instance' => 'test', 'channel_code' => 'test',
            'preserve_mapped_stock' => false, 'holds' => [], 'options' => $options,
            'parents' => [['source_id' => '58', 'local_id' => 7,
                'expected_source' => ['ru' => 'Серия', 'uk' => 'Серія', 'type' => 'list', 'unit' => null],
                'expected_target' => ['id' => 7, 'external_id' => '58', 'url' => $parent,
                    'owner_source_ids' => ['58'], 'ru' => 'Серия', 'uk' => 'Серія'],
                'display' => ['ru' => 'Серия', 'uk' => 'Серія']]]];
        $raw = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $path = tempnam(sys_get_temp_dir(), 'alias-plan-');
        file_put_contents($path, $raw);
        try { return V5AdoptionPlan::load($path, hash('sha256', $raw)); }
        finally { unlink($path); }
    }

    /** @dataProvider valueCapacities */
    public function testFullLongSourceValueRespectsTheActualLanguageColumn(int $capacity, int $errors): void
    {
        [$applier, $map] = $this->environment();
        OkayDatabase::pdo()->exec('ALTER TABLE ok_lang_features_values MODIFY value varchar(' . $capacity . ')');
        $line = $this->line(['2', '10']);
        $line['data']['option_records'][0]['value'] = str_repeat('a', 800);
        foreach ($line['data']['option_records'][0]['translations'] as &$translation) { $translation['value'] = str_repeat('a', 800); }
        unset($translation);
        $this->apply($applier, $line, $errors);
        self::assertNotNull($map->localId(Contract::ENTITY_FEATURE_VALUE, '58:10'), 'The healthy option after a rejected row must still apply');
        $longId = $map->localId(Contract::ENTITY_FEATURE_VALUE, '58:2');
        if ($errors === 0) {
            self::assertNotNull($longId);
            self::assertSame(str_repeat('a', 800), OkayDatabase::pdo()->query('SELECT value FROM ok_lang_features_values WHERE lang_id=1 AND feature_value_id=' . (int)$longId)->fetchColumn());
            self::assertSame(1, $this->apply($applier, $line)->skipped);
        } else { self::assertNull($longId); }
    }

    public function valueCapacities(): array { return [[1024, 0], [255, 1]]; }

    public function orders(): array
    {
        return [[['2', '10']], [['10', '2']]];
    }

    public function testExistingManagedDuplicateRepairPreservesLinksSeoAndManualValues(): void
    {
        self::assertTrue(class_exists('Okay\\Modules\\Format\\CoreSync\\Core\\Apply\\FeatureValueAliasMerger'), 'Existing duplicates need the native transactional repair');
        [$applier, $map] = $this->environment(true);
        $factory = OkayDatabase::service(EntityFactory::class);
        $values = $factory->get(FeaturesValuesEntity::class);
        $languages = OkayDatabase::service(Languages::class);
        $ids = [];
        foreach ($this->line(['2', '10'])['data']['option_records'] as $record) {
            $languages->setLangId(1);
            $id = (int)$values->add(['feature_id' => 7, 'value' => $record['value'], 'translit' => 'da']);
            $languages->setLangId(2);
            $values->update($id, ['value' => $record['translations'][1]['value'], 'translit' => 'da']);
            $ids[$record['external_id']] = $id;
            $map->recordCreate(Contract::ENTITY_FEATURE_VALUE, '58:' . $record['external_id'], $id, 'initial');
        }
        $languages->setLangId(1);
        $keep = $ids['2']; $drop = $ids['10'];
        $manual = (int)$values->add(['feature_id' => 7, 'value' => 'Manual', 'translit' => 'da']);
        $pdo = OkayDatabase::pdo();
        $pdo->exec('INSERT INTO ok_products_features_values VALUES (101,' . $keep . '),(101,' . $drop . '),(102,' . $drop . '),(103,' . $drop . '),(104,' . $manual . ')');
        $map->recordCreate(Contract::ENTITY_FEATURE_LINK, 'p101:v' . $keep, $keep, 'owned');
        $map->recordCreate(Contract::ENTITY_FEATURE_LINK, 'p102:v' . $drop, $drop, 'owned');
        $pdo->exec('CREATE TABLE ok_features_values_aliases_values (feature_alias_id int,value varchar(255),feature_id int,lang_id int,feature_value_id int) ENGINE=InnoDB');
        $pdo->exec("INSERT INTO ok_features_values_aliases_values VALUES (9,'Alias text',7,1," . $drop . ')');
        OkayDatabase::container()->bindServices(require '/workspace/Okay/Modules/Format/SeoFilter/Init/services.php');
        self::assertIsInt(OkayDatabase::service(\Okay\Core\Modules\Installer::class)->install('Format/SeoFilter'));
        $api = OkayDatabase::service(\Okay\Modules\Format\SeoFilter\Exchange\ExchangeApi::class);
        $pages = [];
        foreach ([[$keep], [$drop], [$keep, $drop]] as $index => $valueIds) {
            $pages[] = $api->saveLanding(null, ['category_id' => 4, 'brand_id' => null,
                'url' => 'merge-test-' . $index, 'redirect_from' => [], 'position' => $index,
                'visible' => true, 'robots' => 'index,follow', 'external_id' => null,
                'disabled_reason' => null, 'visible_products' => null,
                'conditions' => [['feature_id' => 7, 'value_ids' => $valueIds]],
                'translations' => [1 => ['name' => 'Landing ' . $index, 'name_h1' => 'Landing',
                    'meta_title' => '', 'meta_description' => '', 'meta_keywords' => '', 'annotation' => '', 'description' => '']]]);
        }
        $pdo->exec("UPDATE ok_format__seo_pages SET image='custom.jpg',priority=7,redirect_from_filter=0 WHERE id=" . $pages[1]);
        $pdo->exec('INSERT INTO ok_format__seo_pages_features (feature_id,feature_value_id,page_id,min,max) VALUES (8,0,' . $pages[1] . ',10,20)');
        $api->saveMeta(null,['category_id'=>4,'scope'=>'all','scope_category_ids'=>[],'type'=>'feature','feature_id'=>7,
            'second_feature_id'=>null,'enabled'=>true,'position'=>0,'robots'=>null,'external_id'=>null,'disabled_reason'=>null,
            'translations'=>[1=>['name_h1'=>'Original meta','meta_title'=>'Original','meta_description'=>'',
                'meta_keywords'=>'','annotation'=>'','description'=>'Keep this template']]]);
        $metaBefore = $pdo->query('SELECT * FROM ok_format__seo_meta')->fetchAll(\PDO::FETCH_ASSOC);
        $capability = new \Okay\Modules\Format\CoreSync\Core\FilterSeoCapability(
            static function (): bool { return true; }, static function () use ($api) { return $api; }, null);
        $merger = new \Okay\Modules\Format\CoreSync\Core\Apply\FeatureValueAliasMerger(
            OkayDatabase::service(\Okay\Core\Database::class), OkayDatabase::service(\Okay\Core\QueryFactory::class),
            OkayDatabase::service(\Aura\Sql\ExtendedPdo::class), OkayDatabase::service(\Okay\Core\Config::class), $capability);
        $groups = [['feature_id' => 7, 'keep_id' => $keep, 'drop_ids' => [$drop], 'owner_keys' => ['58:2', '58:10']]];
        $unsupportedBefore=$this->repairTables();
        $pdo->exec("UPDATE ok_modules SET version='9.9.9' WHERE vendor='Format' AND module_name='SeoFilter'");
        self::assertSame(0,$merger->merge($groups,$map));
        self::assertStringContainsString('version',implode(' ',$merger->warnings()));
        self::assertCount(1,$merger->skippedGroups());
        self::assertSame($unsupportedBefore,$this->repairTables());
        $sourceLine=$this->line(['2','10']);
        $this->set($applier,'v5Features',['58'=>$sourceLine]);
        $this->set($applier,'v5RequiredOptionKeys',['58:2'=>true,'58:10'=>true]);
        $preflight=new ReflectionMethod(Applier::class,'preflightV5Ownership');$preflight->setAccessible(true);$preflight->invoke($applier);
        $hold=new ReflectionMethod(Applier::class,'deferAliasRepairGroups');$hold->setAccessible(true);$hold->invoke($applier,$merger->skippedGroups());
        $phase=new ReflectionMethod(Applier::class,'applyFeatureV5Line');$phase->setAccessible(true);$phase->invoke($applier,$sourceLine,new ApplyStats());
        self::assertSame($keep,$map->localId(Contract::ENTITY_FEATURE_VALUE,'58:2'));
        self::assertSame($drop,$map->localId(Contract::ENTITY_FEATURE_VALUE,'58:10'),'Unsupported repair must preserve ownership proof for a later FULL');
        self::assertSame(2,(int)$pdo->query('SELECT COUNT(*) FROM ok_features_values WHERE id IN ('.$keep.','.$drop.')')->fetchColumn());
        $pdo->exec("UPDATE ok_modules SET version='0.1.1' WHERE vendor='Format' AND module_name='SeoFilter'");
        $pdo->exec('ALTER TABLE ok_format__seo_pages_features CHANGE feature_value_id unknown_value_id int NOT NULL');
        $unknownSchemaBefore=$this->repairTables();
        self::assertSame(0,$merger->merge($groups,$map));
        self::assertStringContainsString('columns',implode(' ',$merger->warnings()));
        self::assertSame($unknownSchemaBefore,$this->repairTables());
        $pdo->exec('ALTER TABLE ok_format__seo_pages_features CHANGE unknown_value_id feature_value_id int NOT NULL');
        $pdo->exec("INSERT INTO ok_features_values_aliases_values VALUES (9,'Conflicting manual text',7,1," . $keep . ')');
        $conflictBefore=$this->repairTables();
        try { $merger->merge($groups,$map); self::fail('Conflicting manual alias text must be retained'); }
        catch (\Okay\Modules\Format\CoreSync\Core\Exceptions\CoreSyncException $error) { self::assertStringContainsString('alias metadata',$error->getMessage()); }
        self::assertSame($conflictBefore,$this->repairTables());
        $pdo->exec('DELETE FROM ok_features_values_aliases_values WHERE feature_value_id=' . $keep);
        $before = $this->repairTables();
        $pdo->exec("CREATE TRIGGER reject_merge BEFORE DELETE ON ok_features_values FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='injected repair failure'");
        try { $merger->merge($groups, $map); self::fail('A failed repair must roll back'); }
        catch (\Okay\Modules\Format\CoreSync\Core\Exceptions\CoreSyncException $error) { self::assertNotEmpty($error->getMessage()); }
        self::assertSame($before, $this->repairTables());
        self::assertSame($drop, $map->localId(Contract::ENTITY_FEATURE_VALUE, '58:10'), 'Rollback must clear stale map IDs');
        $pdo->exec('DROP TRIGGER reject_merge');
        self::assertSame(1, $merger->merge($groups, $map));
        self::assertSame(1, (int)$pdo->query('SELECT COUNT(*) FROM ok_features_values WHERE id IN (' . $keep . ',' . $drop . ')')->fetchColumn());
        self::assertSame(1, (int)$pdo->query('SELECT COUNT(*) FROM ok_features_values WHERE id=' . $manual)->fetchColumn());
        self::assertSame($keep, $map->localId(Contract::ENTITY_FEATURE_VALUE, '58:10'));
        $links = $pdo->query('SELECT product_id,value_id FROM ok_products_features_values ORDER BY product_id,value_id')->fetchAll(\PDO::FETCH_NUM);
        self::assertSame([[101,$keep],[102,$keep],[103,$keep],[104,$manual]], array_map(static function (array $row): array { return array_map('intval',$row); },$links));
        self::assertSame('protected', $map->find(Contract::ENTITY_FEATURE_LINK, 'p101:v' . $keep)->applied_hash);
        self::assertSame('owned', $map->find(Contract::ENTITY_FEATURE_LINK, 'p102:v' . $keep)->applied_hash);
        self::assertNull($map->find(Contract::ENTITY_FEATURE_LINK, 'p102:v' . $drop));
        foreach ($pages as $id) {
            $page = $api->getLanding($id);
            self::assertTrue($page['visible']);
            self::assertSame([['feature_id'=>7,'value_ids'=>[$keep]]], $page['conditions']);
        }
        $custom = $api->getLanding($pages[1]);
        self::assertSame('custom.jpg',$custom['image']); self::assertSame(7,$custom['priority']);
        self::assertFalse($custom['redirect_from_filter']);
        self::assertSame([['feature_id'=>8,'min'=>'10.00','max'=>'20.00']],$custom['ranges']);
        self::assertSame($metaBefore,$pdo->query('SELECT * FROM ok_format__seo_meta')->fetchAll(\PDO::FETCH_ASSOC));
        self::assertSame((string)$keep, (string)$pdo->query('SELECT feature_value_id FROM ok_features_values_aliases_values')->fetchColumn());
        $after = $this->repairTables();
        self::assertSame(0, $merger->merge($groups, $map));
        self::assertSame($after, $this->repairTables());
    }


    public function testFreeValuesWithOneTranslitKeepTheirOwnText(): void
    {
        [$applier] = $this->environment();
        $method=new ReflectionMethod(Applier::class,'resolveFeatureValueId');$method->setAccessible(true);
        $first=$method->invoke($applier,7,'PRB-1',new ApplyStats());
        $second=$method->invoke($applier,7,'PRBM1',new ApplyStats());
        self::assertNotSame($first,$second);
        self::assertSame($first,$method->invoke($applier,7,' prb-1 ',new ApplyStats()));
        self::assertSame($second,$method->invoke($applier,7,'PRBM1',new ApplyStats()));
        $rows=OkayDatabase::pdo()->query('SELECT id,value,translit FROM ok_features_values WHERE id IN ('.(int)$first.','.(int)$second.') ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC);
        self::assertSame(['PRB-1','PRBM1'],array_column($rows,'value'));
        self::assertSame(['prbm1','prbm1h'.substr(hash('sha256','prbm1'),0,32)],array_column($rows,'translit'));
    }


    private function distinctCollisionLine(): array
    {
        $line=$this->line(['10','2']);
        foreach($line['data']['option_records']as&$o){$o['value']=$o['external_id']==='2'?'PRB-1':'PRBM1';foreach($o['translations']as&$t)$t['value']=$o['value'];unset($t);}unset($o);
        return $line;
    }

    public function testDistinctOptionsReceiveDistinctTokensInReverseInputOrder(): void
    {
        [$applier,$map]=$this->environment();$line=$this->distinctCollisionLine();
        $this->apply($applier,$line);
        $a=$map->localId(Contract::ENTITY_FEATURE_VALUE,'58:2');$b=$map->localId(Contract::ENTITY_FEATURE_VALUE,'58:10');
        self::assertNotSame($a,$b);
        $pdo=OkayDatabase::pdo();
        self::assertSame('prbm1',$pdo->query('SELECT translit FROM ok_features_values WHERE id='.(int)$a)->fetchColumn());
        self::assertSame('prbm1h'.substr(hash('sha256','prbm1'),0,32),$pdo->query('SELECT translit FROM ok_features_values WHERE id='.(int)$b)->fetchColumn());
        self::assertSame(1,$this->apply($applier,$line)->skipped);
    }

    public function testFormerlySharedOptionMapIsSplitWithoutRenamingOldValue(): void
    {
        [$applier,$map]=$this->environment();$line=$this->distinctCollisionLine();
        $pdo=OkayDatabase::pdo();$pdo->exec("INSERT INTO ok_features_values(feature_id,value,translit) VALUES(7,'PRB-1','prbm1')");$id=(int)$pdo->lastInsertId();
        foreach([1,2]as$lid)$pdo->exec("INSERT INTO ok_lang_features_values(feature_value_id,lang_id,value,translit,position) VALUES($id,$lid,'PRB-1','prbm1',0)");
        foreach($line['data']['option_records']as$o)$map->recordCreate(Contract::ENTITY_FEATURE_VALUE,'58:'.$o['external_id'],$id,hash('sha256',json_encode($o)));
        $this->apply($applier,$line);
        self::assertSame($id,$map->localId(Contract::ENTITY_FEATURE_VALUE,'58:2'));
        self::assertNotSame($id,$map->localId(Contract::ENTITY_FEATURE_VALUE,'58:10'));
        self::assertSame('PRB-1',$pdo->query('SELECT value FROM ok_features_values WHERE id='.$id)->fetchColumn());
        self::assertSame(1,$this->apply($applier,$line)->skipped);
    }


    public function testAutomaticOptionAvoidsManualTokenWithoutChangingManualValue(): void
    {
        [$applier,$map]=$this->environment();
        $values=OkayDatabase::service(EntityFactory::class)->get(FeaturesValuesEntity::class);
        OkayDatabase::service(Languages::class)->setLangId(1);
        $manual=(int)$values->add(['feature_id'=>7,'value'=>'PRB-1','translit'=>'prbm1']);
        $before=OkayDatabase::pdo()->query('SELECT * FROM ok_features_values WHERE id='.$manual)->fetch(\PDO::FETCH_ASSOC);
        $line=$this->distinctCollisionLine();$line['data']['option_records']=array_values(array_filter($line['data']['option_records'],static function($o){return $o['external_id']==='10';}));
        $this->apply($applier,$line);
        $id=$map->localId(Contract::ENTITY_FEATURE_VALUE,'58:10');
        self::assertNotSame($manual,$id);
        self::assertSame('prbm1h'.substr(hash('sha256','prbm1'),0,32),OkayDatabase::pdo()->query('SELECT translit FROM ok_features_values WHERE id='.(int)$id)->fetchColumn());
        self::assertSame($before,OkayDatabase::pdo()->query('SELECT * FROM ok_features_values WHERE id='.$manual)->fetch(\PDO::FETCH_ASSOC));
        self::assertSame(1,$this->apply($applier,$line)->skipped);
    }

    public function testExistingManagedFreeValuesWithDuplicateTokensKeepIdsAndGetDistinctTokens(): void
    {
        [$applier,$map]=$this->environment();$values=OkayDatabase::service(EntityFactory::class)->get(FeaturesValuesEntity::class);
        OkayDatabase::service(Languages::class)->setLangId(1);
        $first=(int)$values->add(['feature_id'=>7,'value'=>'PRB-1','translit'=>'prbm1']);
        $second=(int)$values->add(['feature_id'=>7,'value'=>'PRBM1','translit'=>'prbm1']);
        foreach([101=>$first,102=>$second]as$pid=>$id){OkayDatabase::pdo()->exec('INSERT INTO ok_products_features_values VALUES('.$pid.','.$id.')');$map->recordCreate(Contract::ENTITY_FEATURE_LINK,'p'.$pid.':v'.$id,$id,'owned');}
        $resolve=new ReflectionMethod(Applier::class,'resolveFeatureValueId');$resolve->setAccessible(true);
        self::assertSame($second,$resolve->invoke($applier,7,'PRBM1',new ApplyStats()));
        self::assertSame('prbm1h'.substr(hash('sha256','prbm1'),0,32),OkayDatabase::pdo()->query('SELECT translit FROM ok_features_values WHERE id='.$second)->fetchColumn());
        self::assertSame('prbm1',OkayDatabase::pdo()->query('SELECT translit FROM ok_features_values WHERE id='.$first)->fetchColumn());
        self::assertSame($second,$resolve->invoke($applier,7,'PRBM1',new ApplyStats()));
        self::assertSame(2,(int)OkayDatabase::pdo()->query('SELECT COUNT(*) FROM ok_features_values')->fetchColumn());
    }

    public function testNormalizedLookupSeesValuesPastTheNativeDefaultPage(): void
    {
        [$applier]=$this->environment();
        $values=OkayDatabase::service(EntityFactory::class)->get(FeaturesValuesEntity::class);
        $languages=OkayDatabase::service(Languages::class);$languages->setLangId(1);
        for($i=0;$i<105;++$i) { $values->add(['feature_id'=>7,'value'=>'Earlier '.$i,'translit'=>'earlier'.$i]); }
        $last=(int)$values->add(['feature_id'=>7,'value'=>'PRB-1','translit'=>'legacy-prbm1']);
        $resolve=new ReflectionMethod(Applier::class,'resolveFeatureValueId');$resolve->setAccessible(true);
        self::assertSame($last,$resolve->invoke($applier,7,'prb-1',new ApplyStats()));
        self::assertSame(106,(int)OkayDatabase::pdo()->query('SELECT COUNT(*) FROM ok_features_values')->fetchColumn());
    }

    /** @dataProvider repairLabels */
    public function testFullActuallyInvokesNativeDuplicateRepair(string $first, string $second, string $token): void
    {
        [$unused,$map]=$this->environment(true);$factory=OkayDatabase::service(EntityFactory::class);$values=$factory->get(FeaturesValuesEntity::class);$languages=OkayDatabase::service(Languages::class);$ids=[];
        $line=$this->line(['2','10']);
        foreach($line['data']['option_records'] as $i=>&$option) { $option['value']=$i===0?$first:$second; $option['translations'][0]['value']=$option['value']; } unset($option);
        foreach($line['data']['option_records']as$o){
            $languages->setLangId(1);$id=(int)$values->add(['feature_id'=>7,'value'=>$o['value'],'translit'=>$o['external_id']==='2'?'da':$token]);
            $languages->setLangId(2);$values->update($id,['value'=>$o['translations'][1]['value'],'translit'=>'da']);$ids[]=$id;
            $map->recordCreate(Contract::ENTITY_FEATURE_VALUE,'58:'.$o['external_id'],$id,'old');
        }
        $languages->setLangId(1);$pdo=OkayDatabase::pdo();foreach([101,102]as$i=>$pid){$pdo->exec('INSERT INTO ok_products_features_values VALUES('.$pid.','.$ids[$i].')');$map->recordCreate(Contract::ENTITY_FEATURE_LINK,'p'.$pid.':v'.$ids[$i],$ids[$i],'owned');}
        $env=$this->nativeFullEnv();
        $merger=new \Okay\Modules\Format\CoreSync\Core\Apply\FeatureValueAliasMerger(OkayDatabase::service(\Okay\Core\Database::class),OkayDatabase::service(\Okay\Core\QueryFactory::class),OkayDatabase::service(\Aura\Sql\ExtendedPdo::class),OkayDatabase::service(\Okay\Core\Config::class),$this->createMock(\Okay\Modules\Format\CoreSync\Core\FilterSeoCapability::class));
        $this->set($env->applier,'featureValueAliasMerger',$merger);$package=$this->nativeFull([$line]);
        try{[$status,$stats]=$this->runNativeFull($env->applier,$package);self::assertSame('applied',$status);self::assertSame(0,$stats->errors);self::assertSame(1,(int)$pdo->query('SELECT COUNT(*) FROM ok_features_values')->fetchColumn());self::assertSame([$ids[0],$ids[0]],array_map('intval',$pdo->query('SELECT value_id FROM ok_products_features_values ORDER BY product_id')->fetchAll(\PDO::FETCH_COLUMN)));}finally{$this->removeNativePackage($package);}
    }

    public function repairLabels(): array { return [['Да','да','da'],[' A  B ','a b','ab-legacy']]; }

    public function testFullRepairsFreeValuesEvenWhenProductHashesMatch(): void
    {
        [$unused,$map]=$this->environment(true);$pdo=OkayDatabase::pdo();$old=$map->find(Contract::ENTITY_FEATURE,'58');$map->removeChecked($old);$pdo->exec("UPDATE ok_features SET external_id='attr-manufacturer-article' WHERE id=7");
        $feature=['external_id'=>'attr-manufacturer-article','data'=>['name'=>'Серия','type'=>'text','unit'=>null,'filterable'=>false,'options'=>[],'translations'=>[],'option_records'=>[]]];
        $feature['hash']=\Okay\Modules\Format\CoreSync\Core\Apply\FilterSeoRowValidator::canonicalHash($feature['data']);$map->recordCreate(Contract::ENTITY_FEATURE,$feature['external_id'],7,$feature['hash']);
        $values=OkayDatabase::service(EntityFactory::class)->get(FeaturesValuesEntity::class);$languages=OkayDatabase::service(Languages::class);$languages->setLangId(1);$oldId=(int)$values->add(['feature_id'=>7,'value'=>'PRB-1','translit'=>'prbm1']);
        $env=$this->nativeFullEnv();$rows=[];$sample=json_decode(explode("\n",gzdecode(file_get_contents('/cs/tests/Modules/Format/CoreSync/fixtures/golden-variant-old-price/full/products-0001.ndjson.gz')))[0],true);
        foreach(['1'=>'PRB-1','2'=>'PRBM1']as$external=>$text){$external=(string)$external;
            $d=$sample['data'];$d['variants']=[$d['variants'][0]];$d['source_identity']['instance']='i18n-fixture';$d['source_identity']['id']=(string)(500+(int)$external);$d['brand_external_id']=null;$d['categories']=['primary'=>null,'additional'=>[]];$d['slug']='p4-product-'.$external;$d['images']=[];$d['documents']=[];$d['feature_values']=[['feature_external_id'=>$feature['external_id'],'value'=>$text]];
            $d['translations'][]=array_replace($d['translations'][0],['language'=>'uk']);$d['variants'][0]['external_id']=$external;$d['variants'][0]['source_identity']['instance']='i18n-fixture';$d['variants'][0]['source_identity']['id']=(string)(600+(int)$external);unset($d['variants'][0]['old_price']);$d['variants'][0]['sku']='P4-'.$external;
            $hash=\Okay\Modules\Format\CoreSync\Core\Apply\FilterSeoRowValidator::canonicalHash($d);$pid=100+(int)$external;$map->recordCreate(Contract::ENTITY_PRODUCT,$external,$pid,$hash);$env->prod->rows[$pid]=['id'=>$pid,'url'=>$d['slug'],'external_id'=>$external];
            $pdo->exec('INSERT INTO ok_products_features_values VALUES('.$pid.','.$oldId.')');$map->recordCreate(Contract::ENTITY_FEATURE_LINK,'p'.$pid.':v'.$oldId,$oldId,'owned');$rows[]=['external_id'=>$external,'data'=>$d];
        }
        $package=$this->nativeFull([$feature],$rows);
        try{[$status,$stats]=$this->runNativeFull($env->applier,$package);self::assertSame('applied',$status);self::assertSame(0,$stats->errors);$texts=$pdo->query('SELECT fv.value FROM ok_products_features_values pf JOIN ok_features_values fv ON fv.id=pf.value_id ORDER BY pf.product_id')->fetchAll(\PDO::FETCH_COLUMN);self::assertSame(['PRB-1','PRBM1'],$texts);[$status,$repeat]=$this->runNativeFull($env->applier,$package);self::assertSame('applied',$status);self::assertSame(0,$repeat->featureLinksAdded);self::assertSame(0,$repeat->featureLinksRemoved);}finally{$this->removeNativePackage($package);}
    }

    private function repairTables(): array
    {
        $result = [];
        foreach (['features_values','lang_features_values','products_features_values','format__coresync_map',
            'format__seo_pages','lang_format__seo_pages','format__seo_pages_features','features_values_aliases_values'] as $name) {
            $rows = OkayDatabase::pdo()->query('SELECT * FROM ok_' . $name)->fetchAll(\PDO::FETCH_ASSOC);
            usort($rows, static function(array $a,array $b):int { return strcmp(json_encode($a),json_encode($b)); });
            $result[$name] = $rows;
        }
        return $result;
    }

    private function assertProductLinks(Applier $applier, int $valueId): void
    {
        $method = new ReflectionMethod(Applier::class, 'reconcileProductFeatureValues');
        $method->setAccessible(true);
        foreach ([101 => '2', 102 => '10'] as $product => $option) {
            $stats = new ApplyStats();
            $method->invoke($applier, $product, [['feature_external_id' => '58', 'option_external_id' => $option]], $stats);
            self::assertSame(1, $stats->featureLinksAdded);
            $repeat = new ApplyStats();
            $method->invoke($applier, $product, [['feature_external_id' => '58', 'option_external_id' => $option]], $repeat);
            self::assertSame(0, $repeat->featureLinksAdded);
        }
        $links = OkayDatabase::pdo()->query('SELECT product_id,value_id FROM ok_products_features_values ORDER BY product_id')->fetchAll(\PDO::FETCH_NUM);
        self::assertSame([[101, $valueId], [102, $valueId]], array_map(static function (array $row): array { return array_map('intval', $row); }, $links));
    }

    private function apply(Applier $applier, array $line, int $errors = 0, ?array $required = null): ApplyStats
    {
        $this->set($applier, 'v5Features', ['58' => $line]);
        $keys = [];
        foreach ($line['data']['option_records'] as $option) { $keys['58:' . $option['external_id']] = true; }
        $this->set($applier, 'v5RequiredOptionKeys', $required ?? $keys);
        $preflight = new ReflectionMethod(Applier::class, 'preflightV5Ownership');
        $preflight->setAccessible(true);
        $preflight->invoke($applier);
        $method = new ReflectionMethod(Applier::class, 'applyFeatureV5Line');
        $method->setAccessible(true);
        $stats = new ApplyStats();
        $method->invoke($applier, $line, $stats);
        self::assertSame($errors, $stats->errors);
        return $stats;
    }

    private function environment(bool $nativeMap = false): array
    {
        OkayDatabase::reset();
        $pdo = OkayDatabase::pdo();
        $columns = $pdo->query('SHOW COLUMNS FROM ok_features')->fetchAll(\PDO::FETCH_COLUMN);
        foreach (array_diff(FeaturesEntity::getFields(), $columns) as $column) {
            $pdo->exec("ALTER TABLE ok_features ADD `$column` varchar(512) NOT NULL DEFAULT ''");
        }
        $pdo->exec("UPDATE ok_features SET external_id='58',visible=1 WHERE id=7");
        $pdo->exec('CREATE TABLE ok_lang_features (feature_id int, lang_id int, name varchar(255), description text)');
        $pdo->exec("INSERT INTO ok_lang_features VALUES (7,1,'Серия',''),(7,2,'Серія','')");
        $pdo->exec('DELETE FROM ok_features_values');
        $pdo->exec('ALTER TABLE ok_features_values MODIFY value varchar(1024), ADD to_index tinyint DEFAULT 1, ADD external_id varchar(64)');
        $pdo->exec('CREATE TABLE ok_lang_features_values (feature_value_id int, lang_id int, value varchar(1024), translit varchar(255), position int DEFAULT 0, PRIMARY KEY(feature_value_id,lang_id))');
        $pdo->exec('CREATE TABLE ok_products_features_values (product_id int, value_id int)');
        $factory = OkayDatabase::service(EntityFactory::class);
        if ($nativeMap) {
            $pdo->exec('CREATE TABLE ok_format__coresync_map (id int AUTO_INCREMENT PRIMARY KEY,entity_type varchar(64),external_id varchar(64),local_id int,applied_hash varchar(64),image_state varchar(255),UNIQUE KEY identity (entity_type,external_id)) ENGINE=InnoDB');
        }
        $map = new MapGateway($nativeMap ? $factory->get(\Okay\Modules\Format\CoreSync\Entities\CoreSyncMapEntity::class) : new MapEntityStub());
        $map->recordCreate(Contract::ENTITY_FEATURE, '58', 7, 'feature-hash');
        $applier = (new ReflectionClass(Applier::class))->newInstanceWithoutConstructor();
        foreach (['map' => $map, 'languages' => OkayDatabase::service(Languages::class),
            'featuresEntity' => $factory->get(FeaturesEntity::class),
            'featuresValuesEntity' => $factory->get(FeaturesValuesEntity::class),
            'v5LinkLanguageIds' => ['ru' => 1, 'uk' => 2],
            'schemaMajor' => 5, 'manifestLanguage' => 'ru', 'productContentLanguageIds' => ['ru' => 1, 'uk' => 2],
        ] as $key => $value) { $this->set($applier, $key, $value); }
        return [$applier, $map];
    }

    private function set(Applier $applier, string $key, $value): void
    {
        $property = new ReflectionProperty(Applier::class, $key);
        $property->setAccessible(true);
        $property->setValue($applier, $value);
    }

    private function line(array $ids): array
    {
        $records = [];
        foreach ($ids as $id) {
            $ru = $id === '2' ? 'Да' : 'да';
            $uk = $id === '2' ? 'Так' : 'так';
            $records[] = ['external_id' => $id, 'value' => $ru,
                'translations' => [['language' => 'ru', 'value' => $ru], ['language' => 'uk', 'value' => $uk]]];
        }
        return ['external_id' => '58', 'hash' => 'feature-hash', 'data' => [
            'name' => 'Серия', 'type' => 'list', 'unit' => null, 'filterable' => true,
            'translations' => [['language' => 'ru', 'name' => 'Серия'], ['language' => 'uk', 'name' => 'Серія']],
            'option_records' => $records,
        ]];
    }
}
