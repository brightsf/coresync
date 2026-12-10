<?php
namespace Tests\Modules\Format\CoreSync;

use Okay\Core\Database;
use Okay\Core\Languages;
use Okay\Core\QueryFactory;
use Okay\Core\QueryFactory\SqlQuery;
use Okay\Core\Settings;
use Okay\Modules\Format\CoreSync\Core\Apply\FilterSeoRowValidator;
use Okay\Modules\Format\CoreSync\Core\Exceptions\ManifestException;
use Okay\Modules\Format\CoreSync\Core\ProductV5Validator;
use Okay\Modules\Format\CoreSync\Core\VariantInventory;
use Okay\Modules\Format\CoreSync\Core\VariantInventoryStore;
use PHPUnit\Framework\TestCase;
use Tests\Modules\Format\CoreSync\Support\BuildsNativeFullHarness;

require_once __DIR__.'/Support/BuildsNativeFullHarness.php';

/**
 * 1.11.0: inventory rows carry either the legacy 6 keys or exactly 9 keys
 * (capability variant_inventory_offer_details 1.0.0: supplier_sku, offer_url, purchase).
 * The new keys are soft: a malformed value becomes null with an issue, the row and the import stay.
 */
final class VariantInventoryOfferDetailsTest extends TestCase
{
    use BuildsNativeFullHarness;

    private const CORE_PATH = '/matching?match_id=1&supplier_offer_id=2&import_profile_id=3';

    public function testLegacySixKeyAndDetailedNineKeyRowsAreAcceptedByteExact(): void
    {
        $legacy = $this->legacyRow('supplier:1:1');
        $detailed = $this->detailedRow('supplier:2:1');
        $issues = [];
        $rows = VariantInventory::replacement(['action' => 'replace', 'rows' => [$detailed, $legacy]], $issues);
        self::assertSame([$legacy, $detailed], $rows);
        self::assertSame([], $issues);
    }

    public function testNullDetailsAreAccepted(): void
    {
        $row = $this->detailedRow('own:1', ['supplier_sku' => null, 'offer_url' => null, 'purchase' => null]);
        $issues = [];
        self::assertSame([$row], VariantInventory::replacement(['action' => 'replace', 'rows' => [$row]], $issues));
        self::assertSame([], $issues);
    }

    /** @dataProvider wrongShapes */
    public function testRowsWithOtherKeyCountsOrForeignKeysRemainFatal(array $row): void
    {
        $this->expectException(ManifestException::class);
        $this->expectExceptionMessage('Invalid variant inventory row');
        VariantInventory::replacement(['action' => 'replace', 'rows' => [$row]]);
    }

    public function wrongShapes(): array
    {
        $legacy = $this->legacyRow('supplier:1:1');
        $detailed = $this->detailedRow('supplier:1:1');
        $eight = $detailed;
        unset($eight['purchase']);
        $foreignNine = $legacy + ['supplier_sku' => null, 'offer_url' => null, 'net_cost' => null];

        return [
            'seven keys' => [$legacy + ['supplier_sku' => 'A-1']],
            'eight keys' => [$eight],
            'nine keys with a foreign key' => [$foreignNine],
            'ten keys' => [$detailed + ['extra' => 1]],
            'nine keys without core_path' => [array_diff_key($detailed, ['core_path' => 0]) + ['other' => null]],
        ];
    }

    /** @dataProvider badDetails */
    public function testMalformedDetailBecomesNullWithIssueAndKeepsStock(string $field, $value, string $code): void
    {
        $bad = $this->detailedRow('supplier:1:1', [$field => $value]);
        $good = $this->detailedRow('supplier:2:1');
        $issues = [];
        $rows = VariantInventory::replacement(['action' => 'replace', 'rows' => [$bad, $good]], $issues);
        self::assertCount(2, $rows);
        self::assertNull($rows[0][$field]);
        self::assertSame(7, $rows[0]['quantity']);
        self::assertSame(self::CORE_PATH, $rows[0]['core_path']);
        self::assertSame([['code' => $code, 'row_key' => 'supplier:1:1']], $issues);
        self::assertSame($good, $rows[1]);
    }

