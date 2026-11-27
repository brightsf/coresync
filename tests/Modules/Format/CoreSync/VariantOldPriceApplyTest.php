<?php

namespace Tests\Modules\Format\CoreSync;

use Okay\Core\Languages;
use Okay\Core\Settings;
use Okay\Modules\Format\CoreSync\Core\Contract;
use Okay\Modules\Format\CoreSync\Core\Exceptions\ManifestException;
use PHPUnit\Framework\TestCase;
use Tests\Modules\Format\CoreSync\Support\BuildsApplierEnv;

require_once __DIR__ . '/Support/BuildsApplierEnv.php';

/**
 * variant_old_price 1.0.0 через настоящий Applier на golden контракта (b2bCRM 3269006d,
 * fixtures/golden-variant-old-price). Товар '1' (сайт 510) и варианты '1'..'4' (сайт 511..514) уже
 * связаны, у всех вариантов заранее заведена старая цена 999.00.
 *
 * KILL-ПРОБЫ: (а) писать compare_price при отсутствии ключа -> красные testHoldAndAbsentKeyKeepOldPrice*,
 * testPackageWithoutKeyKeepsOldPrice; (б) отпечаток включает старую цену всегда -> красный
 * testHashWithoutKeyEqualsMainFormula; (в) без проверки валюты -> красный
 * testCurrencyMismatchIsRowErrorNeighboursApplied; (г) не отмечать отвергнутый вариант в
 * $selectedLocalVariantIds reconcileVariants -> красный testRejectedVariantWithForeignSiteExternalIdIsNotZeroedInFull.
 */
class VariantOldPriceApplyTest extends TestCase
{
    use BuildsApplierEnv;

    private const INSTANCE = 'pilot';
    private const SEEDED_OLD = '999.00';

    protected function setUp(): void
    {
        parent::setUp();
        $this->initStaging();
    }

    protected function tearDown(): void
    {
        $this->cleanupStaging();
        parent::tearDown();
    }

    /** @return array<string, array{0: string}> */
    public function modes(): array
    {
        return ['full' => ['full'], 'price_stock' => ['price_stock']];
    }

    /** @dataProvider modes */
    public function testGoldenWritesClearsAndKeepsOldPrice(string $mode): void
    {
        $env = $this->linkedEnv();
        $this->stageGolden($mode);

        [$status, $stats] = $this->runApply($env, $this->goldenManifest($mode));

        $this->assertSame(Contract::STATUS_APPLIED, $status);
        $this->assertSame(0, $stats->errors);
        $this->assertSame('1150.00', $env->var->rows[511]['compare_price'], 'объект: записана старая цена');
        $this->assertSame('1000.00', $env->var->rows[511]['price']);
        $this->assertSame(7, $env->var->rows[511]['currency_id'], 'валюта старой цены = валюта цены');
        $this->assertNull($env->var->rows[512]['compare_price'], 'null: старая цена стёрта');
        $this->assertSame(self::SEEDED_OLD, $env->var->rows[513]['compare_price'], 'удержание: не тронута');
        $this->assertSame('513.00', $env->var->rows[513]['price'], 'удержание: цена не тронута');
        $this->assertNull($env->var->rows[514]['compare_price'], 'ручная цена: стёрта');
        foreach ($this->updatesFor($env, 513) as $call) {
            $this->assertArrayNotHasKey('compare_price', $call[1]);
        }
        $report = $stats->toArray();
        $this->assertSame(1, $report['old_price_written']);
        $this->assertSame(2, $report['old_price_cleared']);
        $this->assertSame([], $env->var->addCalls);
    }

    /** @dataProvider modes */
    public function testHoldAndAbsentKeyKeepOldPrice(string $mode): void
    {
        $env = $this->linkedEnv();
        $this->stageGolden($mode, static function (array &$row): void {
            unset($row['data']['variants'][1]['old_price']); // ключа нет при ключе манифеста
        });

        [$status, $stats] = $this->runApply($env, $this->goldenManifest($mode));

        $this->assertSame(Contract::STATUS_APPLIED, $status);
        $this->assertSame(self::SEEDED_OLD, $env->var->rows[512]['compare_price']);
        $this->assertSame('2000.00', $env->var->rows[512]['price'], 'цена при этом пишется');
        foreach ($this->updatesFor($env, 512) as $call) {
            $this->assertArrayNotHasKey('compare_price', $call[1]);
        }
        $this->assertSame(self::SEEDED_OLD, $env->var->rows[513]['compare_price']);
        $this->assertSame(1, $stats->toArray()['old_price_cleared']);
    }

