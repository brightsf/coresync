<?php

namespace Tests\Modules\Format\CoreSync;

use Okay\Core\Database;
use Okay\Core\Languages;
use Okay\Core\QueryFactory;
use Okay\Core\QueryFactory\SqlQuery;
use Okay\Core\Settings;
use Okay\Modules\Format\CoreSync\Core\ChangeJournal;
use Okay\Modules\Format\CoreSync\Core\ChangeJournalView;
use Okay\Modules\Format\CoreSync\Core\Contract;
use Okay\Modules\Format\CoreSync\Core\VariantInventoryStore;
use PHPUnit\Framework\TestCase;
use Tests\Modules\Format\CoreSync\Support\BuildsNativeFullHarness;

require_once __DIR__ . '/Support/BuildsNativeFullHarness.php';

/** 1.13.0: журнал "было / стало". Пишет только разницу, читает "было" с сайта и никогда не мешает обмену. */
final class ChangeJournalTest extends TestCase
{
    use BuildsNativeFullHarness;

    /** @var array<int, string> payload остатков по variant_id */
    private $stored = [];
    /** @var array<int, array<string, mixed>> строки журнала */
    private $written = [];
    /** @var array<int, string> запросы журнала */
    private $queries = [];
    private $broken = false;
    private $brokenInsert = false;
    private $clock = 1797500000;
    private $config = ['change_journal' => 1];
    private $span = 0;

    /** @dataProvider modes */
    public function testEveryKindIsWrittenOnceWithSiteValuesBefore(string $mode): void
    {
        $env = $this->env();
        $this->sync($env, 'full', $this->row([$this->offer('a', 7, '1234.50'), $this->offer('b', 1, '10.00')], '1990.00'));
        $id = (int) array_keys($env->var->rows)[0];
        // Ручная правка на сайте: "было" должно быть ею, а не прошлым значением ядра.
        $env->var->rows[$id]['price'] = '999.00';
        $env->var->rows[$id]['stock'] = null;
        $this->written = [];

        $next = $this->row([$this->offer('a', 5, '1300.00'), $this->offer('c', 3, '20.00')], '2100.00');
        $next['data']['variants'][0]['price']['amount'] = '555.00';
        $next['data']['variants'][0]['stock'] = 12;
        $this->sync($env, $mode, $next);

        self::assertSame('555.00', $env->var->rows[$id]['price']);
        $got = [];
        foreach ($this->written as $row) {
            self::assertSame($id, $row['variant_id']);
            $got[$row['kind']] = [$row['old_value'], $row['new_value'], $row['supplier'], $row['warehouse']];
        }
        self::assertCount(7, $this->written);
        self::assertSame(['999', '555', null, null], $got['price']);
        self::assertSame([null, '12', null, null], $got['stock']);
        self::assertSame(['1990 RUB', '2100 RUB', 'mrc.ru', null], $got['mrc']);
        self::assertSame(['7', '5', 'a.ru', 'Склад a'], $got['supplier_stock']);
        self::assertSame(['1234.5 RUB', '1300 RUB', 'a.ru', 'Склад a'], $got['purchase']);
        self::assertSame([null, 'остаток 3, закупка 20 RUB', 'c.ru', 'Склад c'], $got['offer_added']);
        self::assertSame(['остаток 1, закупка 10 RUB', null, 'b.ru', 'Склад b'], $got['offer_removed']);

        $this->written = [];
        $this->sync($env, $mode, $next);
        self::assertSame([], $this->written, 'a repeated exchange adds nothing');
    }

    /** @dataProvider modes */
    public function testNewObservationDateAloneIsNotAChange(string $mode): void
    {
        $env = $this->env();
        $this->sync($env, 'full', $this->row([$this->offer('a', 7, '1234.50')], '1990.00'));
        $this->written = [];
        $offer = ['observed_at' => '2026-12-17T10:00:00Z'] + $this->offer('a', 7, '1234.5');
        $this->sync($env, $mode, $this->row([$offer], '1990'));
        self::assertSame([], $this->written);
        self::assertStringContainsString('2026-12-17T10:00:00Z', array_values($this->stored)[0]);
    }