    public function badDetails(): array
    {
        return [
            'sku too long' => ['supplier_sku', str_repeat('A', 256), 'invalid_supplier_sku'],
            'sku not a string' => ['supplier_sku', 12345, 'invalid_supplier_sku'],
            'url javascript' => ['offer_url', 'javascript:alert(1)', 'invalid_offer_url'],
            'url ftp' => ['offer_url', 'ftp://supplier.example/p/1', 'invalid_offer_url'],
            'url relative' => ['offer_url', '/p/1', 'invalid_offer_url'],
            'url protocol relative' => ['offer_url', '//supplier.example/p/1', 'invalid_offer_url'],
            'url userinfo' => ['offer_url', 'https://user:pw@supplier.example/p/1', 'invalid_offer_url'],
            'url user only' => ['offer_url', 'https://user@supplier.example/p/1', 'invalid_offer_url'],
            'url too long' => ['offer_url', 'https://supplier.example/'.str_repeat('a', 2048 - 24), 'invalid_offer_url'],
            'url whitespace' => ['offer_url', "https://supplier.example/p 1", 'invalid_offer_url'],
            'url newline' => ['offer_url', "https://supplier.example/p\n1", 'invalid_offer_url'],
            'url not a string' => ['offer_url', ['https://supplier.example/'], 'invalid_offer_url'],
            'purchase string' => ['purchase', '100.00', 'invalid_purchase'],
            'purchase float amount' => ['purchase', ['amount' => 100.5, 'currency' => 'RUB'], 'invalid_purchase'],
            'purchase not decimal' => ['purchase', ['amount' => '1e3', 'currency' => 'RUB'], 'invalid_purchase'],
            'purchase negative' => ['purchase', ['amount' => '-1.00', 'currency' => 'RUB'], 'invalid_purchase'],
            'purchase currency lowercase' => ['purchase', ['amount' => '1.00', 'currency' => 'rub'], 'invalid_purchase'],
            'purchase currency four letters' => ['purchase', ['amount' => '1.00', 'currency' => 'RUBL'], 'invalid_purchase'],
            'purchase extra key' => ['purchase', ['amount' => '1.00', 'currency' => 'RUB', 'vat' => '20'], 'invalid_purchase'],
            'purchase missing currency' => ['purchase', ['amount' => '1.00'], 'invalid_purchase'],
        ];
    }

    public function testBoundaryDetailsAreAccepted(): void
    {
        $url = 'https://supplier.example/'.str_repeat('a', 2048 - 25);
        self::assertSame(2048, strlen($url));
        $row = $this->detailedRow('supplier:1:1', [
            'supplier_sku' => str_repeat('Ж', 255),
            'offer_url' => $url,
            'purchase' => ['amount' => '0', 'currency' => 'USD'],
        ]);
        $issues = [];
        self::assertSame([$row], VariantInventory::replacement(['action' => 'replace', 'rows' => [$row]], $issues));
        self::assertSame([], $issues);
        $http = $this->detailedRow('supplier:1:1', ['offer_url' => 'HTTP://Supplier.example/p?id=1']);
        self::assertSame([$http], VariantInventory::replacement(['action' => 'replace', 'rows' => [$http]], $issues));
        self::assertSame([], $issues);
    }

    public function testDisplayGroupsBySourceInFirstAppearanceOrderAndPadsLegacyRows(): void
    {
        $rows = [
            $this->detailedRow('supplier:1:1', ['source' => 'technosouz.ru', 'warehouse' => 'Склад Балашиха']),
            $this->legacyRow('supplier:2:1', ['source' => 'ampika.ru', 'warehouse' => null, 'observed_at' => '2026-12-09T08:05:00Z']),
            $this->detailedRow('supplier:3:1', ['source' => 'technosouz.ru', 'warehouse' => 'Основной', 'purchase' => null]),
        ];
        $groups = VariantInventory::displayGroups($rows);
        self::assertSame(['technosouz.ru', 'ampika.ru'], array_column($groups, 'source'));
        self::assertSame(['supplier:1:1', 'supplier:3:1'], array_column($groups[0]['rows'], 'key'));
        self::assertSame('Склад Балашиха', $groups[0]['rows'][0]['warehouse_label']);
        self::assertSame('1234.50 RUB', $groups[0]['rows'][0]['purchase_label']);
        self::assertNull($groups[0]['rows'][1]['purchase_label']);
        $legacy = $groups[1]['rows'][0];
        self::assertSame('По поставщику', $legacy['warehouse_label']);
        self::assertNull($legacy['supplier_sku']);
        self::assertNull($legacy['offer_url']);
        self::assertNull($legacy['purchase_label']);
        self::assertSame('09.12.2026 08:05', $legacy['observed_label']);
        self::assertSame([], VariantInventory::displayGroups([]));
    }

