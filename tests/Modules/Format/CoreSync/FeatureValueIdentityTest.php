<?php
namespace Tests\Modules\Format\CoreSync;

use Okay\Entities\FeaturesValuesEntity;
use Okay\Modules\Format\CoreSync\Core\Apply\Applier;
use Okay\Modules\Format\CoreSync\Core\Apply\ApplyStats;
use Okay\Modules\Format\CoreSync\Core\Apply\MapGateway;
use PHPUnit\Framework\TestCase;

final class FeatureValueIdentityTest extends TestCase
{
    public function testFreshImportLoadsEachFeatureDictionaryOnceAndExtendsItsIdentityIndex(): void
    {
        $values=$this->createMock(FeaturesValuesEntity::class);
        $values->expects(self::once())->method('noLimit');
        $values->expects(self::once())->method('find')->with(['feature_id'=>7])->willReturn([]);
        $written=[];
        $values->method('add')->willReturnCallback(static function($row)use(&$written){$written[]=$row;return count($written)+100;});
        $applier=(new \ReflectionClass(Applier::class))->newInstanceWithoutConstructor();
        $property=new \ReflectionProperty(Applier::class,'featuresValuesEntity');$property->setAccessible(true);$property->setValue($applier,$values);
        $map=new \ReflectionProperty(Applier::class,'map');$map->setAccessible(true);$map->setValue($applier,new MapGateway(null));
        $resolve=new \ReflectionMethod(Applier::class,'resolveFeatureValueId');$resolve->setAccessible(true);$stats=new ApplyStats();
        self::assertSame(101,$resolve->invoke($applier,7,'PRB-1',$stats));
        self::assertSame(102,$resolve->invoke($applier,7,'PRBM1',$stats));
        self::assertSame(101,$resolve->invoke($applier,7,'prb-1',$stats));
        self::assertSame(2,count($written));
        self::assertNotSame($written[0]['translit'],$written[1]['translit']);
    }
}
