<?php
namespace Okay\Modules\Format\CoreSync\Core\Apply;

use Aura\Sql\ExtendedPdo;
use Okay\Core\Config;
use Okay\Core\Database;
use Okay\Core\QueryFactory;
use Okay\Core\ServiceLocator;
use Okay\Modules\Format\SeoFilter\Helpers\SeoPagesCacheHelper;
use Okay\Modules\Format\CoreSync\Core\Contract;
use Okay\Modules\Format\CoreSync\Core\Exceptions\CoreSyncException;
use Okay\Modules\Format\CoreSync\Core\FilterSeoCapability;

/** Repair only reviewed, source-resolved automatic aliases in a native FULL. */
final class FeatureValueAliasMerger
{
    private $db;
    private $queries;
    private $pdo;
    private $config;
    private $seo;
    private $skipped=[];
    private $warnings=[];

    public function __construct(Database $db, QueryFactory $queries, ExtendedPdo $pdo, Config $config, FilterSeoCapability $seo)
    {
        $this->db=$db; $this->queries=$queries; $this->pdo=$pdo; $this->config=$config; $this->seo=$seo;
    }

    public function merge(array $groups, MapGateway $map): int
    {
        $merged=0; $this->skipped=[]; $this->warnings=[];
        foreach ($groups as $group) {
            $drops=array_values(array_unique(array_map('intval',$group['drop_ids'])));
            if ($drops===[] || $this->rows('SELECT id FROM __features_values WHERE id IN (:ids)',['ids'=>$drops])===[]) { continue; }
            $keep=(int)$group['keep_id']; $feature=(int)$group['feature_id'];
            if ($keep<1 || $feature<1 || in_array($keep,$drops,true) || min($drops)<1) { $this->fail('invalid group'); }
            $engines=$this->engines();
            $unsupported=$this->seoSupport($engines);
            if ($unsupported!==null) {
                $this->skipped[]=$group;
                $this->warnings[]='CoreSync alias repair deferred: '.$unsupported.'; existing value owners and references retained';
                continue;
            }
            foreach (['features_values','lang_features_values','products_features_values','format__coresync_map'] as $table) { $this->requireEngine($engines,$table); }
            if ($this->pdo->inTransaction() || !$this->pdo->beginTransaction()) { $this->fail('exclusive transaction unavailable'); }
            try {
                $ids=array_merge([$keep],$drops);
                $physical=$this->rows('SELECT id,feature_id,value,translit FROM __features_values WHERE id IN (:ids) ORDER BY id FOR UPDATE',['ids'=>$ids]);
                if (count($physical)!==count($ids)) { $this->fail('physical target missing'); }
                $token=null;
                foreach ($physical as $row) {
                    if ((int)$row->feature_id!==$feature || (string)$row->translit==='') { $this->fail('physical feature/token drift'); }
                    if (!isset($group['allowed_normalized_values']) && $token!==null && $token!==(string)$row->translit) { $this->fail('physical tokens differ'); }
                    $token=(string)$row->translit;
                }
                $this->assertMeanings($physical, $group['allowed_normalized_values'] ?? null);
                $this->rows('SELECT id FROM __format__coresync_map WHERE entity_type IN (:types) AND local_id IN (:ids) FOR UPDATE',
                    ['types'=>[Contract::ENTITY_FEATURE_VALUE,Contract::ENTITY_FEATURE_LINK,Contract::ENTITY_FEATURE_LINK_ADOPTION],'ids'=>$ids]);
                $ageOrder=$this->owners($group,$map,$ids);
                foreach ($drops as $drop) {
                    if ($map->findByLocalId(Contract::ENTITY_FEATURE_LINK_ADOPTION,$drop)!==[]) { $this->fail('reviewed link-adoption target is pinned'); }
                }
                $this->languages($ids,$keep,$ageOrder,$token,$group['allowed_normalized_values'] ?? null);
                $links=$this->rows('SELECT product_id,value_id FROM __products_features_values WHERE value_id IN (:ids) ORDER BY product_id,value_id FOR UPDATE',['ids'=>$ids]);
                $products=[];
                foreach ($links as $link) { $products[(int)$link->product_id][(int)$link->value_id]=true; }
                $this->moveLinks($products,$ids,$keep,$drops,$map);
                $this->moveAliases($engines,$drops,$keep);
                $this->moveSeo($engines,$drops,$keep,$feature);
                foreach ($drops as $drop) {
                    foreach ($map->findByLocalId(Contract::ENTITY_FEATURE_VALUE,$drop) as $owner) {
                        $map->recordUpdateChecked($owner,$keep,(string)$owner->applied_hash);
                    }
                }
                $this->query('DELETE FROM __lang_features_values WHERE feature_value_id IN (:ids)',['ids'=>$drops]);
                $this->query('DELETE FROM __features_values WHERE id IN (:ids)',['ids'=>$drops]);
                if ($this->rows('SELECT id FROM __features_values WHERE id IN (:ids)',['ids'=>$drops])!==[]
                    || $this->rows('SELECT product_id FROM __products_features_values WHERE value_id IN (:ids)',['ids'=>$drops])!==[]) { $this->fail('delete readback mismatch'); }
                if (!$this->pdo->commit()) { $this->fail('commit failed'); }
                ++$merged;
            } catch (\Throwable $error) {
                if ($this->pdo->inTransaction()) { $this->pdo->rollBack(); }
                $map->clearLocalIdCache();
                if ($error instanceof CoreSyncException) { throw $error; }
                throw new CoreSyncException('CoreSync alias repair failed',0,$error);
            }
        }
        return $merged;
    }