    public function testSmartyRendersGroupedTableAndEscapesSupplierPage(): void
    {
        $hostile = 'https://supplier.example/p?q="><script>alert(1)</script>';
        $issues = [];
        $accepted = VariantInventory::replacement(['action' => 'replace', 'rows' => [
            $this->detailedRow('supplier:1:1', ['source' => 'technosouz.ru', 'warehouse' => 'Склад "Ростов"', 'offer_url' => $hostile, 'supplier_sku' => 'TS-<b>1</b>']),
            $this->legacyRow('supplier:2:1', ['source' => 'ampika.ru']),
        ]], $issues);
        self::assertSame($hostile, $accepted[0]['offer_url'], 'quotes and markup are a rendering concern, the validator keeps the address');
        $html = $this->render(VariantInventory::displayGroups($accepted), 'https://core.example');

        self::assertStringNotContainsString('<script>', $html);
        self::assertStringNotContainsString('<b>1</b>', $html);
        self::assertStringContainsString('href="'.htmlspecialchars($hostile, ENT_QUOTES, 'UTF-8').'" target="_blank" rel="noopener noreferrer nofollow"', $html);
        self::assertStringContainsString('TS-&lt;b&gt;1&lt;/b&gt;', $html);
        self::assertStringContainsString('1234.50 RUB', $html);
        self::assertStringContainsString('>Склад &quot;Ростов&quot;</a>', $html);
        self::assertStringContainsString('href="https://core.example'.htmlspecialchars(self::CORE_PATH, ENT_QUOTES, 'UTF-8').'"', $html);
        foreach (['Склад', 'Артикул', 'Доступно', 'Закупка', 'Обновлено (UTC)', 'Страница у поставщика'] as $column) {
            self::assertStringContainsString('>'.$column.'</th>', $html);
        }
        $first = strpos($html, 'technosouz.ru');
        $second = strpos($html, 'ampika.ru');
        self::assertNotFalse($first);
        self::assertNotFalse($second);
        self::assertLessThan($second, $first);
        self::assertSame(2, substr_count($html, 'scope="rowgroup"'));
        // Legacy row: SKU, purchase and supplier page show the dash; only one supplier page link exists.
        self::assertSame(1, substr_count($html, 'rel="noopener noreferrer nofollow"'));
        self::assertGreaterThanOrEqual(3, substr_count(substr($html, $second), '—'));
    }

    public function testSmartyWithoutOriginOrLinksRendersPlainNames(): void
    {
        $row = $this->legacyRow('supplier:1:1', ['core_path' => null, 'warehouse' => 'Основной']);
        $html = $this->render(VariantInventory::displayGroups([$row]), null);
        self::assertStringNotContainsString('<a ', $html);
        self::assertStringContainsString('Основной', $html);
        self::assertStringContainsString('Supplier', $html);
        self::assertSame('', trim($this->render([], 'https://core.example')));
    }

    public function testV5ValidatorAcceptsNineKeyRowsWithBadDetailsWithoutChangingSource(): void
    {
        $fixture = json_decode(file_get_contents(getenv('SATELLITE_I18N_CONTRACT')), true);
        $row = $fixture['product_row'];
        $row['data']['documents'] = [];
        $row['data']['feature_values'] = [];
        $row['data']['variants'][0]['inventory'] = ['action' => 'replace', 'rows' => [
            $this->detailedRow('supplier:1:1', ['offer_url' => 'javascript:alert(1)', 'purchase' => ['amount' => 'x', 'currency' => 'RUB']]),
        ]];
        $row['hash'] = FilterSeoRowValidator::canonicalHash($row['data']);
        $validated = (new ProductV5Validator())->validate($row, $fixture['product_content_languages'], array_column($fixture['satellite_languages'], 'id', 'href_lang'), [], json_encode($row));
        self::assertSame($row, $validated);
    }

