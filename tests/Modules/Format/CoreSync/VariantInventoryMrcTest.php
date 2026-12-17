<?php

namespace Tests\Modules\Format\CoreSync;

use Okay\Core\Database;
use Okay\Core\Languages;
use Okay\Core\QueryFactory;
use Okay\Core\QueryFactory\SqlQuery;
use Okay\Core\Settings;
use Okay\Modules\Format\CoreSync\Core\Apply\FilterSeoRowValidator;
use Okay\Modules\Format\CoreSync\Core\Contract;
use Okay\Modules\Format\CoreSync\Core\Exceptions\ManifestException;
use Okay\Modules\Format\CoreSync\Core\ProductV5Validator;
use Okay\Modules\Format\CoreSync\Core\VariantInventory;
use Okay\Modules\Format\CoreSync\Core\VariantInventoryStore;
use PHPUnit\Framework\TestCase;
use Tests\Modules\Format\CoreSync\Support\BuildsNativeFullHarness;

require_once __DIR__ . '/Support/BuildsNativeFullHarness.php';

/**
 * 1.12.0: блок остатков несёт третий ключ mrc (capability variant_inventory_mrc 1.0.0). МРЦ хранится
 * рядом со строками и обновляется сама, но никогда не меняет отпечатки и не переписывает цену и остаток.
 */
final class VariantInventoryMrcTest extends TestCase
{
    use BuildsNativeFullHarness;

    private const MRC = ['amount' => '1990.00', 'currency' => 'RUB', 'source' => 'technosouz.ru', 'calculated_at' => '2026-12-16T04:05:06Z'];

    /** @var array<int, string> payload по variant_id */
    private $stored = [];
    /** @var array<int, string> запросы к хранилищу */
    private $queries = [];

    public function testSharedFixtureBlocksAreAcceptedByteExact(): void
    {
        $fixture = $this->contract();
        self::assertSame([VariantInventory::MRC_CAPABILITY => ['version' => VariantInventory::MRC_VERSION]], $fixture['capabilities']);
        foreach ($fixture['blocks'] as $label => $block) {
            $issues = [];
            self::assertSame($block['rows'], VariantInventory::replacement($block, $issues), $label);
            self::assertSame([], $issues, $label);
            self::assertSame($block['mrc'], VariantInventory::mrc($block), $label);
        }
        self::assertSame($fixture['legacy_block']['rows'], VariantInventory::replacement($fixture['legacy_block']));
        self::assertNull(VariantInventory::mrc($fixture['legacy_block']));
        self::assertNull(VariantInventory::replacement($fixture['hold_block']));
        self::assertNull(VariantInventory::mrc($fixture['hold_block']));
    }

    public function testMalformedMrcBecomesNullWithIssueAndKeepsRows(): void
    {
        $fixture = $this->contract();
        $cases = $fixture['invalid_mrc'] + ['impossible_date' => array_replace(self::MRC, ['calculated_at' => '2026-13-40T04:05:06Z'])];
        foreach ($cases as $label => $mrc) {
            $block = $fixture['legacy_block'] + ['mrc' => $mrc];
            $issues = [];
            self::assertSame($fixture['legacy_block']['rows'], VariantInventory::replacement($block, $issues), $label);
            self::assertSame([['code' => 'invalid_mrc']], $issues, $label);
            self::assertNull(VariantInventory::mrc($block), $label);
        }
    }

    public function testForeignBlockKeysRemainFatal(): void
    {
        foreach ($this->contract()['invalid_blocks'] as $label => $block) {
            try {
                VariantInventory::replacement($block);
                self::fail($label . ' must be rejected');
            } catch (ManifestException $e) {
                self::assertSame('Invalid variant inventory action or rows', $e->getMessage(), $label);
            }
        }
    }

    public function testCanonicalHashWithoutMrcMatchesTheCore(): void
    {
        $sample = $this->contract()['row_hash'];
        $data = $sample['data'];
        self::assertSame($sample['hash'], FilterSeoRowValidator::canonicalHash($data));
        unset($data['variants'][0]['inventory']['mrc']);
        self::assertSame($sample['hash_without_mrc'], FilterSeoRowValidator::canonicalHash($data));
    }

    public function testV5ValidatorAcceptsTheBlockWithoutChangingTheLine(): void
    {
        $fixture = $this->i18n();
        foreach ([self::MRC, null, 'broken'] as $mrc) {
            $row = $this->row($mrc, [self::inventoryRow()]);
            $row['hash'] = FilterSeoRowValidator::canonicalHash($row['data']);
            self::assertSame($row, (new ProductV5Validator())->validate($row, $fixture['product_content_languages'],
                array_column($fixture['satellite_languages'], 'id', 'href_lang'), [], json_encode($row)));
        }
    }

