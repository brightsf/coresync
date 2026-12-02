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
}