    public function testFullSnapshotStoresDetailedRowsAndReportsBadDetails(): void
    {
        $fixture = json_decode(file_get_contents(getenv('SATELLITE_I18N_CONTRACT')), true);
        $languages = $this->createMock(Languages::class);
        $languages->method('getAllLanguages')->willReturn(array_map(static function ($lang) {return (object) $lang;}, $fixture['satellite_languages']));
        $languages->method('getLangId')->willReturn(91);
        $env = $this->buildEnv(['UAH' => 7], $languages);
        $stored = [];
        $db = $this->createMock(Database::class);
        $db->method('query')->willReturnCallback(static function ($q) use (&$stored) {
            $binds = $q->getBindValues();
            if (strpos($q->getStatement(), 'INSERT INTO') === 0) {$stored[$binds['variant_id']] = json_decode($binds['payload'], true);}
            return true;
        });
        $db->method('results')->willReturnCallback(static function () use (&$stored) {$rows = []; foreach ($stored as $id => $payload) {$rows[] = (object) ['variant_id' => $id, 'payload' => json_encode($payload)];} return $rows;});
        $queries = $this->createMock(QueryFactory::class);
        $queries->method('newSqlQuery')->willReturnCallback(static function () {return new SqlQuery();});
        $store = new VariantInventoryStore($db, $queries);
        $settings = $this->createMock(Settings::class);
        $settings->method('get')->willReturnCallback(static function ($key) {
            if ($key === VariantInventoryStore::READY) {return true;}
            if ($key === 'coresync_settings') {return ['currency_map' => ['UAH' => 7], 'lang_id' => 1, 'source_instance' => 'i18n-fixture'];}
            return ['product_routes_template__default' => 'products', 'category_routes_template__default' => 'catalog'][$key] ?? null;
        });
        foreach (['variantInventoryStore' => $store, 'settings' => $settings] as $name => $value) {$property = new \ReflectionProperty($env->applier, $name); $property->setAccessible(true); $property->setValue($env->applier, $value);}
        $row = $fixture['product_row'];
        $row['data']['documents'] = [];
        $row['data']['feature_values'] = [];
        $good = $this->detailedRow('supplier:1:1');
        $bad = $this->detailedRow('supplier:1:2', ['offer_url' => 'https://u:p@supplier.example/', 'supplier_sku' => str_repeat('x', 300)]);
        $legacy = $this->legacyRow('own:1');
        $row['data']['variants'][0]['inventory'] = ['action' => 'replace', 'rows' => [$good, $bad, $legacy]];
        $package = $this->nativeFull([], [$row]);
        try {
            [$status, $stats] = $this->runNativeFull($env->applier, $package);
            self::assertSame('applied', $status);
            self::assertSame(0, $stats->errors);
            $inventory = array_values($stored);
            self::assertCount(1, $inventory);
            $expectedBad = $bad;
            $expectedBad['offer_url'] = null;
            $expectedBad['supplier_sku'] = null;
            self::assertSame([$legacy, $good, $expectedBad], $inventory[0]);
            $report = $stats->toArray()['variant_inventory_issues'] ?? [];
            self::assertSame(2, $report['count'] ?? null);
            self::assertSame(['invalid_supplier_sku', 'invalid_offer_url'], array_column($report['samples'], 'code'));
        } finally {
            $this->removeNativePackage($package);
        }
    }

    private function render(array $groups, ?string $origin): string
    {
        $smarty = new \Smarty();
        $dir = sys_get_temp_dir().'/coresync-offer-details-smarty-'.uniqid();
        mkdir($dir);
        $smarty->setCompileDir($dir);
        try {
            $smarty->assign('coresync_inventory_origin', $origin);
            $smarty->assign('coresync_variant_inventory_groups', $groups);

            return $smarty->fetch(dirname(__DIR__, 4).'/Okay/Modules/Format/CoreSync/Backend/design/html/variant_inventory.tpl');
        } finally {
            foreach (glob($dir.'/*') as $f) {unlink($f);}
            rmdir($dir);
        }
    }

    private function legacyRow(string $key, array $override = []): array
    {
        return array_replace(['key' => $key, 'source' => 'Supplier', 'warehouse' => null, 'quantity' => 7, 'observed_at' => null, 'core_path' => self::CORE_PATH], $override);
    }

    private function detailedRow(string $key, array $override = []): array
    {
        return array_replace($this->legacyRow($key), [
            'supplier_sku' => 'TS-001',
            'offer_url' => 'https://supplier.example/catalog/item?id=42',
            'purchase' => ['amount' => '1234.50', 'currency' => 'RUB'],
        ], $override);
    }
}
