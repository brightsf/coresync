<?php
namespace Tests\Modules\Format\CoreSync;

use Okay\Modules\Format\CoreSync\Core\VariantInventory;
use PHPUnit\Framework\TestCase;
use Okay\Core\Database;
use Okay\Core\Languages;
use Okay\Core\QueryFactory;
use Okay\Core\QueryFactory\SqlQuery;
use Okay\Core\Settings;
use Okay\Modules\Format\CoreSync\Core\Apply\ApplyStats;
use Okay\Modules\Format\CoreSync\Core\Apply\FilterSeoRowValidator;
use Okay\Modules\Format\CoreSync\Core\Exceptions\ManifestException;
use Okay\Modules\Format\CoreSync\Core\ProductV5Validator;
use Okay\Modules\Format\CoreSync\Core\VariantInventoryStore;
use Tests\Modules\Format\CoreSync\Support\BuildsNativeFullHarness;

require_once __DIR__.'/Support/BuildsNativeFullHarness.php';

final class VariantInventoryPathTest extends TestCase
{
    use BuildsNativeFullHarness;

    /** @dataProvider acceptedPaths */
    public function testAcceptedLinksRemainByteExact(string $path): void
    {
        $issues=[];$rows=VariantInventory::replacement(['action'=>'replace','rows'=>[$this->row('offer:1',$path)]],$issues);
        self::assertSame([$this->row('offer:1',$path)],$rows);self::assertSame([],$issues);
    }
    public function acceptedPaths(): array
    {
        $base='/matching?match_id=1&supplier_offer_id=2&import_profile_id=3';
        return [[$base],[$base.'&return_product_id=4'],[$base.'&return_variant_id=5'],[$base.'&return_product_id=4&return_variant_id=5'],['/catalog/products/4/edit?tab=variants&variant=5']];
    }
    /** @dataProvider rejectedPaths */
    public function testBadLinkRetainsStockAndReportsRowWithoutAbortingOtherRows($path): void
    {
        $issues=[];$rows=VariantInventory::replacement(['action'=>'replace','rows'=>[$this->row('offer:1',$path),$this->row('offer:2','/matching?match_id=1&supplier_offer_id=2&import_profile_id=3')]],$issues);
        self::assertCount(2,$rows);self::assertNull($rows[0]['core_path']);self::assertSame(7,$rows[0]['quantity']);self::assertSame('offer:1',$issues[0]['row_key']);self::assertSame('invalid_core_path',$issues[0]['code']);self::assertNotNull($rows[1]['core_path']);
    }
    public function rejectedPaths(): array
    {
        $base='/matching?match_id=1&supplier_offer_id=2&import_profile_id=3';
        return [[$base.'&unknown=1'],[$base.'&return_product_id=0'],[$base.'&return_variant_id=-1'],[$base.'&return_product_id=4&return_product_id=6'],[$base.'&return_variant_id=5&return_product_id=4'],['https://evil.example/'],['//evil.example/'],[null],[123],[[]],[true]];
    }
    public function testSmartyRendersAcceptedLinkAndOmitsInvalidAnchor(): void
    {
        $path='/matching?match_id=1&supplier_offer_id=2&import_profile_id=3&return_product_id=4&return_variant_id=5';
        $smarty=new \Smarty();$dir=sys_get_temp_dir().'/p4-inventory-smarty-'.uniqid();mkdir($dir);$smarty->setCompileDir($dir);
        try {
            $smarty->assign('coresync_inventory_origin','https://core.example');
            $row=$this->row('offer:1',$path);$smarty->assign('coresync_variant_inventory_groups',VariantInventory::displayGroups([$row]));
            $template=dirname(__DIR__,4).'/Okay/Modules/Format/CoreSync/Backend/design/html/variant_inventory.tpl';
            $html=$smarty->fetch($template);self::assertStringContainsString('href="https://core.example'.htmlspecialchars($path,ENT_QUOTES,'UTF-8').'"',$html);
            $row['core_path']=null;$smarty->assign('coresync_variant_inventory_groups',VariantInventory::displayGroups([$row]));$html=$smarty->fetch($template);self::assertStringNotContainsString('<a ',$html);self::assertStringContainsString('Supplier',$html);
        } finally {foreach(glob($dir.'/*')as$f)unlink($f);rmdir($dir);}
    }
    public function testV5ValidationPreservesRawPayloadAndHashDespiteBadLink(): void
    {
        $fixture=json_decode(file_get_contents(getenv('SATELLITE_I18N_CONTRACT')),true);
        $row=$fixture['product_row'];$row['data']['documents']=[];$row['data']['feature_values']=[];
        $row['data']['variants'][0]['inventory']=['action'=>'replace','rows'=>[$this->row('offer:bad','/unknown')]];
        $row['hash']=FilterSeoRowValidator::canonicalHash($row['data']);
        $validated=(new ProductV5Validator())->validate($row,$fixture['product_content_languages'],array_column($fixture['satellite_languages'],'id','href_lang'),[],json_encode($row));
        self::assertSame($row,$validated,'Sanitizing a link must not change the signed/hash-checked source data');
    }

    public function testDuplicateIdentityAndMalformedStockRemainFatal(): void
    {
        $row=$this->row('offer:1','/bad');
        try {
            VariantInventory::replacement(['action'=>'replace','rows'=>[$row,$row]]);
            self::fail('Duplicate identity must remain fatal');
        } catch (ManifestException $e) {
            self::assertSame('Duplicate variant inventory row identity',$e->getMessage());
        }
        $row['quantity']=-1;
        $this->expectException(ManifestException::class);
        VariantInventory::replacement(['action'=>'replace','rows'=>[$row]]);
    }