    public function testStoreReadsOldAndNewPayloadsInOneQuery(): void
    {
        $store = $this->store();
        $rows = [self::inventoryRow()];
        $legacy = json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $this->stored[1] = $legacy;
        $store->replace(2, 'scope', $rows, self::MRC);
        $store->replace(3, 'scope', [], self::MRC);
        $store->replace(4, 'scope', $rows, null);
        self::assertSame($legacy, $this->stored[4], 'without MRC the payload keeps the old form');

        $this->queries = [];
        self::assertSame([
            1 => ['rows' => $rows, 'mrc' => null],
            2 => ['rows' => $rows, 'mrc' => self::MRC],
            3 => ['rows' => [], 'mrc' => self::MRC],
            4 => ['rows' => $rows, 'mrc' => null],
        ], $store->blocksForVariants([1, 2, 3, 4, 5], 'scope'));
        self::assertCount(1, $this->queries);

        // Админская карточка читает forVariants(): форма ответа прежняя, МРЦ туда не попадает.
        self::assertSame([1 => $rows, 2 => $rows, 3 => [], 4 => $rows], $store->forVariants([1, 2, 3, 4], 'scope'));
        self::assertSame([], $store->blocksForVariants([], 'scope'));
    }

    /** @dataProvider modes */
    public function testMrcIsRefreshedWithoutTouchingHashesPriceAndStock(string $mode): void
    {
        $env = $this->env();
        $rows = [self::inventoryRow()];
        $this->sync($env, 'full', $this->row(false, $rows));
        self::assertCount(1, $env->var->rows);
        $id = (int) array_keys($env->var->rows)[0];
        $legacyPayload = $this->stored[$id];
        self::assertSame($rows, json_decode($legacyPayload, true));

        // Цена и остаток витрины намеренно отличаются от ядра.
        $env->var->rows[$id]['price'] = '999.00';
        $env->var->rows[$id]['stock'] = 77;
        $env->var->updateCalls = [];
        $map = $env->map->rows;
        $variants = $env->var->rows;
        $products = $env->prod->rows;

        $next = array_replace(self::MRC, ['amount' => '2100.00', 'calculated_at' => '2026-12-17T04:05:06Z']);
        foreach ([self::MRC, $next, $next, null, self::MRC] as $step => $mrc) {
            $this->sync($env, $mode, $this->row($mrc, $rows));
            self::assertSame(['rows' => $rows, 'mrc' => $mrc], $this->store()->blocksForVariants([$id], 'any')[$id], "step {$step}");
            self::assertSame($map, $env->map->rows, "step {$step}: applied hashes stay");
            self::assertSame($variants, $env->var->rows, "step {$step}: price and stock stay");
            self::assertSame($products, $env->prod->rows, "step {$step}");
            self::assertSame([], $env->var->updateCalls, "step {$step}");
        }

        // Ядро старой версии: блок из двух ключей убирает МРЦ, строки и цена прежние.
        $this->sync($env, $mode, $this->row(false, $rows));
        self::assertSame($legacyPayload, $this->stored[$id]);
        self::assertSame($map, $env->map->rows);
        self::assertSame([], $env->var->updateCalls);

        // Контроль: изменение цены в ядре по-прежнему доходит до витрины вместе с МРЦ.
        $changed = $this->row(self::MRC, $rows);
        $changed['data']['variants'][0]['price']['amount'] = '555.00';
        $this->sync($env, $mode, $changed);
        self::assertSame('555.00', $env->var->rows[$id]['price']);
        self::assertSame(self::MRC, $this->store()->blocksForVariants([$id], 'any')[$id]['mrc']);
    }

    public function modes(): array
    {
        return ['full' => ['full'], 'price_stock' => ['price_stock']];
    }

    /** @dataProvider modes */
    public function testRepeatedSnapshotWritesNothingAndHoldKeepsMrc(string $mode): void
    {
        $env = $this->env();
        $this->sync($env, 'full', $this->row(self::MRC, [self::inventoryRow()]));
        $before = $this->stored;
        $this->queries = [];
        $this->sync($env, $mode, $this->row(self::MRC, [self::inventoryRow()]));
        self::assertSame([], $this->inserts());

        $hold = $this->row(false, []);
        $hold['data']['variants'][0]['inventory'] = ['action' => 'hold'];
        $this->sync($env, 'price_stock', $hold);
        self::assertSame([], $this->inserts());
        self::assertSame($before, $this->stored);
    }

