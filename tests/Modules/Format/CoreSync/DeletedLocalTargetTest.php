<?php

namespace Tests\Modules\Format\CoreSync;

use Okay\Core\Database;
use Okay\Core\Languages;
use Okay\Core\QueryFactory;
use Okay\Core\QueryFactory\SqlQuery;
use Okay\Core\Settings;
use Okay\Modules\Format\CoreSync\Core\Apply\ApplyStats;
use Okay\Modules\Format\CoreSync\Core\Contract;
use Okay\Modules\Format\CoreSync\Core\Exceptions\ManifestException;
use Okay\Modules\Format\CoreSync\Core\Preview\PreviewFileCheckpoints;
use Okay\Modules\Format\CoreSync\Core\VariantInventoryStore;
use PHPUnit\Framework\TestCase;
use Tests\Modules\Format\CoreSync\Support\BuildsNativeFullHarness;

require_once __DIR__ . '/Support/BuildsNativeFullHarness.php';

/**
 * Оператор удалил карточку или вариант в админке сайта, а ядро продолжает их присылать
 * (t-ind.ru, 17.12.2026: один удалённый товар останавливал весь обмен). Удалённое пропускается
 * с записью в отчёт и не создаётся заново, остальное применяется. Связь на существующую строку
 * ЧУЖОГО товара по-прежнему останавливает обмен до первой записи.
 */
final class DeletedLocalTargetTest extends TestCase
{
    use BuildsNativeFullHarness;

    private const FIRST = '901';
    private const SECOND = '902';

    /** @var array<int, array<string, mixed>> */
    private $packages = [];
    /** @var callable|null правка строк снимка перед упаковкой */
    private $tweak;
    /** @var PreviewFileCheckpoints|null общие чекпоинты: второй проход возобновляет первый */
    private $checkpoints;

    protected function tearDown(): void
    {
        foreach ($this->packages as $package) {
            $this->removeNativePackage($package);
        }
        $this->packages = [];
        parent::tearDown();
    }

    /** @dataProvider modes */
    public function testDeletedProductIsSkippedAndTheRestIsApplied(string $mode): void
    {
        $env = $this->linkedEnv();
        $product = $this->localId($env, 'product', self::FIRST);
        unset($env->prod->rows[$product], $env->var->rows[$this->localId($env, 'variant', self::FIRST)]);

        [$status, $stats] = $this->sync($env, $mode, 5);

        self::assertSame(Contract::STATUS_APPLIED, $status);
        self::assertSame(0, $stats->errors);
        self::assertSame(
            ['products' => 1, 'variants' => 0, 'samples' => [['type' => 'product', 'external_id' => self::FIRST]]],
            $stats->toArray()['skipped_deleted_local']
        );
        self::assertCount(1, $env->prod->rows, 'удалённая карточка не создана заново');
        self::assertCount(1, $env->var->rows);
        self::assertSame(5, $env->var->rows[$this->localId($env, 'variant', self::SECOND)]['stock'], 'соседний товар обновлён');
        self::assertSame($product, $this->localId($env, 'product', self::FIRST), 'связь не переписана');
    }

    /** @dataProvider modes */
    public function testDeletedVariantOfExistingProductIsSkipped(string $mode): void
    {
        $env = $this->linkedEnv();
        unset($env->var->rows[$this->localId($env, 'variant', self::FIRST)]);

        [$status, $stats] = $this->sync($env, $mode, 5);

        self::assertSame(Contract::STATUS_APPLIED, $status);
        self::assertSame(0, $stats->errors);
        self::assertSame(
            ['products' => 0, 'variants' => 1, 'samples' => [['type' => 'variant', 'external_id' => self::FIRST]]],
            $stats->toArray()['skipped_deleted_local']
        );
        self::assertCount(2, $env->prod->rows);
        self::assertCount(1, $env->var->rows, 'удалённый вариант не создан заново');
        self::assertSame(5, $env->var->rows[$this->localId($env, 'variant', self::SECOND)]['stock']);
    }

    /** @dataProvider modes */
    public function testMappingToVariantOfAnotherExistingProductStillStopsBeforeAnyWrite(string $mode): void
    {
        $env = $this->linkedEnv();
        $env->var->rows[$this->localId($env, 'variant', self::FIRST)]['product_id'] = $this->localId($env, 'product', self::SECOND);
        $this->assertForeignStops($env, $mode);
    }

