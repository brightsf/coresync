<?php

namespace Tests\Modules\Format\CoreSync;

use Okay\Core\Languages;
use Okay\Core\Settings;
use Okay\Modules\Format\CoreSync\Core\Contract;
use Okay\Modules\Format\CoreSync\Core\Describer;
use Okay\Modules\Format\CoreSync\Core\Exceptions\CoreSyncException;
use Okay\Modules\Format\CoreSync\Core\Exceptions\ManifestException;
use Okay\Modules\Format\CoreSync\Core\ManifestValidator;
use Okay\Modules\Format\CoreSync\Core\ProductContentLanguageCatalog;
use Okay\Modules\Format\CoreSync\Core\ProductV5Validator;
use Okay\Modules\Format\CoreSync\Core\VariantOldPrice;
use PHPUnit\Framework\TestCase;

/**
 * variant_old_price 1.0.0 на границе (golden b2bCRM e29144ad, fixtures/golden-variant-old-price):
 * заявление способности, допуск ключа манифеста, поле old_price строки варианта V5.
 *
 * KILL-ПРОБА (в): пропустить сравнение валюты old_price с price в VariantOldPrice::resolve ->
 * красный testCurrencyMismatchIsRowError.
 */
class VariantOldPriceContractTest extends TestCase
{
    // ---------------------------------------------------------------- describe

    public function testDescribeDeclaresExactlyVersionOneZeroZero(): void
    {
        $capabilities = $this->describe()['capabilities'];

        $this->assertSame(['version' => '1.0.0'], $capabilities['variant_old_price']);
        $this->assertSame('variant_old_price', Contract::VARIANT_OLD_PRICE_CAPABILITY);
        $this->assertSame('1.0.0', Contract::VARIANT_OLD_PRICE_VERSION);
    }

    // ---------------------------------------------------------------- манифест

    public function testGoldenManifestsValidate(): void
    {
        foreach (['full', 'price_stock'] as $mode) {
            $manifest = $this->goldenManifest($mode);
            $this->assertSame($manifest, $this->validator()->validate($manifest));
            $this->assertTrue(Contract::variantOldPriceDeclared($manifest));
        }
    }

    /**
     * Находка по golden e29144ad: price_stock/manifest.json несёт absent_policy "hold", которого нет
     * в enum схемы V5 ни у модуля, ни у ядра (docs/contracts/satellite/v5, ChannelSatellite::ABSENT_POLICIES
     * = out_of_stock|hide; "hold" только у V6). Модуль остаётся fail-closed и такой манифест отвергает;
     * ключ variant_old_price к этому отказу отношения не имеет.
     */
    public function testGoldenPriceStockAbsentPolicyHoldIsNotV5(): void
    {
        $manifest = json_decode((string) file_get_contents(
            __DIR__ . '/fixtures/golden-variant-old-price/price_stock/manifest.json'
        ), true);
        $this->assertSame('hold', $manifest['absent_policy']);
        $this->assertManifestRejected($manifest, 'mode/policy');
    }

    public function testManifestWithoutKeyValidatesAsBefore(): void
    {
        $manifest = $this->goldenManifest('full');
        unset($manifest['variant_old_price']);

        $this->assertSame($manifest, $this->validator()->validate($manifest));
        $this->assertFalse(Contract::variantOldPriceDeclared($manifest));
    }

    public function testKeyValueIsExactlyVersionOneZeroZero(): void
    {
        foreach ([['version' => '1.0.1'], ['version' => '1.0.0', 'extra' => true], [], ['version' => 1]] as $value) {
            foreach (['full', 'price_stock'] as $mode) {
                $manifest = $this->goldenManifest($mode);
                $manifest['variant_old_price'] = $value;
                $this->assertManifestRejected($manifest, 'variant_old_price');
                $this->assertFalse(Contract::variantOldPriceDeclared($manifest));
            }
        }
        $this->expectException(ManifestException::class);
        $this->validator()->parse('{"variant_old_price": "1.0.0"}');
    }