    public function skippedGroups(): array { return $this->skipped; }
    public function warnings(): array { return $this->warnings; }

    private function seoSupport(array $engines): ?string
    {
        if (!isset($engines['format__seo_pages_features'])) { return null; }
        if ($engines['format__seo_pages_features']!=='innodb') { return 'SeoFilter conditions table is not InnoDB'; }
        $table=(string)$this->config->get('db_prefix').'format__seo_pages_features';
        $columns=$this->rows('SELECT COLUMN_NAME,DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=:table',['table'=>$table]);
        $actual=[];
        foreach ($columns as $column) { $actual[(string)$column->COLUMN_NAME]=(string)$column->DATA_TYPE; }
        $expected=['feature_id'=>'int','feature_value_id'=>'int','page_id'=>'int','min'=>'decimal','max'=>'decimal'];
        ksort($actual); ksort($expected);
        if ($actual!==$expected) { return 'unrecognized SeoFilter condition columns'; }
        $versions=$this->rows("SELECT version FROM __modules WHERE vendor='Format' AND module_name='SeoFilter'");
        if (count($versions)!==1 || !in_array((string)$versions[0]->version,['0.1.0','0.1.1'],true)) {
            return 'unsupported SeoFilter version';
        }
        if ($this->seo->api()===null || !method_exists(SeoPagesCacheHelper::class,'purgeFileCache')) {
            return 'SeoFilter registry unavailable';
        }
        return null;
    }

    private function owners(array $group, MapGateway $map, array $ids): array
    {
        $allowed=$group['owner_keys']; $order=[]; $seen=[];
        foreach ($ids as $id) {
            $owners=$map->findByLocalId(Contract::ENTITY_FEATURE_VALUE,$id);
            if ($owners===[]) { $this->fail('unmanaged value'); }
            foreach ($owners as $owner) {
                if (!in_array((string)$owner->external_id,$allowed,true)) { $this->fail('foreign or fixed value owner'); }
                $seen[(string)$owner->external_id]=(int)$owner->local_id;
            }
        }
        usort($allowed,static function(string $a,string $b):int {
            $left=explode(':',$a,2)[1]; $right=explode(':',$b,2)[1];
            return strlen($left)<=>strlen($right) ?: strcmp($left,$right);
        });
        foreach ($allowed as $key) { if (isset($seen[$key])) { $order[$seen[$key]]=$seen[$key]; } }
        if ($order===[] || reset($order)!==(int)$group['keep_id']) { $this->fail('oldest mapped source target changed'); }
        return array_values($order);
    }

    /** Source-normalized alias proof never permits unrelated stored meanings. */
    private function assertMeanings(array $rows, ?array $allowed): void
    {
        if ($allowed === null) { return; }
        $meanings = [];
        foreach ($rows as $row) { $meanings[FeatureValueIdentity::normalize((string)$row->value)] = true; }
        if (count($meanings) < 2) { return; }
        foreach (array_keys($meanings) as $meaning) {
            if (!in_array($meaning, $allowed, true)) { $this->fail('stored meanings are not source aliases'); }
        }
    }