    /** @dataProvider modes */
    public function testForeignVariantStopsEvenWhenTheMappedProductIsDeleted(string $mode): void
    {
        $env = $this->linkedEnv();
        $product = $this->localId($env, 'product', self::FIRST);
        $env->var->rows[$this->localId($env, 'variant', self::FIRST)]['product_id'] = $this->localId($env, 'product', self::SECOND);
        unset($env->prod->rows[$product]);
        $this->assertForeignStops($env, $mode);
    }

    /** Прогон прервали после файла товаров: возобновление сверяет хеши карты, у пропущенного он старый. */
    public function testResumedFullDoesNotStopOnDeletedProduct(): void
    {
        $env = $this->linkedEnv();
        $product = $this->localId($env, 'product', self::FIRST);
        unset($env->prod->rows[$product], $env->var->rows[$this->localId($env, 'variant', self::FIRST)]);
        $this->checkpoints = new PreviewFileCheckpoints();

        self::assertSame(Contract::STATUS_APPLIED, $this->sync($env, 'full', 5)[0]);
        // held, а не applied: при возобновлении файл товаров не читается, и фаза пропавших видит снимок
        // пустым. Так же возобновляется прогон без единого удалённого товара.
        self::assertSame(Contract::STATUS_HELD, $this->sync($env, 'full', 5)[0]);
        self::assertCount(1, $env->prod->rows);
    }

    /** Проверка хеша при возобновлении для живого товара сохранена. */
    public function testResumedFullStillStopsOnChangedHashOfLiveProduct(): void
    {
        $env = $this->linkedEnv();
        $this->checkpoints = new PreviewFileCheckpoints();
        self::assertSame(Contract::STATUS_APPLIED, $this->sync($env, 'full', 5)[0]);
        foreach ($env->map->rows as $key => $row) {
            if ($row['entity_type'] === 'product' && (string) $row['external_id'] === self::FIRST) {
                $env->map->rows[$key]['applied_hash'] = str_repeat('0', 64);
            }
        }

        $this->expectException(ManifestException::class);
        $this->expectExceptionMessage('resumed product policy digest mismatch');
        $this->sync($env, 'full', 5);
    }

    /**
     * У варианта 901 удержана цена, рядом вариант 911. Удалён один из них: второй обновляется.
     *
     * @dataProvider holdCases
     */
    public function testDeletedVariantNextToPriceHoldIsSkipped(string $mode, string $deleted, string $live): void
    {
        $sibling = static function (array $rows): array {
            $variant = $rows[0]['data']['variants'][0];
            $variant['external_id'] = $variant['source_identity']['id'] = '911';
            $variant['sku'] = 'SKU-911';
            $variant['inventory']['rows'][0]['key'] = 'offer:911';
            $rows[0]['data']['variants'][] = $variant;

            return $rows;
        };
        $this->tweak = $sibling;
        $env = $this->linkedEnv(3);
        $product = $this->localId($env, 'product', self::FIRST);
        $first = $this->localId($env, 'variant', self::FIRST);
        $second = $this->localId($env, 'variant', '911');
        $this->tweak = static function (array $rows) use ($sibling, $product, $first, $second): array {
            $rows = $sibling($rows);
            $rows[0]['data']['source_identity']['id'] = (string) $product;
            $rows[0]['data']['variants'][0]['source_identity']['id'] = (string) $first;
            $rows[0]['data']['variants'][1]['source_identity']['id'] = (string) $second;
            $rows[0]['data']['variants'][0]['price'] = null;
            $rows[0]['data']['variants'][0]['price_action'] = Contract::FULL_VARIANT_PRICE_HOLD;

            return $rows;
        };
        unset($env->var->rows[$this->localId($env, 'variant', $deleted)]);

        [$status, $stats] = $this->sync($env, $mode, 5);

        self::assertSame(Contract::STATUS_APPLIED, $status);
        self::assertSame(0, $stats->errors);
        self::assertSame(1, $stats->toArray()['skipped_deleted_local']['variants']);
        self::assertCount(2, $env->var->rows);
        self::assertSame(5, $env->var->rows[$this->localId($env, 'variant', $live)]['stock']);
    }