    /** Пакет без ключа манифеста и без поля: старая цена не трогается, отчёт без новых счётчиков. */
    public function testPackageWithoutKeyKeepsOldPrice(): void
    {
        foreach (['full', 'price_stock'] as $mode) {
            $env = $this->linkedEnv();
            $this->stageGolden($mode, static function (array &$row): void {
                foreach ($row['data']['variants'] as $i => $variant) {
                    unset($row['data']['variants'][$i]['old_price']);
                }
            });
            $manifest = $this->goldenManifest($mode);
            unset($manifest['variant_old_price']);

            [$status, $stats] = $this->runApply($env, $manifest);

            $this->assertSame(Contract::STATUS_APPLIED, $status, $mode);
            foreach ([511, 512, 513, 514] as $id) {
                $this->assertSame(self::SEEDED_OLD, $env->var->rows[$id]['compare_price'], $mode . ' ' . $id);
            }
            $this->assertSame('1000.00', $env->var->rows[511]['price']);
            $this->assertArrayNotHasKey('old_price_written', $stats->toArray());
        }
    }

    /** @dataProvider modes */
    public function testOldPriceWithoutManifestKeyFailsFileBeforeAnyWrite(string $mode): void
    {
        $env = $this->linkedEnv();
        $this->stageGolden($mode);
        $manifest = $this->goldenManifest($mode);
        unset($manifest['variant_old_price']);
        $before = $env->var->rows;

        try {
            $this->runApply($env, $manifest);
            $this->fail('old_price без ключа манифеста должен отвергать файл');
        } catch (ManifestException $e) {
            $this->assertStringContainsString('variant_old_price', $e->getMessage());
        }
        $this->assertSame($before, $env->var->rows);
        $this->assertSame([], $env->var->updateCalls);
    }

    /** Ключ манифеста не той версии: Applier не считает способность объявленной, поле = ошибка файла. */
    public function testWrongManifestVersionFailsFile(): void
    {
        $env = $this->linkedEnv();
        $this->stageGolden('price_stock');
        $manifest = $this->goldenManifest('price_stock');
        $manifest['variant_old_price'] = ['version' => '1.1.0'];

        $this->expectException(ManifestException::class);
        $this->runApply($env, $manifest);
    }

    /** @dataProvider modes */
    public function testCurrencyMismatchIsRowErrorNeighboursApplied(string $mode): void
    {
        $env = $this->linkedEnv();
        $this->stageGolden($mode, static function (array &$row): void {
            $row['data']['variants'][0]['old_price']['currency'] = 'USD';
        });

        [$status, $stats] = $this->runApply($env, $this->goldenManifest($mode));

        $this->assertSame(1, $stats->errors);
        // Strict V5 full не ставит контрольную точку частично отвергнутому файлу (прежнее правило).
        $this->assertSame($mode === 'full' ? Contract::STATUS_FAILED : Contract::STATUS_APPLIED, $status);
        $this->assertSame([], $this->updatesFor($env, 511), 'вариант с ошибкой не применяется');
        $this->assertSame(self::SEEDED_OLD, $env->var->rows[511]['compare_price']);
        $this->assertSame('511.00', $env->var->rows[511]['price']);
        $this->assertSame(9, $env->var->rows[511]['stock'], 'не применён и не обнулён как пропавший');
        $this->assertNull($env->var->rows[512]['compare_price'], 'соседний вариант применён');
        $this->assertSame('2000.00', $env->var->rows[512]['price']);
        $this->assertNull($env->var->rows[514]['compare_price']);
    }

    /**
     * V5 full: вариант, отвергнутый по old_price, не обнуляется как пропавший и тогда, когда у варианта
     * на сайте другой external_id (связь только через карту, сверка пропавших идёт по external_id витрины).
     */
    public function testRejectedVariantWithForeignSiteExternalIdIsNotZeroedInFull(): void
    {
        $env = $this->linkedEnv();
        $env->var->rows[511]['external_id'] = 'legacy-511';
        $this->stageGolden('full', static function (array &$row): void {
            $row['data']['variants'][0]['old_price']['currency'] = 'USD';
        });

        [$status, $stats] = $this->runApply($env, $this->goldenManifest('full'));

        $this->assertSame(Contract::STATUS_FAILED, $status);
        $this->assertSame(1, $stats->errors);
        $this->assertSame(0, $stats->deactivated, 'отвергнутый вариант не считается пропавшим');
        $this->assertSame([], $this->updatesFor($env, 511), 'ни записи, ни обнуления');
        $this->assertSame(9, $env->var->rows[511]['stock']);
        $this->assertSame(self::SEEDED_OLD, $env->var->rows[511]['compare_price']);
        $this->assertNull($env->var->rows[512]['compare_price'], 'соседний вариант применён');
    }