    public function testKeyOnlyInV5(): void
    {
        foreach (['1.0.0', '2.0.0', '3.0.0', '4.0.0'] as $version) {
            $manifest = $this->goldenManifest('full');
            $manifest['schema_version'] = $version;
            $this->assertManifestRejected($manifest, 'variant_old_price');
        }
    }

    public function testV6IsNotAcceptedAtAll(): void
    {
        $manifest = $this->goldenManifest('price_stock');
        $manifest['schema_version'] = '6.0.0';

        $this->expectException(CoreSyncException::class);
        $this->validator()->validate($manifest);
    }

    // ---------------------------------------------------------------- строка V5

    public function testGoldenRowsPassV5ValidatorAndKeepOldPrice(): void
    {
        foreach (['full', 'price_stock'] as $mode) {
            [$line, $raw] = $this->goldenRow($mode);
            $validated = $this->v5()->validate($line, ['ru'], ['ru' => 1], [], $raw, true, null, true);
            $this->assertSame(['amount' => '1150.00', 'currency' => 'UAH'], $validated['data']['variants'][0]['old_price']);
            $this->assertNull($validated['data']['variants'][1]['old_price']);
            $this->assertArrayNotHasKey('old_price', $validated['data']['variants'][2]);
        }
    }

    public function testOldPriceWithoutManifestKeyIsFileError(): void
    {
        [$line, $raw] = $this->goldenRow('full');

        $this->expectException(ManifestException::class);
        $this->expectExceptionMessage('variant_old_price');
        $this->v5()->validate($line, ['ru'], ['ru' => 1], [], $raw, true, null, false);
    }

