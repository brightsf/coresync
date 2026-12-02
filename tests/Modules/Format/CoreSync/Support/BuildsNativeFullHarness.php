<?php
namespace Tests\Modules\Format\CoreSync\Support;

use Okay\Core\EntityFactory;
use Okay\Core\Languages;
use Okay\Entities\FeaturesEntity;
use Okay\Entities\FeaturesValuesEntity;
use Okay\Modules\Format\CoreSync\Core\Apply\ApplyStats;
use Okay\Modules\Format\CoreSync\Core\Apply\FilterSeoRowValidator;
use Okay\Modules\Format\CoreSync\Core\Preview\PreviewFileCheckpoints;
use Okay\Modules\Format\CoreSync\Entities\CoreSyncMapEntity;
use Tests\Modules\Format\SeoFilter\Support\OkayDatabase;

require_once __DIR__.'/BuildsApplierEnv.php';

/** Real native values/map/repair with a tiny FULL; unrelated catalog entities are memory fixtures. */
trait BuildsNativeFullHarness
{
    use BuildsApplierEnv;

    private function nativeFullEnv(): object
    {
        $native=OkayDatabase::service(EntityFactory::class);
        $env=$this->buildEnv(['UAH'=>7],OkayDatabase::service(Languages::class));
        $classes=[\Okay\Entities\CategoriesEntity::class=>'cat',\Okay\Entities\BrandsEntity::class=>'brand',\Okay\Entities\ProductsEntity::class=>'prod',\Okay\Entities\VariantsEntity::class=>'var',\Okay\Entities\ImagesEntity::class=>'img',\Okay\Modules\Format\CoreSync\Entities\CoreSyncImagesEntity::class=>'csimg',\Okay\Modules\Format\CoreSync\Entities\CoreSyncCategoryImagesEntity::class=>'cscatimg',\Okay\Modules\Format\CoreSync\Core\Apply\Applier::REDIRECTS_ENTITY_CLASS=>'redir'];
        $factory=$this->createMock(EntityFactory::class);
        $factory->method('get')->willReturnCallback(static function($class)use($native,$env,$classes){
            if(in_array($class,[CoreSyncMapEntity::class,FeaturesEntity::class,FeaturesValuesEntity::class],true))return $native->get($class);
            if(isset($classes[$class]))return $env->{$classes[$class]};
            throw new \RuntimeException('Unexpected FULL entity '.$class);
        });
        $p=new \ReflectionProperty($env->applier,'entityFactory');$p->setAccessible(true);$p->setValue($env->applier,$factory);
        return $env;
    }

    private function nativeFull(array $features,array $products=[],array $categories=[]): array
    {
        $dir=sys_get_temp_dir().'/p4-native-full-'.uniqid();mkdir($dir,0775,true);$files=[];
        foreach(['categories'=>$categories,'brands'=>[],'features'=>$features,'products-0001'=>$products,'redirects'=>[]]as$name=>$rows){
            $lines=[];foreach($rows as$row){if($name==='features'&&!isset($row['data']['options']))$row['data']['options']=array_column($row['data']['option_records'],'value');$row['hash']=FilterSeoRowValidator::canonicalHash($row['data']);$lines[]=json_encode($row,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);}
            $bytes=gzencode(implode("\n",$lines).($lines?"\n":''));$name.='.ndjson.gz';file_put_contents($dir.'/'.$name,$bytes);$files[]=['name'=>$name,'bytes'=>strlen($bytes),'sha256'=>hash('sha256',$bytes),'rows'=>count($rows)];
        }
        $manifest=['schema_version'=>'5.0.0','snapshot_version'=>1,'channel_code'=>'test','language'=>'ru','currency'=>'UAH','sync_mode'=>'full','absent_policy'=>'out_of_stock','product_content_languages'=>['ru','uk'],'counts'=>['categories'=>count($categories),'brands'=>0,'features'=>count($features),'products'=>count($products),'variants'=>count($products),'redirects'=>0],'files'=>$files];
        return [$manifest,$dir];
    }

    private function runNativeFull($applier,array $package): array
    {
        [$manifest,$dir]=$package;$stats=new ApplyStats();
        return [$applier->apply($manifest,$dir,new PreviewFileCheckpoints(),static function(){return false;},$stats),$stats];
    }

    private function removeNativePackage(array $package):void
    {
        foreach(glob($package[1].'/*')as$p)unlink($p);rmdir($package[1]);
    }
}
