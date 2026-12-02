<?php

namespace Tests\Modules\Format\CoreSync;

use Okay\Core\Translit;
use Okay\Modules\Format\CoreSync\Core\Apply\FeatureValueTranslit;
use PHPUnit\Framework\TestCase;

final class FeatureValueTranslitTest extends TestCase
{
    public function testLongValueIsBoundedStableAndUsesTheFullSourceHash(): void
    {
        self::assertTrue(class_exists(FeatureValueTranslit::class), 'A shared bounded feature-value translit is required');
        $value = str_repeat('Щ', 240) . 'A';
        $expected = substr(Translit::translitAlpha($value), 0, 222) . 'h' . substr(hash('sha256', $value), 0, 32);
        self::assertSame($expected, FeatureValueTranslit::fromValue($value));
        self::assertSame(255, strlen($expected));
        self::assertMatchesRegularExpression('/^[a-z0-9]+$/D', $expected);
        self::assertSame($expected, FeatureValueTranslit::fromValue($value));
        self::assertNotSame($expected, FeatureValueTranslit::fromValue(str_repeat('Щ', 240) . 'B'));
    }

    public function testUnsupportedAlphabetStillProducesANonemptyStableToken(): void
    {
        $value = '😀😀';
        self::assertSame('', Translit::translitAlpha($value));
        self::assertSame('h' . substr(hash('sha256', $value), 0, 32), FeatureValueTranslit::fromValue($value));
    }

    /** @dataProvider shortValues */
    public function testShortResultsRemainByteIdentical(string $value): void
    {
        self::assertTrue(class_exists(FeatureValueTranslit::class));
        self::assertSame(Translit::translitAlpha($value), FeatureValueTranslit::fromValue($value));
    }

    public function shortValues(): array
    {
        return [['Красный'], ['100 мм'], [str_repeat('a', 255)], ['A-B_C'], ['Нержавіюча сталь']];
    }
}