    public function testRowWithoutOldPriceValidatesWithoutManifestKey(): void
    {
        [$line] = $this->goldenRow('full');
        foreach ($line['data']['variants'] as $i => $variant) {
            unset($line['data']['variants'][$i]['old_price']);
        }
        $raw = (string) json_encode($line, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $validated = $this->v5()->validate($line, ['ru'], ['ru' => 1], [], $raw, true, null, false);
        $this->assertSame($line, $validated);
    }

    /** Неверная форма не роняет файл на V5-границе: это ошибка строки при применении. */
    public function testMalformedOldPriceDoesNotFailTheFile(): void
    {
        [$line] = $this->goldenRow('full');
        $line['data']['variants'][0]['old_price'] = ['amount' => 1150, 'currency' => 'UAH', 'x' => 1];
        $raw = (string) json_encode($line, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $validated = $this->v5()->validate($line, ['ru'], ['ru' => 1], [], $raw, true, null, true);
        $this->assertSame($line['data']['variants'][0]['old_price'], $validated['data']['variants'][0]['old_price']);
    }

    public function testResolveActions(): void
    {
        $price = ['amount' => '1000.00', 'currency' => 'UAH'];
        $this->assertSame(
            ['action' => VariantOldPrice::ACTION_SET, 'amount' => '1150.00'],
            VariantOldPrice::resolve(['price' => $price, 'old_price' => ['amount' => '1150.00', 'currency' => 'UAH']])
        );
        $this->assertSame(
            ['action' => VariantOldPrice::ACTION_CLEAR],
            VariantOldPrice::resolve(['price' => $price, 'old_price' => null])
        );
        $this->assertSame(['action' => VariantOldPrice::ACTION_ABSENT], VariantOldPrice::resolve(['price' => $price]));
        // Удержание цены: старая цена не пишется, даже если ключ всё же пришёл.
        $this->assertSame(['action' => VariantOldPrice::ACTION_ABSENT], VariantOldPrice::resolve([
            'price' => null,
            'price_action' => Contract::FULL_VARIANT_PRICE_HOLD,
            'old_price' => ['amount' => '1150.00', 'currency' => 'UAH'],
        ]));
    }

    /** @return array<string, array{0: mixed}> */
    public function malformedOldPrices(): array
    {
        return [
            'ноль' => [['amount' => '0', 'currency' => 'UAH']],
            'ноль с копейками' => [['amount' => '0.00', 'currency' => 'UAH']],
            'число вместо строки' => [['amount' => 1150, 'currency' => 'UAH']],
            'отрицательная' => [['amount' => '-1.00', 'currency' => 'UAH']],
            'запятая' => [['amount' => '1150,00', 'currency' => 'UAH']],
            'пробел в конце' => [['amount' => "1150.00\n", 'currency' => 'UAH']],
            'нет валюты' => [['amount' => '1150.00']],
            'валюта строчными' => [['amount' => '1150.00', 'currency' => 'uah']],
            'лишнее поле' => [['amount' => '1150.00', 'currency' => 'UAH', 'source' => 'x']],
            'строка' => ['1150.00'],
            'список' => [['1150.00', 'UAH']],
            'пустой объект' => [[]],
            'ложь' => [false],
        ];
    }

    /**
     * @dataProvider malformedOldPrices
     * @param mixed $oldPrice
     */
    public function testMalformedOldPriceIsRowError($oldPrice): void
    {
        $this->assertSame(
            ['action' => VariantOldPrice::ACTION_INVALID, 'code' => VariantOldPrice::ISSUE_INVALID],
            VariantOldPrice::resolve(['price' => ['amount' => '1000.00', 'currency' => 'UAH'], 'old_price' => $oldPrice])
        );
    }

    public function testCurrencyMismatchIsRowError(): void
    {
        $this->assertSame(
            ['action' => VariantOldPrice::ACTION_INVALID, 'code' => VariantOldPrice::ISSUE_CURRENCY],
            VariantOldPrice::resolve([
                'price' => ['amount' => '1000.00', 'currency' => 'UAH'],
                'old_price' => ['amount' => '1150.00', 'currency' => 'USD'],
            ])
        );
    }

    // ---------------------------------------------------------------- помощники

    /** @return array<string, mixed> */
    private function describe(): array
    {
        $settings = $this->createMock(Settings::class);
        $settings->method('get')->willReturnCallback(static function (string $key) {
            return $key === Contract::SETTINGS_KEY ? ['storefront_base_url' => 'https://shop.example'] : null;
        });
        $languages = $this->createMock(Languages::class);
        $languages->method('getAllLanguages')->willReturn([(object) ['href_lang' => 'ru', 'id' => 1]]);
        $describer = new class($settings, new ManifestValidator(), new ProductContentLanguageCatalog($languages)) extends Describer {
            protected function routePath(string $routeName, string $slugToken): string
            {
                return '/' . $routeName . '/' . $slugToken;
            }
        };

        return $describer->describe();
    }

    private function validator(): ManifestValidator
    {
        return new ManifestValidator();
    }

    private function v5(): ProductV5Validator
    {
        return new ProductV5Validator();
    }

    /** @param array<string, mixed> $manifest */
    private function assertManifestRejected(array $manifest, string $needle): void
    {
        try {
            $this->validator()->validate($manifest);
            $this->fail('манифест должен быть отвергнут: ' . $needle);
        } catch (ManifestException $e) {
            $this->assertStringContainsString($needle, $e->getMessage());
        }
    }

    /**
     * Golden-манифест; у price_stock absent_policy "hold" заменён на допустимый в V5 "out_of_stock"
     * (см. testGoldenPriceStockAbsentPolicyHoldIsNotV5).
     *
     * @return array<string, mixed>
     */
    private function goldenManifest(string $mode): array
    {
        $manifest = json_decode((string) file_get_contents(__DIR__ . '/fixtures/golden-variant-old-price/' . $mode . '/manifest.json'), true);
        if ($manifest['absent_policy'] === 'hold') {
            $manifest['absent_policy'] = 'out_of_stock';
        }

        return $manifest;
    }

    /** @return array{0: array<string, mixed>, 1: string} */
    private function goldenRow(string $mode): array
    {
        $raw = trim((string) gzdecode((string) file_get_contents(
            __DIR__ . '/fixtures/golden-variant-old-price/' . $mode . '/products-0001.ndjson.gz'
        )));

        return [json_decode($raw, true), $raw];
    }
}