    /** @dataProvider brokenAndDisabled */
    public function testSiteValuesAreTheSameWithJournalOnOffAndBroken(array $config, bool $broken): void
    {
        $expected = $this->siteAfterTwoExchanges();
        $this->config = $config;
        $this->broken = $broken;
        $this->stored = $this->written = $this->queries = [];
        self::assertSame($expected, $this->siteAfterTwoExchanges());
        self::assertSame([], $this->written);
        self::assertCount($broken ? 2 : 0, $this->queries, 'off: no queries; broken: one attempt per exchange');
    }

    public function brokenAndDisabled(): array
    {
        return ['off' => [[], false], 'off explicitly' => [['change_journal' => 0], false], 'table is unavailable' => [['change_journal' => 1], true]];
    }

    public function testFailedInsertSwitchesTheJournalOffUntilTheNextExchange(): void
    {
        $expected = $this->siteAfterTwoExchanges();
        $this->stored = $this->written = [];
        $this->brokenInsert = true;
        self::assertSame($expected, $this->siteAfterTwoExchanges());
        $journal = $this->journal(5000);
        $journal->begin(1, 1);
        $journal->add($journal->createdVariant(1, ['price' => '1']));
        $journal->flush();
        self::assertFalse($journal->isActive());
        $this->brokenInsert = false;
        $journal->begin(2, 2);
        $journal->add($journal->createdVariant(1, ['price' => '1']));
        $journal->finish();
        self::assertCount(1, $this->written);
    }

    /** Оборванное чтение "было" очищает начатый запрос общей сущности и не мешает следующей записи. */
    public function testBrokenReadBeforeWriteResetsTheEntity(): void
    {
        $env = $this->env();
        $entity = new class {
            public $flushed = 0;

            public function findOne(array $filter)
            {
                throw new \RuntimeException('query was killed');
            }

            public function flush(): void
            {
                $this->flushed++;
            }
        };
        $this->sync($env, 'full', $this->row([$this->offer('a', 7, '1.00')], '1.00'));
        $method = new \ReflectionMethod($env->applier, 'readBeforeWrite');
        $method->setAccessible(true);
        self::assertNull($method->invoke($env->applier, $entity, 1));
        self::assertSame(1, $entity->flushed);
    }

    public function testTimeIsTheMomentOfTheChangeNotOfTheBatch(): void
    {
        $journal = $this->journal(5000);
        $journal->begin(1, 1);
        $journal->add($journal->createdVariant(1, ['price' => '1']));
        $this->clock += 1800;
        $journal->add($journal->createdVariant(2, ['price' => '1']));
        $journal->finish();
        self::assertSame(1800, strtotime($this->written[1]['created']) - strtotime($this->written[0]['created']));
    }

    public function testRunAndTableLimitsStopRecordingWithAServiceRow(): void
    {
        $journal = $this->journal(2);
        $journal->begin(5, 70);
        $journal->add(array_fill(0, 5, $journal->createdVariant(3, ['price' => '10.00'])[0]));
        $journal->finish();
        self::assertSame(['variant_created', 'variant_created', 'limit'], array_column($this->written, 'kind'));
        self::assertSame('3', $this->written[2]['new_value']);

        $this->written = [];
        $this->span = 1000;
        $journal->begin(6, 71);
        $journal->add($journal->createdVariant(3, ['price' => '10.00']));
        $journal->finish();
        self::assertSame(['limit'], array_column($this->written, 'kind'));
    }

    public function testRowsAreWrittenInBatches(): void
    {
        $journal = $this->journal(5000);
        $journal->begin(5, 70);
        for ($i = 0; $i < 1201; $i++) {
            $journal->add($journal->createdVariant($i + 1, ['price' => '1']));
        }
        $journal->finish();
        self::assertCount(1201, $this->written);
        self::assertCount(3, array_filter($this->queries, static function ($sql) { return strpos($sql, 'INSERT') === 0; }));
    }