    /** @dataProvider badLinkCounts */
    public function testFullSnapshotWithBadLinkAppliesOtherProductsAndReportsIssue(int $badCount): void
    {
        $fixture=json_decode(file_get_contents(getenv('SATELLITE_I18N_CONTRACT')),true);
        $languages=$this->createMock(Languages::class);
        $languages->method('getAllLanguages')->willReturn(array_map(static function($lang){return(object)$lang;},$fixture['satellite_languages']));
        $languages->method('getLangId')->willReturn(91);
        $env=$this->buildEnv(['UAH'=>7],$languages);
        $stored=[];$writes=0;
        $db=$this->createMock(Database::class);
        $db->method('query')->willReturnCallback(static function($q)use(&$stored,&$writes){
            $binds=$q->getBindValues();
            if(strpos($q->getStatement(),'INSERT INTO')===0){$stored[$binds['variant_id']]=json_decode($binds['payload'],true);$writes++;}
            return true;
        });
        $db->method('results')->willReturnCallback(static function()use(&$stored){$rows=[];foreach($stored as$id=>$payload)$rows[]=(object)['variant_id'=>$id,'payload'=>json_encode($payload)];return $rows;});
        $queries=$this->createMock(QueryFactory::class);$queries->method('newSqlQuery')->willReturnCallback(static function(){return new SqlQuery();});
        $store=new VariantInventoryStore($db,$queries);
        $settings=$this->createMock(Settings::class);
        $settings->method('get')->willReturnCallback(static function($key){
            if($key===VariantInventoryStore::READY)return true;
            if($key==='coresync_settings')return ['currency_map'=>['UAH'=>7],'lang_id'=>1,'source_instance'=>'i18n-fixture'];
            return ['product_routes_template__default'=>'products','category_routes_template__default'=>'catalog'][$key]??null;
        });
        foreach(['variantInventoryStore'=>$store,'settings'=>$settings]as$name=>$value){$property=new \ReflectionProperty($env->applier,$name);$property->setAccessible(true);$property->setValue($env->applier,$value);}
        $row=$fixture['product_row'];$row['data']['documents']=[];$row['data']['feature_values']=[];
        $badRows=[];for($i=0;$i<$badCount;$i++)$badRows[]=$this->row('offer:bad'.sprintf('%02d',$i),'/matching?match_id=1&supplier_offer_id=2&import_profile_id=3&unknown=1');
        $row['data']['variants'][0]['inventory']=['action'=>'replace','rows'=>$badRows];
        $second=$row;$second['external_id']='999';$second['data']['slug']='second-product';$second['data']['variants'][0]['external_id']='998';$second['data']['variants'][0]['sku']='SECOND';$second['data']['source_identity']['id']='999';$second['data']['variants'][0]['source_identity']['id']='998';
        $path='/matching?match_id=1&supplier_offer_id=2&import_profile_id=3&return_product_id=4&return_variant_id=5';
        $second['data']['variants'][0]['inventory']['rows']=[$this->row('offer:good',$path)];
        $package=$this->nativeFull([],[$row,$second]);
        try {
            [$status,$stats]=$this->runNativeFull($env->applier,$package);
            self::assertSame('applied',$status);self::assertSame(0,$stats->errors);self::assertCount(2,$env->prod->rows);
            $report=$stats->toArray()['variant_inventory_issues']??[];
            self::assertSame($badCount,$report['count']??null);self::assertCount(min(20,$badCount),$report['samples']);self::assertSame('offer:bad00',$report['samples'][0]['row_key']??null);
            self::assertSame($row['data']['variants'][0]['external_id'],$report['samples'][0]['variant_external_id']??null);
            $inventory=array_values($stored);self::assertCount(2,$inventory);self::assertNull($inventory[0][0]['core_path']);self::assertSame(7,$inventory[0][0]['quantity']);self::assertSame($path,$inventory[1][0]['core_path']);
            $before=$stored;[$repeatStatus,$repeatStats]=$this->runNativeFull($env->applier,$package);
            self::assertSame('applied',$repeatStatus);self::assertSame(0,$repeatStats->errors);self::assertSame($before,$stored);self::assertSame(2,$writes,'Replay writes no inventory');
            self::assertSame($badCount,$repeatStats->toArray()['variant_inventory_issues']['count']??null,'Replay still reports the source issue');
            $package[0]['sync_mode']='price_stock';[$priceStatus,$priceStats]=$this->runNativeFull($env->applier,$package);
            self::assertSame('applied',$priceStatus);self::assertSame(0,$priceStats->errors);self::assertSame($badCount,$priceStats->toArray()['variant_inventory_issues']['count']??null);self::assertSame($before,$stored);self::assertSame(2,$writes);
        } finally {$this->removeNativePackage($package);}
    }

    public function badLinkCounts(): array {return [[1],[25]];}

    public function testLegacyReportHasNoLinkIssueBlock(): void
    {
        self::assertArrayNotHasKey('variant_inventory_issues',(new ApplyStats())->toArray());
    }

    private function row(string $key,$path):array
    {
        return ['key'=>$key,'source'=>'Supplier','warehouse'=>null,'quantity'=>7,'observed_at'=>null,'core_path'=>$path];
    }
}
