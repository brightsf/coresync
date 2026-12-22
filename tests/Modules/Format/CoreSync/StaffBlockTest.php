<?php

namespace Tests\Modules\Format\CoreSync;

use Okay\Core\Database;
use Okay\Core\EntityFactory;
use Okay\Core\Managers;
use Okay\Core\QueryFactory;
use Okay\Core\QueryFactory\SqlQuery;
use Okay\Core\Settings;
use Okay\Entities\ManagersEntity;
use Okay\Modules\Format\CoreSync\Core\Contract;
use Okay\Modules\Format\CoreSync\Core\StaffAccess;
use Okay\Modules\Format\CoreSync\Core\StaffBlock;
use Okay\Modules\Format\CoreSync\Core\VariantInventory;
use Okay\Modules\Format\CoreSync\Core\VariantInventoryStore;
use PHPUnit\Framework\TestCase;

/**
 * 1.12.0: блок "МРЦ, закупка и остатки" на странице товара. Видит только сотрудник с правом на товары,
 * включается настройкой модуля (по умолчанию выключен); без права и при выключенной настройке в хранилище
 * не ходит ни один запрос.
 */
final class StaffBlockTest extends TestCase
{
    private const MRC = ['amount' => '1990.00', 'currency' => 'RUB', 'source' => 'technosouz.ru', 'calculated_at' => '2026-12-16T04:05:06Z'];