    public function testViewSpeaksToStaff(): void
    {
        $row = static function (string $kind, ?string $old, ?string $new, ?string $supplier = null, int $product = 1) {
            return (object) ['created' => '2026-12-17 21:30:00', 'snapshot_version' => 650, 'product_id' => $product, 'sku' => 'A', 'kind' => $kind,
                'old_value' => $old, 'new_value' => $new, 'supplier' => $supplier, 'warehouse' => null];
        };
        $rows = ChangeJournalView::rows([
            $row('price', '1234567.5', null), $row('stock', null, '0'), $row('currency', '2', '9'),
            $row('purchase', '10 RUB', '1000.25 USD', 's'), $row('visible', '1', '0', null, 7),
        ], [1 => 'Насос'], ['2' => 'RUR']);
        self::assertSame("1\u{00A0}000,25\u{00A0}USD", $rows[3]['new'], 'a sum never breaks across lines');
        foreach ($rows as &$plain) {
            $plain = ['old' => str_replace("\u{00A0}", ' ', $plain['old']), 'new' => str_replace("\u{00A0}", ' ', $plain['new'])] + $plain;
        }
        unset($plain);
        self::assertSame(['18.12.2026 00:30', 'Насос', '1 234 567,50', 'нет', ''], [$rows[0]['time'], $rows[0]['product'], $rows[0]['old'], $rows[0]['new'], $rows[0]['warehouse']]);
        self::assertSame(['всегда в наличии', '0'], [$rows[1]['old'], $rows[1]['new']]);
        self::assertSame(['RUR', '9'], [$rows[2]['old'], $rows[2]['new']]);
        self::assertSame(['10 ₽', '1 000,25 USD', 'По поставщику'], [$rows[3]['old'], $rows[3]['new'], $rows[3]['warehouse']]);
        self::assertSame(['показан', 'скрыт', 'Товар удалён', 0], [$rows[4]['old'], $rows[4]['new'], $rows[4]['product'], $rows[4]['product_id']]);
    }

    public function testJournalPageUsesTheProductsRightAndIsOffByDefault(): void
    {
        self::assertFalse(Contract::changeJournal(null));
        self::assertFalse(Contract::changeJournal(['enabled' => 1]));
        self::assertTrue(Contract::changeJournal(['change_journal' => '1']));
        $init = (string) file_get_contents(dirname(__DIR__, 4) . '/Okay/Modules/Format/CoreSync/Init/Init.php');
        self::assertMatchesRegularExpression("~'CoreSyncJournalAdmin'\),\s+StaffAccess::PERMISSION~", $init);
    }

    public function modes(): array
    {
        return ['full' => ['full'], 'price_stock' => ['price_stock']];
    }

    private function siteAfterTwoExchanges(): array
    {
        $env = $this->env();
        $this->sync($env, 'full', $this->row([$this->offer('a', 7, '1234.50')], '1990.00'));
        $next = $this->row([$this->offer('a', 5, '1.00')], '2100.00');
        $next['data']['variants'][0]['price']['amount'] = '555.00';
        $this->sync($env, 'price_stock', $next);

        return [$env->var->rows, $env->prod->rows, $env->map->rows, $this->stored];
    }

    private function offer(string $key, int $quantity, string $purchase): array
    {
        return ['key' => 'supplier:' . $key, 'source' => $key . '.ru', 'warehouse' => 'Склад ' . $key, 'quantity' => $quantity,
            'observed_at' => '2026-12-16T04:05:06Z', 'core_path' => '/catalog/products/1/edit?tab=variants&variant=2',
            'supplier_sku' => 'TS-1', 'offer_url' => null, 'purchase' => ['amount' => $purchase, 'currency' => 'RUB']];
    }

    private function row(array $offers, string $mrc): array
    {
        $row = $this->i18n()['product_row'];
        $row['data']['documents'] = [];
        $row['data']['feature_values'] = [];
        $row['data']['variants'][0]['inventory'] = ['action' => 'replace', 'rows' => $offers,
            'mrc' => ['amount' => $mrc, 'currency' => 'RUB', 'source' => 'mrc.ru', 'calculated_at' => '2026-12-16T04:05:06Z']];

        return $row;
    }

    private function sync(object $env, string $mode, array $row): void
    {
        $package = $this->nativeFull([], [$row]);
        $package[0]['sync_mode'] = $mode;
        $env->journal->begin(1, 1);
        try {
            [$status, $stats] = $this->runNativeFull($env->applier, $package);
        } finally {
            $env->journal->finish();
            $this->removeNativePackage($package);
        }
        self::assertSame(Contract::STATUS_APPLIED, $status);
        self::assertSame(0, $stats->errors);
    }