    private function languages(array $ids,int $keep,array $ageOrder,string $fallback,?array $allowed): void
    {
        $rows=$this->rows('SELECT * FROM __lang_features_values WHERE feature_value_id IN (:ids) ORDER BY lang_id,feature_value_id FOR UPDATE',['ids'=>$ids]);
        $tokens=[]; $byId=[]; $present=[]; $byLanguage=[];
        foreach ($rows as $row) {
            $lang=(int)$row->lang_id; $token=$row->translit===null?$fallback:(string)$row->translit;
            if ($allowed === null && isset($tokens[$lang]) && $tokens[$lang]!==$token) { $this->fail('localized token drift'); }
            $byLanguage[$lang][]=$row;
            $tokens[$lang]=$token; $byId[(int)$row->feature_value_id][]=$row;
            if ((int)$row->feature_value_id===$keep) { $present[$lang]=true; }
        }
        foreach ($byLanguage as $localized) { $this->assertMeanings($localized,$allowed); }
        foreach ($ageOrder as $id) {
            foreach ($byId[$id]??[] as $row) {
                $lang=(int)$row->lang_id;
                if (isset($present[$lang])) { continue; }
                $copy=(array)$row; $copy['feature_value_id']=$keep;
                $this->insert('__lang_features_values',$copy); $present[$lang]=true;
            }
        }
    }

    private function moveLinks(array $products,array $ids,int $keep,array $drops,MapGateway $map): void
    {
        $obsolete=[];
        foreach ($drops as $drop) {
            foreach ($map->findByLocalId(Contract::ENTITY_FEATURE_LINK,$drop) as $row) {
                if (!preg_match('/^p([1-9][0-9]*):v'. $drop .'$/D',(string)$row->external_id)
                    || !in_array((string)$row->applied_hash,['owned','protected'],true)) { $this->fail('ambiguous old link ledger'); }
                $obsolete[(string)$row->external_id]=$row;
            }
        }
        foreach ($products as $product=>$linked) {
            $manual=false; $hasLedger=false;
            foreach (array_keys($linked) as $id) {
                $row=$map->find(Contract::ENTITY_FEATURE_LINK,'p'.$product.':v'.$id);
                if ($row===null) { $manual=true; continue; }
                if (!in_array((string)$row->applied_hash,['owned','protected'],true)) { $this->fail('ambiguous current link ledger'); }
                $hasLedger=true; $manual=$manual || (string)$row->applied_hash==='protected';
            }
            if (!isset($linked[$keep])) { $this->insert('__products_features_values',['product_id'=>$product,'value_id'=>$keep]); }
            $key='p'.$product.':v'.$keep; $current=$map->find(Contract::ENTITY_FEATURE_LINK,$key);
            if ($hasLedger || $current!==null) {
                $state=$manual?'protected':'owned';
                if ($current===null) { $map->recordCreateChecked(Contract::ENTITY_FEATURE_LINK,$key,$keep,$state); }
                elseif ((string)$current->applied_hash!==$state) { $map->recordUpdateChecked($current,$keep,$state); }
            }
        }
        $this->query('DELETE FROM __products_features_values WHERE value_id IN (:ids)',['ids'=>$drops]);
        foreach ($obsolete as $row) { $map->removeChecked($row); }
        foreach (array_keys($products) as $product) {
            $rows=$this->rows('SELECT product_id FROM __products_features_values WHERE product_id=:product AND value_id=:keep',['product'=>$product,'keep'=>$keep]);
            if (count($rows)!==1) { $this->fail('product link union readback mismatch'); }
        }
    }