    /** @var array<int, string> */
    private $stored = [];
    /** @var list<string> */
    private $queries = [];
    /** @var array<string, ?object> логин => менеджер, как его отдаёт ManagersEntity::get() */
    private $managers = [];
    /** @var list<mixed> */
    private $managerLookups = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->stored = [];
        $this->queries = [];
        $this->managerLookups = [];
        $this->managers = [
            'staff' => $this->manager('staff', 'products,orders'),
            'nopr' => $this->manager('nopr', 'orders'),
            'boss' => $this->manager('boss', null),
            'blank' => $this->manager('blank', ''),
        ];
    }

    // ---- настройка ----

    public function testSettingIsOffUnlessExplicitlyOn(): void
    {
        self::assertFalse(Contract::staffBlock(null));
        self::assertFalse(Contract::staffBlock([]));
        self::assertFalse(Contract::staffBlock(['enabled' => 1, 'sync_prices' => 1]));
        self::assertFalse(Contract::staffBlock([Contract::SETTINGS_STAFF_BLOCK_FIELD => 0]));
        self::assertFalse(Contract::staffBlock([Contract::SETTINGS_STAFF_BLOCK_FIELD => '0']));
        self::assertTrue(Contract::staffBlock([Contract::SETTINGS_STAFF_BLOCK_FIELD => 1]));
        self::assertTrue(Contract::staffBlock([Contract::SETTINGS_STAFF_BLOCK_FIELD => '1']));
    }

    // ---- доступ ----

    /** @dataProvider accessCases */
    public function testAccessIsDecidedByTheManagerRowNotBySessionAlone($session, bool $expected): void
    {
        self::assertSame($expected, $this->access()->allows($session));
    }

    public function accessCases(): array
    {
        return [
            'staff with products' => ['staff', true],
            'all rights (permissions NULL)' => ['boss', true],
            'empty permissions field means no rights' => ['blank', false],
            'manager without products' => ['nopr', false],
            'deleted manager still in session' => ['gone', false],
            'no session' => [null, false],
            'empty string' => ['', false],
            'false' => [false, false],
            'zero' => [0, false],
            'array' => [['staff'], false],
            'int id instead of login' => [1, false],
            'case differs from stored login' => ['STAFF', false],
        ];
    }

    public function testNoManagerLookupForAnEmptySession(): void
    {
        foreach ([null, '', false, 0, ['staff'], 1] as $session) {
            $this->access()->allows($session);
        }
        self::assertSame([], $this->managerLookups);
    }

    // ---- сборка данных ----

    public function testDisabledSettingTouchesNeitherManagersNorStore(): void
    {
        $this->seed(11, [$this->row()], self::MRC);
        foreach ([[], [Contract::SETTINGS_STAFF_BLOCK_FIELD => 0], null] as $config) {
            self::assertNull($this->block($config)->forVariants([11], 'staff'));
        }
        self::assertSame([], $this->managerLookups);
        self::assertSame([], $this->queries);
    }

    /** @dataProvider deniedSessions */
    public function testDeniedSessionNeverReachesTheStore($session): void
    {
        $this->seed(11, [$this->row()], self::MRC);
        self::assertNull($this->block([Contract::SETTINGS_STAFF_BLOCK_FIELD => 1])->forVariants([11], $session));
        self::assertSame([], $this->queries);
    }

    public function deniedSessions(): array
    {
        return ['none' => [null], 'no products' => ['nopr'], 'deleted' => ['gone'], 'blank rights' => ['blank'], 'garbage' => [['staff']]];
    }

    public function testStoreNotReadyIsSilent(): void
    {
        $this->seed(11, [$this->row()], self::MRC);
        self::assertNull($this->block([Contract::SETTINGS_STAFF_BLOCK_FIELD => 1], false)->forVariants([11], 'staff'));
        self::assertSame([], $this->queries);
    }

    public function testAllowedStaffGetsViewsOfAllVariantsInOneQuery(): void
    {
        $this->seed(11, [$this->row()], self::MRC);
        $this->seed(12, [], null);
        $views = $this->block([Contract::SETTINGS_STAFF_BLOCK_FIELD => 1])->forVariants([11, 12, 13], 'staff');

        self::assertCount(1, $this->queries, 'one query per product');
        self::assertSame([11, 12, 13], array_keys($views));
        self::assertSame("1\u{00A0}990\u{00A0}₽", $views[11]['mrc']['amount']);
        self::assertNull($views[12], 'a record without rows and MRC means no data');
        self::assertNull($views[13], 'no record means no data');
    }

    // ---- модель вида ----

    public function testViewKeepsZeroQuantityAndTreatsZeroPurchaseAsNoPrice(): void
    {
        $rows = $this->staffRows([
            ['key' => 'a', 'quantity' => 0, 'purchase' => ['amount' => '0.00', 'currency' => 'RUB'], 'supplier_sku' => '0'],
            ['key' => 'b', 'quantity' => null, 'purchase' => null, 'supplier_sku' => 'S', 'observed_at' => null, 'offer_url' => null],
        ]);
        self::assertSame('0', $rows[0]['quantity_label']);
        self::assertNull($rows[0]['purchase_label'], 'zero purchase is no price');
        self::assertSame('0', $rows[0]['supplier_sku']);
        self::assertNull($rows[1]['quantity_label']);
        self::assertNull($rows[1]['purchase_label']);
        self::assertNull($rows[1]['observed_label']);
    }

    public function testWarehouseLabelOnlyWhenItTellsSomething(): void
    {
        self::assertNull($this->staffRows([['key' => 'a', 'warehouse' => null]])[0]['warehouse_label']);
        $mixed = $this->staffRows([['key' => 'a', 'warehouse' => 'Москва'], ['key' => 'b', 'warehouse' => null]]);
        self::assertSame(['Москва', 'Склад не указан'], array_column($mixed, 'warehouse_label'));
        $none = $this->staffRows([['key' => 'a', 'warehouse' => null], ['key' => 'b', 'warehouse' => null, 'supplier_sku' => 'OTHER']]);
        self::assertSame([null, null], array_column($none, 'warehouse_label'));
    }

    public function testEmptyRowsAreHiddenAndASupplierOfEmptyRowsKeepsNone(): void
    {
        $empty = ['quantity' => null, 'purchase' => null, 'supplier_sku' => null, 'observed_at' => null, 'offer_url' => null, 'warehouse' => null];
        $rows = $this->staffRows([['key' => 'a', 'warehouse' => 'Москва'], ['key' => 'b'] + $empty]);
        self::assertCount(1, $rows);
        self::assertSame('Москва', $rows[0]['warehouse_label']);
        self::assertSame([], $this->staffRows([['key' => 'b'] + $empty]));
        self::assertSame([], $this->staffRows([['key' => 'b', 'purchase' => ['amount' => '0', 'currency' => 'RUB']] + $empty]));
    }

    public function testDuplicateOffersCollapseToTheFreshestAndDifferentOnesStay(): void
    {
        $same = ['warehouse' => null, 'quantity' => 0, 'purchase' => null, 'supplier_sku' => 'BTD red'];
        $rows = $this->staffRows([
            ['key' => 'a', 'observed_at' => '2026-12-16T10:00:00Z', 'offer_url' => 'https://shop.example/blue'] + $same,
            ['key' => 'b', 'observed_at' => '2026-12-17T10:00:00Z', 'offer_url' => 'https://shop.example/red'] + $same,
            ['key' => 'c', 'observed_at' => null] + $same,
            ['key' => 'd', 'quantity' => 3] + $same,
            ['key' => 'e', 'supplier_sku' => 'BTD blue'] + $same,
            ['key' => 'f', 'purchase' => ['amount' => '5.00', 'currency' => 'RUB']] + $same,
            ['key' => 'g', 'warehouse' => 'Москва'] + $same,
        ]);
        self::assertSame(['b', 'd', 'e', 'f', 'g'], array_column($rows, 'key'));
    }

    public function testCollapsedOfferKeepsALinkAndPagesWithoutArticleStay(): void
    {
        $old = ['observed_at' => '2026-12-16T10:00:00Z', 'offer_url' => 'https://a.example/1'];
        $new = ['observed_at' => '2026-12-17T10:00:00Z', 'offer_url' => null];
        foreach ([[$old, $new], [$new, $old]] as $pair) {
            $rows = $this->staffRows($pair);
            self::assertCount(1, $rows);
            self::assertSame('2026-12-17T10:00:00Z', $rows[0]['observed_at']);
            self::assertSame('https://a.example/1', $rows[0]['offer_url']);
        }
        self::assertCount(2, $this->staffRows([['supplier_sku' => null, 'offer_url' => 'https://a.example/1'], ['supplier_sku' => null, 'offer_url' => 'https://a.example/2']]));
    }

    public function testViewDatesAreMoscowTimeWithoutAZoneLabel(): void
    {
        $view = VariantInventory::staffView(['rows' => [$this->row(['observed_at' => '2026-12-16T22:30:00Z'])], 'mrc' => self::MRC]);
        self::assertSame('17.12.2026 01:30', $view['groups'][0]['rows'][0]['observed_label']);
        self::assertSame('16.12.2026 07:05', $view['mrc']['calculated_at']);
        self::assertSame('16.12.2026 22:30', VariantInventory::displayGroups([$this->row(['observed_at' => '2026-12-16T22:30:00Z'])])[0]['rows'][0]['observed_label'], 'admin card is not changed');
    }

    public function testTemplatePrintsOneDashForASupplierWithoutRows(): void
    {
        $payload = ['selected' => 11, 'many' => false, 'variants' => [['id' => 11, 'label' => 'x', 'view' => VariantInventory::staffView(['rows' => [
            $this->row(['source' => 'empty.ru', 'quantity' => null, 'purchase' => null, 'supplier_sku' => null, 'observed_at' => null, 'offer_url' => null, 'warehouse' => null]),
        ], 'mrc' => self::MRC])]]];
        $html = $this->render($payload);
        self::assertStringContainsString('empty.ru', $html);
        self::assertSame(1, substr_count($html, '—'));
        self::assertStringNotContainsString('Артикул', $html);
        self::assertStringNotContainsString('UTC', $html);
    }

    public function testImpossibleDateIsADashNotAnError(): void
    {
        self::assertNull($this->staffRows([['key' => 'a', 'observed_at' => '2026-13-40T25:61:61Z']])[0]['observed_label']);
    }

    public function testScriptIgnoresVariantsOfOtherProductCards(): void
    {
        $html = $this->render($this->payload());
        self::assertMatchesRegularExpression('~function show\(id\) \{[^}]*if \(!document\.querySelector\([^;]*\{ return; \}~s', $html);
    }

    private function staffRows(array $overrides): array
    {
        $rows = array_map(function (array $o): array { return $this->row($o); }, $overrides);
        return VariantInventory::staffView(['rows' => $rows, 'mrc' => self::MRC])['groups'][0]['rows'];
    }

    // ---- МРЦ в списках товаров ----

    public function testListGetsMrcOnlyForStaffAndInOneQuery(): void
    {
        $this->seed(11, [$this->row()], self::MRC);
        $this->seed(12, [$this->row()], null);
        $products = static function (): array {
            return [1 => (object) ['id' => 1, 'variant' => (object) ['id' => 11]], 2 => (object) ['id' => 2, 'variant' => (object) ['id' => 12]],
                3 => (object) ['id' => 3, 'variant' => false], 4 => (object) ['id' => 4]];
        };
        $on = [Contract::SETTINGS_STAFF_BLOCK_FIELD => 1];
        $list = (new \Okay\Modules\Format\CoreSync\Extenders\StaffListExtender($this->block($on)))->attach($products(), 'staff');
        self::assertCount(1, $this->queries);
        self::assertSame("МРЦ 1\u{00A0}990\u{00A0}₽, technosouz.ru", $list[1]->coresync_staff_mrc);
        foreach ([2, 3, 4] as $id) {
            self::assertFalse(isset($list[$id]->coresync_staff_mrc));
        }

        $this->queries = [];
        foreach ([[$on, null], [$on, 'nopr'], [$on, 'gone'], [$on, 'blank'], [[], 'staff']] as [$config, $session]) {
            $extender = new \Okay\Modules\Format\CoreSync\Extenders\StaffListExtender($this->block($config));
            self::assertEquals($products(), $extender->attach($products(), $session));
        }
        self::assertSame([], $this->queries);
        self::assertSame([], (new \Okay\Modules\Format\CoreSync\Extenders\StaffListExtender($this->block($on)))->attach([], 'staff'));
    }

    public function testListMrcWithoutSource(): void
    {
        $this->seed(11, [], ['source' => null] + self::MRC);
        $extender = new \Okay\Modules\Format\CoreSync\Extenders\StaffListExtender($this->block([Contract::SETTINGS_STAFF_BLOCK_FIELD => 1]));
        $list = $extender->attach([(object) ['variant' => (object) ['id' => 11]]], 'staff');
        self::assertSame("МРЦ 1\u{00A0}990\u{00A0}₽", $list[0]->coresync_staff_mrc);
    }

    public function testViewGroupsRowsBySupplierInOrderOfAppearance(): void
    {
        $view = VariantInventory::staffView(['rows' => [
            $this->row(['key' => 'a', 'source' => 'one.ru']),
            $this->row(['key' => 'b', 'source' => 'two.ru']),
            $this->row(['key' => 'c', 'source' => 'one.ru', 'supplier_sku' => 'TS-2']),
        ], 'mrc' => null]);

        self::assertSame(['one.ru', 'two.ru'], array_column($view['groups'], 'source'));
        self::assertCount(2, $view['groups'][0]['rows']);
    }

    public function testViewOnlyKeepsHttpOfferLinks(): void
    {
        $view = VariantInventory::staffView(['rows' => [
            $this->row(['key' => 'a', 'offer_url' => 'https://shop.example/p?id=1']),
            $this->row(['key' => 'b', 'offer_url' => 'javascript:alert(1)', 'supplier_sku' => 'TS-2']),
        ], 'mrc' => null]);

        self::assertSame('https://shop.example/p?id=1', $view['groups'][0]['rows'][0]['offer_url']);
        self::assertNull($view['groups'][0]['rows'][1]['offer_url']);
    }

    public function testViewOfNothingIsNull(): void
    {
        self::assertNull(VariantInventory::staffView(null));
        self::assertNull(VariantInventory::staffView(['rows' => [], 'mrc' => null]));
        self::assertNotNull(VariantInventory::staffView(['rows' => [], 'mrc' => self::MRC]));
        self::assertNotNull(VariantInventory::staffView(['rows' => [$this->row()], 'mrc' => null]));
    }

    public function testMrcWithoutSourceOrDateKeepsTheAmount(): void
    {
        $view = VariantInventory::staffView(['rows' => [], 'mrc' => ['amount' => '10.50', 'currency' => 'RUB', 'source' => null, 'calculated_at' => null]]);

        self::assertSame(['amount' => "10,50\u{00A0}₽", 'source' => null, 'calculated_at' => null], $view['mrc']);
        self::assertSame([], $view['groups']);
    }

    // ---- шаблон, модификация темы, права на файлы ----

    public function testTemplateRendersOnlyTheSelectedVariantAndEscapesValues(): void
    {
        $html = $this->render($this->payload());

        self::assertStringContainsString('coresync-staff', $html);
        self::assertSame(2, preg_match_all('~<div[^>]+data-coresync-staff-variant="~', $html));
        self::assertMatchesRegularExpression('~data-coresync-staff-variant="12"[^>]*>~', $html);
        self::assertMatchesRegularExpression('~data-coresync-staff-variant="11"[^>]*hidden[^>]*>|hidden[^>]*data-coresync-staff-variant="11"~', $html);
        self::assertStringNotContainsString('data-coresync-staff-variant="12" hidden', $html);
        self::assertStringContainsString("1\u{00A0}990\u{00A0}₽", $html);
        self::assertStringContainsString('technosouz.ru', $html);
        self::assertStringContainsString('16.12.2026 07:05', $html);
        self::assertStringContainsString('Данных из b2bCRM нет', $html);
        self::assertStringContainsString('&lt;i&gt;', $html);
        self::assertStringNotContainsString('<i>', $html);
        self::assertStringContainsString('href="https://shop.example/p?id=1"', $html);
        self::assertStringContainsString('rel="noopener noreferrer nofollow"', $html);
        self::assertSame(1, substr_count($html, '<style'));
        self::assertSame(1, substr_count($html, '<script'));
    }

    public function testTemplateKeepsRealZeroAndShowsDashForMissing(): void
    {
        $html = $this->render($this->payload());

        self::assertMatchesRegularExpression('~coresync-staff__qty[^>]*>\s*0\s*<~', $html);
        self::assertStringContainsString('—', $html);
    }

    public function testTemplateIsEmptyWithoutPayload(): void
    {
        self::assertSame('', trim($this->render(null)));
        self::assertSame('', $this->render(false));
    }

    public function testModuleJsonPlacesTheBlockWhereTheOldSupplierBlockSits(): void
    {
        $module = json_decode((string) file_get_contents($this->moduleDir() . '/Init/module.json'), true);
        $found = null;
        foreach ($module['modifications']['front'] as $mod) {
            foreach ($mod['changes'] as $change) {
                if (($change['appendAfter'] ?? null) === 'product_staff_block.tpl') {
                    $found = [$mod['file'], $change];
                }
            }
        }
        self::assertNotNull($found);
        self::assertSame('product.tpl', $found[0]);
        self::assertSame('<div class="d-flex flex-wrap align-items-center details_boxed__price_amount', $found[1]['find']);
        self::assertFileExists($this->moduleDir() . '/design/html/product_staff_block.tpl');
    }

    public function testTemplateFileHasNoWhitespaceOutsideItsIf(): void
    {
        $source = (string) file_get_contents($this->moduleDir() . '/design/html/product_staff_block.tpl');
        self::assertMatchesRegularExpression('~\A\{coresync_staff_block var=coresync_staff\}\{if \$coresync_staff\}~', $source);
        self::assertMatchesRegularExpression('~\{/if\}\z~', $source, 'no trailing newline: the disabled block must add no bytes');
    }

    public function testPluginIsRegisteredAndWiredInServices(): void
    {
        $plugins = require $this->moduleDir() . '/Init/SmartyPlugins.php';
        $services = require $this->moduleDir() . '/Init/services.php';
        $classes = array_column($plugins, 'class');
        self::assertContains(\Okay\Modules\Format\CoreSync\Plugins\AssignStaffBlock::class, $classes);
        foreach ([StaffBlock::class, StaffAccess::class, \Okay\Modules\Format\CoreSync\Plugins\AssignStaffBlock::class] as $class) {
            self::assertArrayHasKey($class, $plugins + $services, $class);
        }
        $reflection = new \ReflectionClass(\Okay\Modules\Format\CoreSync\Plugins\AssignStaffBlock::class);
        self::assertSame('coresync_staff_block', $reflection->getDefaultProperties()['tag']);
    }

    /** Тема artaz содержит место вставки дважды (основная колонка и боковая): блок остаётся в первом. */
    public function testBlockIsShownOncePerProductWhenTheThemeHasSeveralPlaces(): void
    {
        $this->seed(11, [$this->row()], self::MRC);
        $_SESSION['admin'] = 'staff';
        $product = (object) ['id' => 5, 'variants' => [(object) ['id' => 11, 'name' => 'Малый', 'sku' => 'A']]];
        $current = $product;
        $design = $this->createMock(\Okay\Core\Design::class);
        $design->method('getVar')->willReturnCallback(static function () use (&$current) {
            return $current;
        });
        $plugin = new \Okay\Modules\Format\CoreSync\Plugins\AssignStaffBlock(
            $design,
            $this->block([Contract::SETTINGS_STAFF_BLOCK_FIELD => 1])
        );
        $smarty = new \Smarty();
        $dir = sys_get_temp_dir() . '/coresync_staff_' . uniqid('', true);
        mkdir($dir, 0775, true);
        $smarty->setCompileDir($dir);
        $smarty->registerPlugin('function', 'coresync_staff_block', [$plugin, 'run']);
        $file = 'file:' . $this->moduleDir() . '/design/html/product_staff_block.tpl';
        try {
            $first = $smarty->fetch($file);
            $second = $smarty->fetch($file);
            $queries = count($this->queries);
            $current = (object) ['id' => 6, 'variants' => [(object) ['id' => 11, 'name' => 'Малый', 'sku' => 'A']]];
            $other = $smarty->fetch($file);
        } finally {
            unset($_SESSION['admin']);
            exec('rm -rf ' . escapeshellarg($dir));
        }

        self::assertSame(1, substr_count($first, 'data-coresync-staff>'));
        self::assertSame('', $second, 'the second place adds no bytes');
        self::assertSame(1, $queries, 'the second place asks the store nothing');
        self::assertSame(1, substr_count($other, 'data-coresync-staff>'), 'another product has its own block');
    }

    public function testAdminInventoryCardIsNotAffected(): void
    {
        $groups = VariantInventory::displayGroups([$this->row()]);
        self::assertSame('16.12.2026 04:05', $groups[0]['rows'][0]['observed_label']);
    }

    // ---- помощники ----

    private function payload(): array
    {
        $full = VariantInventory::staffView(['rows' => [
            $this->row(['key' => 'a', 'quantity' => 0, 'offer_url' => 'https://shop.example/p?id=1', 'source' => 'Sup <i>one</i>']),
            $this->row(['key' => 'b', 'quantity' => null, 'purchase' => null, 'observed_at' => null, 'warehouse' => null]),
        ], 'mrc' => self::MRC]);

        return [
            'selected' => 12,
            'many' => true,
            'variants' => [
                ['id' => 11, 'label' => 'Малый', 'view' => null],
                ['id' => 12, 'label' => 'Большой', 'view' => $full],
            ],
        ];
    }

    private function render($payload): string
    {
        $smarty = new \Smarty();
        $dir = sys_get_temp_dir() . '/coresync_staff_' . uniqid('', true);
        mkdir($dir, 0775, true);
        $smarty->setCompileDir($dir);
        $smarty->registerPlugin('function', 'coresync_staff_block', static function ($params, $template) use ($payload) {
            $template->assign($params['var'], $payload);
        });
        try {
            return $smarty->fetch('file:' . $this->moduleDir() . '/design/html/product_staff_block.tpl');
        } finally {
            exec('rm -rf ' . escapeshellarg($dir));
        }
    }

    private function row(array $override = []): array
    {
        return $override + ['key' => 'supplier:1:1', 'source' => 'technosouz.ru', 'warehouse' => 'Склад А', 'quantity' => 7,
            'observed_at' => '2026-12-16T04:05:06Z', 'core_path' => '/catalog/products/1/edit?tab=variants&variant=2',
            'supplier_sku' => 'TS-1', 'offer_url' => null, 'purchase' => ['amount' => '1234.50', 'currency' => 'RUB']];
    }

    private function manager(string $login, ?string $permissions): object
    {
        $manager = (object) ['login' => $login, 'permissions' => $permissions];
        // Как ManagersEntity::get(): NULL даёт все права, пустая строка даёт [''].
        (new Managers())->setManagerPermissions($manager);

        return $manager;
    }

    private function access(): StaffAccess
    {
        $entity = $this->createMock(ManagersEntity::class);
        $entity->method('get')->willReturnCallback(function ($login) {
            $this->managerLookups[] = $login;

            return $this->managers[$login] ?? null;
        });
        $factory = $this->createMock(EntityFactory::class);
        $factory->method('get')->with(ManagersEntity::class)->willReturn($entity);

        return new StaffAccess($factory, new Managers());
    }

    private function block($config, bool $ready = true): StaffBlock
    {
        $settings = $this->createMock(Settings::class);
        $settings->method('get')->willReturnCallback(static function (string $key) use ($config, $ready) {
            if ($key === Contract::SETTINGS_KEY) {
                return $config;
            }

            return $key === VariantInventoryStore::READY ? ($ready ? '1' : null) : null;
        });

        return new StaffBlock($settings, $this->store(), $this->access());
    }

    private function seed(int $id, array $rows, ?array $mrc): void
    {
        $this->store()->replace($id, VariantInventoryStore::scope((array) []), $rows, $mrc);
        $this->queries = [];
    }

    private function store(): VariantInventoryStore
    {
        $db = $this->createMock(Database::class);
        $db->method('query')->willReturnCallback(function ($query) {
            $this->queries[] = $query->getStatement();
            if (strpos($query->getStatement(), 'INSERT INTO') === 0) {
                $this->stored[$query->getBindValues()['variant_id']] = $query->getBindValues()['payload'];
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

    private function moduleDir(): string
    {
        return dirname(__DIR__, 4) . '/Okay/Modules/Format/CoreSync';
    }

    /** @dataProvider moneyLabels */
    public function testMoneyIsReadableAndExact(string $amount, string $currency, string $expected): void
    {
        $view = VariantInventory::staffView(['rows' => [], 'mrc' => ['amount' => $amount, 'currency' => $currency, 'source' => null, 'calculated_at' => null]]);
        self::assertSame(str_replace('_', "\u{00A0}", $expected), $view['mrc']['amount']);
    }

    public static function moneyLabels(): array
    {
        return [
            ['486000.00', 'RUB', '486_000_₽'], ['1234567.5', 'RUB', '1_234_567,50_₽'], ['999', 'RUB', '999_₽'],
            ['35504.10', 'RUB', '35_504,10_₽'], ['1.12345', 'USD', '1,12345_USD'], ['12345678901234567890.01', 'RUB', '12_345_678_901_234_567_890,01_₽'],
        ];
    }
}