    private function env(): object
    {
        $languages = $this->createMock(Languages::class);
        $languages->method('getAllLanguages')->willReturn(array_map(static function ($language) {
            return (object) $language;
        }, $this->i18n()['satellite_languages']));
        $languages->method('getLangId')->willReturn(91);
        $env = $this->buildEnv(['UAH' => 7], $languages);
        $env->journal = $this->journal(5000);
        $replace = ['variantInventoryStore' => new VariantInventoryStore($this->inventoryDb(), $this->factory()),
            'settings' => $this->settings(), 'changeJournal' => $env->journal];
        foreach ($replace as $name => $value) {
            $property = new \ReflectionProperty($env->applier, $name);
            $property->setAccessible(true);
            $property->setValue($env->applier, $value);
        }

        return $env;
    }

    private function settings(): Settings
    {
        $settings = $this->createMock(Settings::class);
        $settings->method('get')->willReturnCallback(function ($key) {
            return [
                VariantInventoryStore::READY => true, ChangeJournal::READY => '1',
                'coresync_settings' => ['currency_map' => ['UAH' => 7], 'lang_id' => 1, 'source_instance' => 'i18n-fixture'] + $this->config,
                'product_routes_template__default' => 'products', 'category_routes_template__default' => 'catalog',
            ][$key] ?? null;
        });

        return $settings;
    }

    private function journal(int $limit): ChangeJournal
    {
        $db = $this->createMock(Database::class);
        $last = '';
        $db->method('query')->willReturnCallback(function ($query) use (&$last) {
            $last = $this->queries[] = $query->getStatement();
            if ($this->broken || ($this->brokenInsert && strpos($last, 'INSERT INTO') === 0)) {
                return false;
            }
            if (strpos($last, 'INSERT INTO') === 0) {
                $bind = $query->getBindValues();
                for ($i = 0; array_key_exists('kind' . $i, $bind); $i++) {
                    $row = [];
                    foreach (['variant_id', 'kind', 'old_value', 'new_value', 'supplier', 'warehouse', 'created'] as $field) {
                        $row[$field] = $bind[$field . $i];
                    }
                    $this->written[] = $row;
                }
            }

            return true;
        });
        $db->method('results')->willReturnCallback(function () use (&$last) {
            return strpos($last, 'MAX(id)') !== false ? [(object) ['span' => $this->span]] : [];
        });

        return new class($db, $this->factory(), $this->settings(), $limit, function (): int { return $this->clock; }) extends ChangeJournal {
            private $limit;
            private $clock;

            public function __construct($db, $queries, $settings, int $limit, callable $clock)
            {
                $this->clock = $clock;
                parent::__construct($db, $queries, $settings);
                $this->limit = $limit;
            }

            protected function now(): int
            {
                return ($this->clock)();
            }

            protected function maxRowsPerRun(): int
            {
                return $this->limit;
            }

            protected function maxRowsInTable(): int
            {
                return $this->limit;
            }
        };
    }

    private function inventoryDb(): Database
    {
        $db = $this->createMock(Database::class);
        $db->method('query')->willReturnCallback(function ($query) {
            $bind = $query->getBindValues();
            if (strpos($query->getStatement(), 'INSERT INTO') === 0) {
                $this->stored[$bind['variant_id']] = $bind['payload'];
            }

            return true;
        });
        $db->method('results')->willReturnCallback(function () {
            return array_map(static function ($id, $payload) {
                return (object) ['variant_id' => $id, 'payload' => $payload];
            }, array_keys($this->stored), $this->stored);
        });

        return $db;
    }

    private function factory(): QueryFactory
    {
        $queries = $this->createMock(QueryFactory::class);
        $queries->method('newSqlQuery')->willReturnCallback(static function () {
            return new SqlQuery();
        });

        return $queries;
    }

    private function i18n(): array
    {
        return json_decode((string) file_get_contents(getenv('SATELLITE_I18N_CONTRACT')), true);
    }
}