    /** @return array<string, array{0:string,1:string,2:string}> */
    public function holdCases(): array
    {
        return [
            'price_stock, удалён сосед'      => ['price_stock', '911', self::FIRST],
            'price_stock, удалён удержанный' => ['price_stock', self::FIRST, '911'],
            'full, удалён сосед'             => ['full', '911', self::FIRST],
            'full, удалён удержанный'        => ['full', self::FIRST, '911'],
        ];
    }

    /**
     * Одна связь мертва, вторая ведёт на живой чужой товар: обмен стоит, есть inventory или нет.
     *
     * @dataProvider foreignCases
     */
    public function testDeadLinkDoesNotHideForeignOne(string $mode, bool $inventory, string $case): void
    {
        if (!$inventory) {
            $this->tweak = static function (array $rows): array {
                foreach ($rows as &$row) {
                    unset($row['data']['variants'][0]['inventory']);
                }

                return $rows;
            };
        }
        $env = $this->linkedEnv();
        $products = [$this->localId($env, 'product', self::FIRST), $this->localId($env, 'product', self::SECOND)];
        $variants = [$this->localId($env, 'variant', self::FIRST), $this->localId($env, 'variant', self::SECOND)];
        unset($env->prod->rows[$products[0]]);
        if ($case === 'вариант перенесён в чужую карточку') {
            $env->var->rows[$variants[0]]['product_id'] = $products[1];
        } else {
            unset($env->var->rows[$variants[0]]);
            $type = $case === 'связь товара на чужой товар' ? 'product' : 'variant';
            foreach ($env->map->rows as $key => $row) {
                if ($row['entity_type'] === $type && (string) $row['external_id'] === self::FIRST) {
                    $env->map->rows[$key]['local_id'] = $type === 'product' ? $products[1] : $variants[1];
                }
            }
        }
        $this->assertForeignStops($env, $mode);
    }

    /** @return iterable<string, array{0:string,1:bool,2:string}> */
    public function foreignCases(): iterable
    {
        foreach (['price_stock', 'full'] as $mode) {
            foreach ([true, false] as $inventory) {
                foreach (['вариант перенесён в чужую карточку', 'связь товара на чужой товар', 'связь варианта на чужой вариант'] as $case) {
                    yield $mode . ($inventory ? ', inventory, ' : ', без inventory, ') . $case => [$mode, $inventory, $case];
                }
            }
        }
    }

    /**
     * Карточку удалили мимо админки, вариант остался без товара: чужого владельца нет, пропускаем
     * и остаток не обнуляем.
     *
     * @dataProvider modes
     */
    public function testOrphanVariantOfDeletedProductIsLeftAlone(string $mode): void
    {
        $env = $this->linkedEnv();
        $variant = $this->localId($env, 'variant', self::FIRST);
        unset($env->prod->rows[$this->localId($env, 'product', self::FIRST)]);

        [$status, $stats] = $this->sync($env, $mode, 5);

        self::assertSame(Contract::STATUS_APPLIED, $status);
        self::assertSame(0, $stats->stockZeroed);
        self::assertSame(1, $env->var->rows[$variant]['stock']);
    }

    public function testReportHasNoBlockWhenNothingIsDeleted(): void
    {
        $env = $this->linkedEnv();
        [$status, $stats] = $this->sync($env, 'price_stock', 5);

        self::assertSame(Contract::STATUS_APPLIED, $status);
        self::assertArrayNotHasKey('skipped_deleted_local', $stats->toArray());
        self::assertSame(2, $stats->updated);
    }

    public function testSamplesAreCapped(): void
    {
        $stats = new ApplyStats();
        for ($i = 0; $i < 25; $i++) {
            $stats->recordDeletedLocalTarget(Contract::ENTITY_PRODUCT, (string) $i);
        }
        self::assertSame(25, $stats->toArray()['skipped_deleted_local']['products']);
        self::assertCount(20, $stats->toArray()['skipped_deleted_local']['samples']);
    }

    /** @return array<string, array{0:string}> */
    public function modes(): array
    {
        return ['price_stock' => ['price_stock'], 'full' => ['full']];
    }