    /** @dataProvider modes */
    public function testMalformedOldPriceIsRowError(string $mode): void
    {
        $env = $this->linkedEnv();
        $this->stageGolden($mode, static function (array &$row): void {
            $row['data']['variants'][0]['old_price'] = ['amount' => '0.00', 'currency' => 'UAH'];
        });

        [, $stats] = $this->runApply($env, $this->goldenManifest($mode));

        $this->assertSame(1, $stats->errors);
        $this->assertSame([], $this->updatesFor($env, 511));
        $this->assertSame(self::SEEDED_OLD, $env->var->rows[511]['compare_price']);
        $this->assertNull($env->var->rows[512]['compare_price']);
    }

    /** @dataProvider modes */
    public function testSyncPricesOffKeepsOldPrice(string $mode): void
    {
        $env = $this->linkedEnv(false);
        $this->stageGolden($mode);

        [$status] = $this->runApply($env, $this->goldenManifest($mode));

        $this->assertSame(Contract::STATUS_APPLIED, $status);
        foreach ([511, 512, 513, 514] as $id) {
            $this->assertSame(self::SEEDED_OLD, $env->var->rows[$id]['compare_price'], (string) $id);
            foreach ($this->updatesFor($env, $id) as $call) {
                $this->assertArrayNotHasKey('compare_price', $call[1]);
                $this->assertArrayNotHasKey('price', $call[1]);
            }
        }
        $this->assertSame('511.00', $env->var->rows[511]['price']);
    }

    /**
     * Отпечаток варианта без поля old_price равен формуле main 1263797 (sku, amount, currency, stock
     * [, price_action]); с полем отличается, повтор того же снимка с полем = skipped.
     */
    public function testHashWithoutKeyEqualsMainFormula(): void
    {
        $env = $this->linkedEnv();
        $this->stageGolden('price_stock', static function (array &$row): void {
            foreach ($row['data']['variants'] as $i => $variant) {
                unset($row['data']['variants'][$i]['old_price']);
            }
        });
        $manifest = $this->goldenManifest('price_stock');
        unset($manifest['variant_old_price']);

        $this->runApply($env, $manifest);

        $mainFormula = static function (string $sku, string $amount, string $currency, int $stock, bool $hold = false): string {
            $canonical = ['sku' => $sku, 'amount' => $amount, 'currency' => $currency, 'stock' => $stock];
            if ($hold) {
                $canonical['price_action'] = 'hold';
            }

            return hash('sha256', (string) json_encode($canonical));
        };
        $this->assertSame($mainFormula('OLD', '1000.00', 'UAH', 4), $this->mapHash($env, '1'));
        $this->assertSame($mainFormula('NOOLD', '2000.00', 'UAH', 2), $this->mapHash($env, '2'));
        $this->assertSame($mainFormula('HOLD', '0', '', 3, true), $this->mapHash($env, '3'));
        $this->assertSame(
            hash('sha256', '{"sku":"OLD","amount":"1000.00","currency":"UAH","stock":4}'),
            $this->mapHash($env, '1'),
            'зафиксированное значение формулы main'
        );
    }

    public function testFirstSnapshotWithFieldRewritesOnceThenSkips(): void
    {
        $env = $this->linkedEnv();
        $this->stageGolden('price_stock', static function (array &$row): void {
            foreach ($row['data']['variants'] as $i => $variant) {
                unset($row['data']['variants'][$i]['old_price']);
            }
        });
        $without = $this->goldenManifest('price_stock');
        unset($without['variant_old_price']);
        $this->runApply($env, $without);
        [, $repeatWithout] = $this->runApply($env, $without);
        $this->assertSame(4, $repeatWithout->skipped, 'снимок без поля: повтор = skipped');

        $this->stageGolden('price_stock');
        [, $first] = $this->runApply($env, $this->goldenManifest('price_stock'));
        $this->assertSame(3, $first->updated, 'первый снимок с полем переписывает варианты с полем');
        $this->assertSame(1, $first->skipped, 'удержание без поля: прежний отпечаток');
        $this->assertSame('1150.00', $env->var->rows[511]['compare_price']);

        $updates = count($env->var->updateCalls);
        [, $repeat] = $this->runApply($env, $this->goldenManifest('price_stock'));
        $this->assertSame(4, $repeat->skipped, 'повтор того же снимка с полем = skipped');
        $this->assertSame(0, $repeat->updated);
        $this->assertSame($updates, count($env->var->updateCalls));
    }