    public function testBrokenMrcIsReportedWithoutItsValueAndImportContinues(): void
    {
        $env = $this->env();
        $stats = $this->sync($env, 'full', $this->row(array_replace(self::MRC, ['amount' => '-4321.00']), [self::inventoryRow()]));
        $report = $stats->toArray();
        self::assertSame(1, $report['variant_inventory_issues']['count'] ?? null);
        self::assertSame('invalid_mrc', $report['variant_inventory_issues']['samples'][0]['code'] ?? null);
        self::assertStringNotContainsString('4321', json_encode($report));
        self::assertSame([self::inventoryRow()], json_decode(array_values($this->stored)[0], true));
    }

    /** @return array<int, string> */
    private function inserts(): array
    {
        return array_values(array_filter($this->queries, static function (string $sql): bool {
            return strpos($sql, 'INSERT INTO') === 0;
        }));
    }

    /** @param mixed $mrc false = блок без ключа mrc (старое ядро) */
    private function row($mrc, array $inventoryRows): array
    {
        $row = $this->i18n()['product_row'];
        $row['data']['documents'] = [];
        $row['data']['feature_values'] = [];
        $row['data']['variants'][0]['inventory'] = ['action' => 'replace', 'rows' => $inventoryRows]
            + ($mrc === false ? [] : ['mrc' => $mrc]);

        return $row;
    }

    private static function inventoryRow(): array
    {
        return ['key' => 'supplier:1:1', 'source' => 'technosouz.ru', 'warehouse' => 'Склад', 'quantity' => 7,
            'observed_at' => '2026-12-16T04:05:06Z', 'core_path' => '/catalog/products/1/edit?tab=variants&variant=2',
            'supplier_sku' => 'TS-1', 'offer_url' => null, 'purchase' => ['amount' => '1234.50', 'currency' => 'RUB']];
    }

    private function sync(object $env, string $mode, array $row): \Okay\Modules\Format\CoreSync\Core\Apply\ApplyStats
    {
        $package = $this->nativeFull([], [$row]);
        $package[0]['sync_mode'] = $mode;
        try {
            [$status, $stats] = $this->runNativeFull($env->applier, $package);
        } finally {
            $this->removeNativePackage($package);
        }
        self::assertSame(Contract::STATUS_APPLIED, $status);
        self::assertSame(0, $stats->errors);

        return $stats;
    }

    private function env(): object
    {
        $fixture = $this->i18n();
        $languages = $this->createMock(Languages::class);
        $languages->method('getAllLanguages')->willReturn(array_map(static function ($language) {
            return (object) $language;
        }, $fixture['satellite_languages']));
        $languages->method('getLangId')->willReturn(91);
        $env = $this->buildEnv(['UAH' => 7], $languages);
        $settings = $this->createMock(Settings::class);
        $settings->method('get')->willReturnCallback(static function ($key) {
            if ($key === VariantInventoryStore::READY) {
                return true;
            }
            if ($key === 'coresync_settings') {
                return ['currency_map' => ['UAH' => 7], 'lang_id' => 1, 'source_instance' => 'i18n-fixture'];
            }

            return ['product_routes_template__default' => 'products', 'category_routes_template__default' => 'catalog'][$key] ?? null;
        });
        foreach (['variantInventoryStore' => $this->store(), 'settings' => $settings] as $name => $value) {
            $property = new \ReflectionProperty($env->applier, $name);
            $property->setAccessible(true);
            $property->setValue($env->applier, $value);
        }

        return $env;
    }

    private function store(): VariantInventoryStore
    {
        $db = $this->createMock(Database::class);
        $db->method('query')->willReturnCallback(function ($query) {
            $this->queries[] = $query->getStatement();
            $binds = $query->getBindValues();
            if (strpos($query->getStatement(), 'INSERT INTO') === 0) {
                $this->stored[$binds['variant_id']] = $binds['payload'];
            }

            return true;
        });
        $db->method('results')->willReturnCallback(function () {
            $rows = [];
            foreach ($this->stored as $id => $payload) {
                $rows[] = (object) ['variant_id' => $id, 'payload' => $payload];
            }

            return $rows;
        });
        $queries = $this->createMock(QueryFactory::class);
        $queries->method('newSqlQuery')->willReturnCallback(static function () {
            return new SqlQuery();
        });

        return new VariantInventoryStore($db, $queries);
    }

    private function i18n(): array
    {
        return json_decode((string) file_get_contents(getenv('SATELLITE_I18N_CONTRACT')), true);
    }

    /** Общая фикстура контракта, лежит в ядре рядом с SATELLITE_I18N_CONTRACT. */
    private function contract(): array
    {
        $path = dirname((string) getenv('SATELLITE_I18N_CONTRACT')) . '/satellite-variant-inventory-mrc-v1.json';
        self::assertFileExists($path);

        return json_decode((string) file_get_contents($path), true);
    }
}
