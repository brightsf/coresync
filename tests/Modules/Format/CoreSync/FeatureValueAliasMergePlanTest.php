<?php
namespace Tests\Modules\Format\CoreSync;

use Okay\Modules\Format\CoreSync\Core\Apply\FeatureValueAliasMergePlan;
use Okay\Modules\Format\CoreSync\Core\Contract;
use PHPUnit\Framework\TestCase;

final class FeatureValueAliasMergePlanTest extends TestCase
{
    public function testOnlyDistinctManagedValuesArePlannedAndOldestSourceWins(): void
    {
        self::assertTrue(class_exists(FeatureValueAliasMergePlan::class));
        $ids = ['58' => 7, '58:2' => 19, '58:10' => 11];
        $lookup = static function(string $type,string $key) use($ids): ?int { return $ids[$key] ?? null; };
        $aliases = ['58:10' => '58:2', '58:2' => '58:2'];
        self::assertSame([['feature_id'=>7,'keep_id'=>19,'drop_ids'=>[11],'owner_keys'=>['58:2','58:10']]],
            FeatureValueAliasMergePlan::build($aliases,$lookup));
        self::assertSame([],FeatureValueAliasMergePlan::build([], $lookup));
        $ids['58:10'] = 19;
        self::assertSame([],FeatureValueAliasMergePlan::build($aliases, static function(string $type,string $key)use($ids):?int{return $ids[$key]??null;}));
    }
}