    // ---------------------------------------------------------------- помощники

    private function linkedEnv(bool $syncPrices = true): object
    {
        $current = 1;
        $languages = $this->createMock(Languages::class);
        $languages->method('getAllLanguages')->willReturn([(object) ['id' => 1, 'href_lang' => 'ru']]);
        $languages->method('getLangId')->willReturnCallback(static function () use (&$current): int {
            return $current;
        });
        $languages->method('setLangId')->willReturnCallback(static function ($id) use (&$current): void {
            $current = (int) $id;
        });
        $env = $this->buildEnv(['UAH' => 7], $languages, null, true, null, self::INSTANCE);
        if (!$syncPrices) {
            $settings = $this->createMock(Settings::class);
            $settings->method('get')->willReturnCallback(static function (string $key) {
                if ($key === Contract::SETTINGS_KEY) {
                    return ['currency_map' => ['UAH' => 7], 'lang_id' => 1, 'source_instance' => self::INSTANCE,
                        Contract::SETTINGS_SYNC_PRICES_FIELD => false];
                }
                return $key === 'product_routes_template__default' ? 'products'
                    : ($key === 'category_routes_template__default' ? 'catalog' : null);
            });
            $property = new \ReflectionProperty($env->applier, 'settings');
            $property->setAccessible(true);
            $property->setValue($env->applier, $settings);
        }

        $env->map->add(['entity_type' => 'category', 'external_id' => '1', 'local_id' => 11, 'applied_hash' => 'seeded', 'image_state' => null]);
        $env->map->add(['entity_type' => 'brand', 'external_id' => '1', 'local_id' => 21, 'applied_hash' => 'seeded', 'image_state' => null]);
        $env->cat->rows[11] = ['id' => 11, 'external_id' => '1', 'url' => 'cat-1', 'visible' => 1];
        $env->brand->rows[21] = ['id' => 21, 'external_id' => '1', 'url' => 'petropump', 'name' => 'Petropump'];
        $env->prod->rows[510] = ['id' => 510, 'external_id' => '1', 'url' => 'nasos', 'visible' => 1,
            'brand_id' => 21, 'main_category_id' => 11];
        $env->map->add(['entity_type' => 'product', 'external_id' => '1', 'local_id' => 510, 'applied_hash' => str_repeat('a', 64), 'image_state' => null]);
        foreach (['1' => 511, '2' => 512, '3' => 513, '4' => 514] as $external => $local) {
            $env->var->rows[$local] = [
                'id' => $local, 'product_id' => 510, 'sku' => 'S' . $local, 'external_id' => $external,
                'price' => $local . '.00', 'compare_price' => self::SEEDED_OLD, 'currency_id' => 3, 'stock' => 9,
            ];
            $env->map->add(['entity_type' => 'variant', 'external_id' => $external, 'local_id' => $local, 'applied_hash' => 'old' . $external, 'image_state' => null]);
        }

        return $env;
    }

    /** Только файл товаров: словари golden уже "применены" засевом карты. */
    private function stageGolden(string $mode, ?callable $mutate = null): void
    {
        $source = __DIR__ . '/fixtures/golden-variant-old-price/' . $mode . '/products-0001.ndjson.gz';
        if ($mutate === null) {
            copy($source, $this->stagingDir . '/products-0001.ndjson.gz');

            return;
        }
        $row = json_decode(trim((string) gzdecode((string) file_get_contents($source))), true);
        $mutate($row);
        $this->gz('products-0001.ndjson.gz', [(string) json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
    }

    /** @return array<string, mixed> */
    private function goldenManifest(string $mode): array
    {
        $manifest = json_decode((string) file_get_contents(__DIR__ . '/fixtures/golden-variant-old-price/' . $mode . '/manifest.json'), true);
        $manifest['files'] = array_values(array_filter($manifest['files'], static function (array $file): bool {
            return $file['name'] === 'products-0001.ndjson.gz';
        }));

        return $manifest;
    }

    private function mapHash(object $env, string $variantExternal): string
    {
        return (string) $env->map->findOne(['entity_type' => 'variant', 'external_id' => $variantExternal])->applied_hash;
    }

    /** @return list<array{0:int,1:array<string,mixed>}> */
    private function updatesFor(object $env, int $id): array
    {
        $calls = [];
        foreach ($env->var->updateCalls as $call) {
            if ((int) $call[0] === $id) {
                $calls[] = [(int) $call[0], $call[1]];
            }
        }

        return $calls;
    }
}