    private function moveAliases(array $engines,array $drops,int $keep): void
    {
        if (!isset($engines['features_values_aliases_values'])) { return; }
        $this->requireEngine($engines,'features_values_aliases_values');
        $rows=$this->rows('SELECT * FROM __features_values_aliases_values WHERE feature_value_id IN (:ids) FOR UPDATE',['ids'=>array_merge([$keep],$drops)]);
        $present=[]; $labels=[];
        foreach ($rows as $row) {
            if ((int)$row->feature_value_id!==$keep) { continue; }
            $identity=$row->feature_alias_id.':'.$row->feature_id.':'.$row->lang_id;
            $labels[$identity]=(string)$row->value;
            $copy=(array)$row; unset($copy['feature_value_id']); $present[json_encode($copy,JSON_THROW_ON_ERROR)]=true;
        }
        foreach ($rows as $row) {
            if ((int)$row->feature_value_id===$keep) { continue; }
            $identity=$row->feature_alias_id.':'.$row->feature_id.':'.$row->lang_id;
            if (isset($labels[$identity]) && $labels[$identity] !== (string)$row->value) { $this->fail('conflicting native value alias metadata'); }
            $labels[$identity]=(string)$row->value;
            $copy=(array)$row; unset($copy['feature_value_id']); $key=json_encode($copy,JSON_THROW_ON_ERROR);
            if (!isset($present[$key])) { $copy['feature_value_id']=$keep; $this->insert('__features_values_aliases_values',$copy); $present[$key]=true; }
        }
        $this->query('DELETE FROM __features_values_aliases_values WHERE feature_value_id IN (:ids)',['ids'=>$drops]);
    }

    private function moveSeo(array $engines,array $drops,int $keep,int $feature): void
    {
        if (!isset($engines['format__seo_pages_features'])) { return; }
        $rows=$this->rows('SELECT * FROM __format__seo_pages_features WHERE feature_value_id IN (:ids) FOR UPDATE',['ids'=>$drops]);
        if ($rows===[]) { return; }
        $this->requireEngine($engines,'format__seo_pages_features');
        $all=$this->rows('SELECT * FROM __format__seo_pages_features WHERE feature_value_id IN (:ids) FOR UPDATE',
            ['ids'=>array_merge([$keep],$drops)]);
        $present=[];
        foreach ($all as $row) {
            if ((int)$row->feature_value_id===$keep) { $present[$this->conditionKey((array)$row)]=true; }
        }
        foreach ($rows as $row) {
            if ((int)$row->feature_id!==$feature) { $this->fail('SeoFilter feature/value mismatch'); }
            $copy=(array)$row; $copy['feature_value_id']=$keep;
            $key=$this->conditionKey($copy);
            if (!isset($present[$key])) { $this->insert('__format__seo_pages_features',$copy); $present[$key]=true; }
        }
        $this->query('DELETE FROM __format__seo_pages_features WHERE feature_value_id IN (:ids)',['ids'=>$drops]);
        if ($this->rows('SELECT page_id FROM __format__seo_pages_features WHERE feature_value_id IN (:ids)',['ids'=>$drops])!==[]) {
            $this->fail('SeoFilter condition readback mismatch');
        }
        ServiceLocator::getInstance()->getService(SeoPagesCacheHelper::class)->purgeFileCache();
    }

    private function conditionKey(array $row): string
    {
        return implode('|',[(int)$row['feature_id'],(int)$row['feature_value_id'],(int)$row['page_id'],
            (string)$row['min'],(string)$row['max']]);
    }

    private function engines(): array
    {
        $suffixes=['features_values','lang_features_values','products_features_values','format__coresync_map',
            'features_values_aliases_values','format__seo_pages_features'];
        $prefix=(string)$this->config->get('db_prefix');
        $names=array_map(static function(string $s)use($prefix):string{return $prefix.$s;},$suffixes);
        $result=[];
        foreach ($this->rows('SELECT TABLE_NAME,ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN (:tables)',['tables'=>$names]) as $row) {
            $result[substr((string)$row->TABLE_NAME,strlen($prefix))]=strtolower((string)$row->ENGINE);
        }
        return $result;
    }

    private function requireEngine(array $engines,string $table): void
    {
        if (($engines[$table]??null)!=='innodb') { $this->fail('repair requires InnoDB '.$table); }
    }

    private function insert(string $table,array $values): void
    {
        $query=$this->queries->newInsert(); $query->into($table)->cols($values);
        if ($this->db->query($query)===false) { $this->fail('insert failed'); }
    }

    private function rows(string $sql,array $values=[]): array { $this->query($sql,$values); return $this->db->results(); }
    private function query(string $sql,array $values=[]): void
    {
        $query=$this->queries->newSqlQuery(); $query->setStatement($sql); $query->bindValues($values);
        if ($this->db->query($query)===false) { $this->fail('database operation failed'); }
    }
    private function fail(string $reason): void { throw new CoreSyncException('CoreSync alias repair: '.$reason); }
}
