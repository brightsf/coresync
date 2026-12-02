<?php

namespace Tests\Modules\Format\CoreSync;

use Okay\Modules\Format\CoreSync\Core\Apply\FeatureOptionAliases;
use PHPUnit\Framework\TestCase;

final class FeatureOptionAliasesTest extends TestCase
{
    public function testSameTokenChoosesLowestNumericIdRegardlessOfOrder(): void
    {
        self::assertTrue(class_exists(FeatureOptionAliases::class), 'Same-token options need a deterministic representative');
        $older = ['external_id' => '2', 'value' => 'Так', 'translations' => [['language' => 'uk', 'value' => 'Так']]];
        $newer = ['external_id' => '10', 'value' => 'так', 'translations' => [['language' => 'uk', 'value' => 'так']]];
        $expected = ['2' => $older, '10' => $older];
        self::assertSame($expected, FeatureOptionAliases::canonicalRecords([$newer, $older]));
        self::assertSame($expected, FeatureOptionAliases::canonicalRecords([$older, $newer]));
        self::assertSame([], FeatureOptionAliases::canonicalRecords([$newer, $older], ['2']));
        self::assertSame([], FeatureOptionAliases::canonicalRecords([$older]));
    }
    /** @dataProvider differentTexts */
    public function testDifferentTextsWithOneTranslitAreNotAliases(string $first, string $second): void
    {
        $options = [
            ['external_id'=>'2','value'=>$first,'translations'=>[]],
            ['external_id'=>'10','value'=>$second,'translations'=>[]],
        ];
        self::assertSame([], FeatureOptionAliases::canonicalRecords($options));
    }

    public function differentTexts(): array { return [['PRB-1','PRBM1'],['SR3','СР3'],['Стандарт','Standart'],['Марио','MARIO'],['Преміум','Premium']]; }

    public function testNormalizedWhitespaceAliasesChooseOlderSource(): void
    {
        $older=['external_id'=>'2','value'=>' A  B ','translations'=>[]];
        $newer=['external_id'=>'10','value'=>'a b','translations'=>[]];
        self::assertSame(['2'=>$older,'10'=>$older],FeatureOptionAliases::canonicalRecords([$newer,$older]));
    }

    public function testDistinctCollisionTokensAreStableAcrossSourceOrder(): void
    {
        $a=['external_id'=>'2','value'=>'PRB-1','translations'=>[]];
        $b=['external_id'=>'10','value'=>'PRBM1','translations'=>[]];
        $tokens=FeatureOptionAliases::tokens([$b,$a]);
        self::assertSame($tokens,FeatureOptionAliases::tokens([$a,$b]));
        self::assertSame('prbm1',$tokens['2']);
        self::assertSame('prbm1h'.substr(hash('sha256','prbm1'),0,32),$tokens['10']);
    }

}