    private function assertForeignStops(object $env, string $mode): void
    {
        $products = $env->prod->rows;
        $variants = $env->var->rows;
        try {
            $this->sync($env, $mode, 5);
            self::fail('связь на чужой товар обязана останавливать обмен');
        } catch (ManifestException $e) {
            self::assertStringContainsString('belongs to another product: ' . self::FIRST, $e->getMessage());
        }
        self::assertSame($products, $env->prod->rows);
        self::assertSame($variants, $env->var->rows);
    }

    private function localId(object $env, string $type, string $external): int
    {
        foreach ($env->map->rows as $row) {
            if ($row['entity_type'] === $type && (string) $row['external_id'] === $external) {
                return (int) $row['local_id'];
            }
        }
        self::fail('нет связи ' . $type . ' ' . $external);
    }

    /** Два товара, созданных полным проходом, со складскими строками. */
    private function linkedEnv(int $variants = 2): object
    {
        $fixture = $this->fixture();
        $languages = $this->createMock(Languages::class);
        $languages->method('getAllLanguages')->willReturn(array_map(static function ($language) {
            return (object) $language;
        }, $fixture['satellite_languages']));
        $languages->method('getLangId')->willReturn(91);
        $env = $this->buildEnv(['UAH' => 7], $languages);

        $stored = [];
        $db = $this->createMock(Database::class);
        $db->method('query')->willReturnCallback(static function ($query) use (&$stored) {
            $binds = $query->getBindValues();
            if (strpos($query->getStatement(), 'INSERT INTO') === 0) {
                $stored[$binds['variant_id']] = $binds['payload'];
            }

            return true;
        });
        $db->method('results')->willReturnCallback(static function () use (&$stored) {
            $rows = [];
            foreach ($stored as $id => $payload) {
                $rows[] = (object) ['variant_id' => $id, 'payload' => $payload];
            }

            return $rows;
        });
        $queries = $this->createMock(QueryFactory::class);
        $queries->method('newSqlQuery')->willReturnCallback(static function () {
            return new SqlQuery();
        });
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
        foreach (['variantInventoryStore' => new VariantInventoryStore($db, $queries), 'settings' => $settings] as $name => $value) {
            $property = new \ReflectionProperty($env->applier, $name);
            $property->setAccessible(true);
            $property->setValue($env->applier, $value);
        }

        [$status, $stats] = $this->sync($env, 'full', 1);
        self::assertSame(Contract::STATUS_APPLIED, $status);
        self::assertSame(0, $stats->errors);
        self::assertCount(2, $env->prod->rows);
        self::assertCount($variants, $env->var->rows);

        return $env;
    }

    /** @return array{0:string,1:ApplyStats} */
    private function sync(object $env, string $mode, int $stock): array
    {
        $rows = [];
        foreach ([self::FIRST, self::SECOND] as $external) {
            $row = $this->fixture()['product_row'];
            $row['external_id'] = $external;
            $row['data']['documents'] = [];
            $row['data']['feature_values'] = [];
            $row['data']['slug'] = 'product-' . $external;
            $row['data']['source_identity']['id'] = $external;
            $row['data']['variants'] = [array_replace($row['data']['variants'][0], [
                'external_id' => $external,
                'sku' => 'SKU-' . $external,
                'stock' => $stock,
                'inventory' => ['action' => 'replace', 'rows' => [[
                    'key' => 'offer:' . $external, 'source' => 'Supplier', 'warehouse' => null,
                    'quantity' => $stock, 'observed_at' => null, 'core_path' => null,
                ]]],
            ])];
            $row['data']['variants'][0]['source_identity']['id'] = $external;
            $rows[] = $row;
        }
        if ($this->tweak !== null) {
            $rows = ($this->tweak)($rows);
        }
        $package = $this->nativeFull([], $rows);
        $package[0]['counts']['variants'] = array_sum(array_map(static function (array $row): int {
            return count($row['data']['variants']);
        }, $rows));
        $package[0]['sync_mode'] = $mode;
        $this->packages[] = $package;
        if ($this->checkpoints !== null) {
            $stats = new ApplyStats();

            return [$env->applier->apply($package[0], $package[1], $this->checkpoints, static function () {
                return false;
            }, $stats), $stats];
        }

        return $this->runNativeFull($env->applier, $package);
    }

    /** @return array<string, mixed> */
    private function fixture(): array
    {
        return json_decode((string) file_get_contents((string) getenv('SATELLITE_I18N_CONTRACT')), true);
    }
}
