<?php

declare(strict_types=1);

namespace Tests\Modules\Format\CoreSync;

use Aura\Sql\ExtendedPdo;
use Okay\Core\Config;
use Okay\Core\Database;
use Okay\Core\Languages;
use Okay\Core\QueryFactory;
use Okay\Core\QueryFactory\Select;
use Okay\Modules\Format\CoreSync\Core\Apply\Applier;
use Okay\Modules\Format\CoreSync\Core\Apply\ApplyStats;
use Okay\Modules\Format\CoreSync\Core\Apply\EntityWindowReader;
use Okay\Modules\Format\CoreSync\Core\Apply\FeatureLinkAdoptionTransaction;
use Okay\Modules\Format\CoreSync\Core\Apply\MapGateway;
use Okay\Modules\Format\CoreSync\Core\Apply\V5AdoptionPlan;
use Okay\Modules\Format\CoreSync\Core\Contract;
use Okay\Modules\Format\CoreSync\Core\Exceptions\CoreSyncException;
use Okay\Modules\Format\CoreSync\Core\Exceptions\ManifestException;
use PHPUnit\Framework\TestCase;
use Tests\Modules\Format\CoreSync\Support\LocalizedFeatureValuesStub;
use Tests\Modules\Format\CoreSync\Support\MapEntityStub;
use Tests\Modules\Format\CoreSync\Support\ReadCountingEntity;

require_once __DIR__ . '/Support/ApplierStubs.php';
require_once __DIR__ . '/Support/LocalizedFeatureValuesStub.php';
require_once __DIR__ . '/Support/ReadCountingEntity.php';

/**
 * Кеш чтений одного apply(): чтение пачкой обязано отдавать те же строки, что и чтение по одной,
 * запись обязана быть видна сразу, а проверка после записи обязана идти в базу.
 */
final class MapReadCacheTest extends TestCase
{
    /** @var MapEntityStub */
    private $rows;
    /** @var ReadCountingEntity */
    private $map;
    /** @var LocalizedFeatureValuesStub */
    private $valueRows;
    /** @var ReadCountingEntity */
    private $values;
    /** @var object */
    private $language;
    /** @var MapGateway */
    private $gateway;

    protected function setUp(): void
    {
        $this->rows = new MapEntityStub();
        $this->map = new ReadCountingEntity($this->rows);
        $state = $this->language = (object) ['id' => 1];
        $this->valueRows = new LocalizedFeatureValuesStub(static function () use ($state): int {
            return $state->id;
        });
        $this->values = new ReadCountingEntity($this->valueRows);
        $languages = $this->createMock(Languages::class);
        $languages->method('getLangId')->willReturnCallback(static function () use ($state): int {
            return $state->id;
        });
        $this->gateway = new MapGateway($this->map);
        $this->gateway->enableReadCache($languages);
    }

    public function testMapRowsOfOneTypeAreReadByOneQueryAndCarryTheirData(): void
    {
        for ($i = 1; $i <= 40; $i++) {
            $this->seedMap(Contract::ENTITY_FEATURE_VALUE, '7:' . $i, 100 + $i, 'hash-' . $i);
        }

        for ($i = 1; $i <= 40; $i++) {
            $row = $this->gateway->find(Contract::ENTITY_FEATURE_VALUE, '7:' . $i);
            self::assertSame(100 + $i, (int) $row->local_id);
            self::assertSame('hash-' . $i, $row->applied_hash);
            self::assertSame(['7:' . $i], array_column(
                $this->gateway->findByLocalId(Contract::ENTITY_FEATURE_VALUE, 100 + $i), 'external_id'
            ));
        }
        self::assertNull($this->gateway->find(Contract::ENTITY_FEATURE_VALUE, '7:41'));
        self::assertSame([], $this->gateway->findByLocalId(Contract::ENTITY_FEATURE_VALUE, 999));
        self::assertSame(1, $this->map->total());
    }

    public function testCacheIsOffUntilEnabledAndAfterDisable(): void
    {
        $this->seedMap(Contract::ENTITY_PRODUCT, '1', 10, 'old');
        self::assertSame('old', $this->gateway->find(Contract::ENTITY_PRODUCT, '1')->applied_hash);
        $this->rows->rows[1]['applied_hash'] = 'outside';
        self::assertSame('old', $this->gateway->find(Contract::ENTITY_PRODUCT, '1')->applied_hash);

        $this->gateway->disableReadCache();
        self::assertSame('outside', $this->gateway->find(Contract::ENTITY_PRODUCT, '1')->applied_hash);

        $plain = new MapGateway($this->map);
        self::assertSame('outside', $plain->find(Contract::ENTITY_PRODUCT, '1')->applied_hash);
        $this->rows->rows[1]['applied_hash'] = 'again';
        self::assertSame('again', $plain->find(Contract::ENTITY_PRODUCT, '1')->applied_hash);
    }

    public function testLinkLedgerIsNeverCached(): void
    {
        $this->seedMap(Contract::ENTITY_FEATURE_LINK, 'p1:v2', 2, 'pending');
        self::assertSame('pending', $this->gateway->find(Contract::ENTITY_FEATURE_LINK, 'p1:v2')->applied_hash);
        $this->rows->rows[1]['applied_hash'] = 'owned';
        self::assertSame('owned', $this->gateway->find(Contract::ENTITY_FEATURE_LINK, 'p1:v2')->applied_hash);
    }

    /** Колонка external_id сравнивается без регистра: отличие только регистром решает база. */
    public function testKeyThatDiffersOnlyByCaseIsDecidedByTheDatabase(): void
    {
        $this->seedMap(Contract::ENTITY_BRAND, 'Brand-A', 5, 'h');
        self::assertSame(5, (int) $this->gateway->find(Contract::ENTITY_BRAND, 'Brand-A')->local_id);
        $this->map->reset();
        $this->gateway->find(Contract::ENTITY_BRAND, 'brand-a');
        self::assertSame(1, $this->map->total(), 'case variant must reach the database');

        // Ключ вне сравнимого набора символов: отсутствие тоже подтверждает база.
        $this->map->reset();
        $this->gateway->find(Contract::ENTITY_BRAND, 'бренд');
        self::assertSame(1, $this->map->total());
    }

    /**
     * База находит строку и по ключу в другом регистре: запись меняет её, а не ключ из вызова.
     *
     * @dataProvider writesByAnotherCase
     */
    public function testWriteFoundByAnotherCaseRefreshesTheStoredRow(callable $write, string $field, $expected): void
    {
        $this->seedMap(Contract::ENTITY_PRODUCT, 'Item-A', 10, null);
        $this->rows->foldCase = true;
        self::assertSame(10, (int) $this->gateway->find(Contract::ENTITY_PRODUCT, 'Item-A')->local_id);
        try {
            $write($this->gateway, $this->gateway->find(Contract::ENTITY_PRODUCT, 'item-a'));
        } catch (CoreSyncException $e) {
            // Проверка после записи требует точный ключ; строка в базе к этому моменту уже изменена.
            self::assertStringContainsString('checkpoint readback mismatch', $e->getMessage());
        }
        self::assertSame($expected, $this->rows->rows[1][$field]);
        self::assertSame($expected, $this->gateway->find(Contract::ENTITY_PRODUCT, 'Item-A')->$field);
        self::assertSame($expected, $this->gateway->find(Contract::ENTITY_PRODUCT, 'item-a')->$field);
    }

    public function writesByAnotherCase(): array
    {
        return [
            'recordBind' => [static function (MapGateway $map): void { $map->recordBind(Contract::ENTITY_PRODUCT, 'item-a', 12); }, 'local_id', 12],
            'updateImageState' => [static function (MapGateway $map): void { $map->updateImageState('item-a', 'done'); }, 'image_state', 'done'],
            'attachProduct' => [static function (MapGateway $map, $row): void { $map->attachProduct($row, 'item-a', 14, null); }, 'local_id', 14],
            'finalizeProduct' => [static function (MapGateway $map, $row): void { $map->finalizeProduct($row, 'item-a', 13, 'new', null); }, 'local_id', 13],
        ];
    }

    /** Обратный поиск сразу после смены local_id: строку ещё никто не перечитал по ключу. */
    public function testReverseLookupSeesTheNewLocalIdWithoutAKeyRead(): void
    {
        $this->seedMap(Contract::ENTITY_PRODUCT, '1', 10, 'old');
        $row = $this->gateway->find(Contract::ENTITY_PRODUCT, '1');
        $this->gateway->recordUpdate($row, 11, 'new');
        self::assertSame(['1'], array_column($this->gateway->findByLocalId(Contract::ENTITY_PRODUCT, 11), 'external_id'));
        self::assertSame([], $this->gateway->findByLocalId(Contract::ENTITY_PRODUCT, 10));

        $this->gateway->recordUpdate($row, 12, 'new');
        self::assertSame([1 => 12], $this->gateway->allLocalIds(Contract::ENTITY_PRODUCT));
    }

    /** @dataProvider mapWrites */
    public function testEveryMapWriteIsVisibleToTheNextRead(callable $write, ?int $localId, ?string $hash): void
    {
        $this->seedMap(Contract::ENTITY_PRODUCT, '1', 10, 'old');
        $this->seedMap(Contract::ENTITY_PRODUCT, '2', 20, 'other');
        $row = $this->gateway->find(Contract::ENTITY_PRODUCT, '1');
        self::assertCount(1, $this->gateway->findByLocalId(Contract::ENTITY_PRODUCT, 10));

        $write($this->gateway, $row);

        $after = $this->gateway->find(Contract::ENTITY_PRODUCT, '1');
        if ($localId === null) {
            self::assertNull($after);
            self::assertSame([], $this->gateway->findByLocalId(Contract::ENTITY_PRODUCT, 10));

            return;
        }
        self::assertSame($localId, (int) $after->local_id);
        self::assertSame($hash, $after->applied_hash);
        self::assertSame(['1'], array_column($this->gateway->findByLocalId(Contract::ENTITY_PRODUCT, $localId), 'external_id'));
        if ($localId !== 10) {
            self::assertSame([], $this->gateway->findByLocalId(Contract::ENTITY_PRODUCT, 10));
        }
        self::assertSame('other', $this->gateway->find(Contract::ENTITY_PRODUCT, '2')->applied_hash);
    }

    public function mapWrites(): array
    {
        return [
            'recordUpdate' => [static function (MapGateway $map, $row): void { $map->recordUpdate($row, 11, 'new'); }, 11, 'new'],
            'recordUpdateChecked' => [static function (MapGateway $map, $row): void { $map->recordUpdateChecked($row, 11, 'new'); }, 11, 'new'],
            'setHash' => [static function (MapGateway $map, $row): void { $map->setHash($row, 'new'); }, 10, 'new'],
            'recordBind' => [static function (MapGateway $map): void { $map->recordBind(Contract::ENTITY_PRODUCT, '1', 12); }, 12, 'old'],
            'finalizeProduct' => [static function (MapGateway $map, $row): void { $map->finalizeProduct($row, '1', 13, 'new', null); }, 13, 'new'],
            'attachProduct' => [static function (MapGateway $map, $row): void { $map->attachProduct($row, '1', 14, null); }, 14, null],
            'removeChecked' => [static function (MapGateway $map, $row): void { $map->removeChecked($row); }, null, null],
        ];
    }

    /** @dataProvider mapCreates */
    public function testCreatedMapRowReplacesTheCachedAbsence(callable $create, ?int $localId): void
    {
        $this->seedMap(Contract::ENTITY_PRODUCT, '1', 10, 'old');
        self::assertNull($this->gateway->find(Contract::ENTITY_PRODUCT, '3'));
        $create($this->gateway);
        $row = $this->gateway->find(Contract::ENTITY_PRODUCT, '3');
        self::assertNotNull($row);
        self::assertSame($localId, $row->local_id);
        if ($localId !== null) {
            self::assertCount(1, $this->gateway->findByLocalId(Contract::ENTITY_PRODUCT, $localId));
        }
    }

    public function mapCreates(): array
    {
        return [
            'recordCreate' => [static function (MapGateway $map): void { $map->recordCreate(Contract::ENTITY_PRODUCT, '3', 30, 'h'); }, 30],
            'recordCreateChecked' => [static function (MapGateway $map): void { $map->recordCreateChecked(Contract::ENTITY_PRODUCT, '3', 30, 'h'); }, 30],
            'recordBind' => [static function (MapGateway $map): void { $map->recordBind(Contract::ENTITY_PRODUCT, '3', 30); }, 30],
            'reserveProduct' => [static function (MapGateway $map): void { $map->reserveProduct('3'); }, null],
        ];
    }

    public function testImageStateWriteIsVisibleToTheNextRead(): void
    {
        $this->seedMap(Contract::ENTITY_PRODUCT, '1', 10, 'old');
        $this->gateway->find(Contract::ENTITY_PRODUCT, '1');
        $this->gateway->updateImageState('1', Contract::IMAGE_STATE_DONE);
        self::assertSame(Contract::IMAGE_STATE_DONE, $this->gateway->find(Contract::ENTITY_PRODUCT, '1')->image_state);
    }

    /**
     * База приняла запись, но сохранила другое: проверка обязана увидеть строку базы, а не кеш и не
     * только что отправленные значения.
     *
     * @dataProvider readbacks
     */
    public function testReadbackAfterWriteReadsTheDatabase(callable $write): void
    {
        $this->seedMap(Contract::ENTITY_PRODUCT, '1', 10, null);
        $row = $this->gateway->find(Contract::ENTITY_PRODUCT, '1');
        $rows = $this->rows;
        $this->map->onRead = static function () use ($rows): void {
            foreach (array_keys($rows->rows) as $id) {
                $rows->rows[$id]['local_id'] = 777;
            }
        };

        $this->expectException(CoreSyncException::class);
        $this->expectExceptionMessage('readback mismatch');
        $write($this->gateway, $row);
    }

    public function readbacks(): array
    {
        return [
            'recordUpdateChecked' => [static function (MapGateway $map, $row): void { $map->recordUpdateChecked($row, 11, 'new'); }],
            'recordCreateChecked' => [static function (MapGateway $map): void { $map->recordCreateChecked(Contract::ENTITY_PRODUCT, '3', 30, 'h'); }],
            'finalizeProduct' => [static function (MapGateway $map, $row): void { $map->finalizeProduct($row, '1', 13, 'new', null); }],
            'attachProduct' => [static function (MapGateway $map, $row): void { $map->attachProduct($row, '1', 14, null); }],
            'reserveProduct' => [static function (MapGateway $map): void { $map->reserveProduct('3'); }],
        ];
    }

    public function testRollbackDropsEverythingReadBefore(): void
    {
        $this->seedMap(Contract::ENTITY_FEATURE_VALUE, '7:1', 500, 'h');
        $this->valueRows->seed(500, 7, 'a', ['ru' => 'А', 'uk' => 'А']);
        $this->gateway->recordUpdateChecked($this->gateway->find(Contract::ENTITY_FEATURE_VALUE, '7:1'), 501, 'inside');
        self::assertSame('А', $this->gateway->cachedEntityOne($this->values, 500)->value);

        $this->rows->rows[1]['local_id'] = 500; // ROLLBACK
        $this->rows->rows[1]['applied_hash'] = 'h';
        $this->valueRows->labels[500][1] = 'Б';
        $this->gateway->clearLocalIdCache();

        self::assertSame(500, (int) $this->gateway->find(Contract::ENTITY_FEATURE_VALUE, '7:1')->local_id);
        self::assertSame(500, $this->gateway->localId(Contract::ENTITY_FEATURE_VALUE, '7:1'));
        self::assertCount(1, $this->gateway->findByLocalId(Contract::ENTITY_FEATURE_VALUE, 500));
        self::assertSame('Б', $this->gateway->cachedEntityOne($this->values, 500)->value);
    }

    /** Под замком транзакции решение принимается по базе, неудача сбрасывает прочитанное. */
    public function testDirectReadsBypassTheCacheAndFailureClearsIt(): void
    {
        $this->seedMap(Contract::ENTITY_FEATURE_VALUE, '7:1', 500, 'h');
        $this->valueRows->seed(500, 7, 'a', ['ru' => 'А', 'uk' => 'А']);
        $this->gateway->find(Contract::ENTITY_FEATURE_VALUE, '7:1');
        $this->gateway->cachedEntityOne($this->values, 500);
        $this->rows->rows[1]['applied_hash'] = 'locked';
        $this->valueRows->labels[500][1] = 'Б';

        $seen = [];
        $this->gateway->withDirectReads(function () use (&$seen): void {
            $seen = [$this->gateway->find(Contract::ENTITY_FEATURE_VALUE, '7:1')->applied_hash,
                $this->gateway->findByLocalId(Contract::ENTITY_FEATURE_VALUE, 500)[0]->applied_hash,
                $this->gateway->cachedEntityOne($this->values, 500)->value];
        });
        self::assertSame(['locked', 'locked', 'Б'], $seen);
        self::assertSame('h', $this->gateway->find(Contract::ENTITY_FEATURE_VALUE, '7:1')->applied_hash);

        try {
            $this->gateway->withDirectReads(static function (): void { throw new \RuntimeException('rollback'); });
            self::fail('failure must propagate');
        } catch (\RuntimeException $e) {
            self::assertSame('rollback', $e->getMessage());
        }
        self::assertSame('locked', $this->gateway->find(Contract::ENTITY_FEATURE_VALUE, '7:1')->applied_hash);
        self::assertSame('Б', $this->gateway->cachedEntityOne($this->values, 500)->value);
    }

    /** Усыновление связи: карта, изменившаяся до замка, видна решению, хотя тип уже прочитан пачкой. */
    public function testLinkAdoptionDecidesByTheLockedRowsNotByTheCache(): void
    {
        $this->seedMap(Contract::ENTITY_PRODUCT, 'p1', 50, 'h');
        $this->seedMap(Contract::ENTITY_FEATURE, '7', 7, 'h');
        $this->seedMap(Contract::ENTITY_FEATURE_VALUE, '7:1', 500, 'h');
        $this->valueRows->seed(500, 7, 'a', ['ru' => 'А', 'uk' => 'А']);
        $this->valueRows->addProductValue(50, 500);
        self::assertNotNull($this->gateway->find(Contract::ENTITY_FEATURE_VALUE, '7:1'));

        $rows = $this->rows;
        $pdo = $this->createMock(ExtendedPdo::class);
        $pdo->method('fetchPairs')->willReturn(array_fill_keys(['ok_products', 'ok_products_features_values',
            'ok_features_values', 'ok_lang_features_values', 'ok_format__coresync_map'], 'InnoDB'));
        $pdo->method('beginTransaction')->willReturnCallback(static function () use ($rows): bool {
            $rows->rows[3]['local_id'] = 501;

            return true;
        });
        $config = $this->createMock(Config::class);
        $config->method('get')->willReturn('ok_');
        $database = $this->createMock(Database::class);
        $database->method('query')->willReturn(true);
        $queries = $this->createMock(QueryFactory::class);
        $select = $this->createMock(Select::class);
        foreach (['cols', 'from', 'where', 'forUpdate', 'bindValue', 'bindValues'] as $method) {
            $select->method($method)->willReturnSelf();
        }
        $queries->method('newSelect')->willReturn($select);
        $plan = (new \ReflectionClass(V5AdoptionPlan::class))->newInstanceWithoutConstructor();
        $this->set($plan, 'featureLinkAdoptions', ['p1' => [['product_external_id' => 'p1', 'local_product_id' => 50,
            'option_key' => '7:1', 'local_value_id' => 500]]]);
        $applier = (new \ReflectionClass(Applier::class))->newInstanceWithoutConstructor();
        foreach (['schemaMajor' => 5, 'v5AdoptionPlan' => $plan, 'map' => $this->gateway,
            'featuresValuesEntity' => $this->values,
            'featureLinkAdoptionTransaction' => new FeatureLinkAdoptionTransaction($pdo, $database, $queries, $config),
        ] as $name => $value) {
            $this->set($applier, $name, $value);
        }
        $reconcile = new \ReflectionMethod(Applier::class, 'reconcileWithReviewedFeatureLinkAdoptions');
        $reconcile->setAccessible(true);
        try {
            $reconcile->invoke($applier, 'p1', 50, [], new ApplyStats());
            self::fail('drift seen under the lock must stop the adoption');
        } catch (ManifestException $e) {
            self::assertStringContainsString('exact physical proof missing', $e->getMessage());
        }
        self::assertSame(501, (int) $this->gateway->find(Contract::ENTITY_FEATURE_VALUE, '7:1')->local_id);
    }

    public function testFeatureValuesAreReadInBatchesPerLanguage(): void
    {
        $ids = range(1, 1200);
        foreach ($ids as $id) {
            $this->valueRows->seed($id, 7, 't' . $id, ['ru' => 'ru' . $id, 'uk' => 'uk' . $id]);
        }
        foreach ([1 => 'ru', 2 => 'uk'] as $languageId => $prefix) {
            $this->language->id = $languageId;
            $this->values->reset();
            $this->gateway->prefetchEntityRows($this->values, array_merge($ids, [5000]));
            foreach ($ids as $id) {
                self::assertSame($prefix . $id, $this->gateway->cachedEntityOne($this->values, $id)->value);
            }
            self::assertFalse($this->gateway->cachedEntityOne($this->values, 5000));
            self::assertSame([], $this->gateway->cachedEntityRows($this->values, 5000));
            self::assertSame(3, $this->values->total());
        }
        $this->language->id = 1;
        self::assertSame('ru7', $this->gateway->cachedEntityOne($this->values, 7)->value);
    }

    public function testValueWriteIsVisibleInEveryLanguageAndItsReadbackReadsTheDatabase(): void
    {
        $this->valueRows->seed(500, 7, 'a', ['ru' => 'А']); // украинский показывает значение основной таблицы
        foreach ([2, 1] as $languageId) {
            $this->language->id = $languageId;
            self::assertSame('А', $this->gateway->cachedEntityOne($this->values, 500)->value);
        }
        $this->gateway->updateEntityChecked($this->values, 500, ['value' => 'Б'], 'value');
        foreach ([1, 2] as $languageId) {
            $this->language->id = $languageId;
            self::assertSame('Б', $this->gateway->cachedEntityOne($this->values, 500)->value);
        }

        self::assertFalse($this->gateway->cachedEntityOne($this->values, 1000));
        self::assertSame(1000, $this->gateway->addEntityChecked($this->values, ['feature_id' => 7, 'value' => 'Н'], 'value'));
        self::assertSame('Н', $this->gateway->cachedEntityOne($this->values, 1000)->value);

        $rows = $this->valueRows;
        $this->values->onRead = static function () use ($rows): void { $rows->labels[500][2] = 'чужое'; };
        $this->expectException(CoreSyncException::class);
        $this->expectExceptionMessage('readback mismatch');
        $this->gateway->updateEntityChecked($this->values, 500, ['value' => 'В'], 'value');
    }

    public function testEntityListIsReadOnceUntilTheEntityIsWritten(): void
    {
        $this->valueRows->seed(1, 7, 'a', ['ru' => 'А']);
        self::assertCount(1, $this->gateway->cachedEntityList($this->values));
        self::assertCount(1, $this->gateway->cachedEntityList($this->values));
        self::assertSame(1, $this->values->total());
        $this->valueRows->seed(2, 7, 'b', ['ru' => 'Б']);
        $this->gateway->forgetEntity($this->values);
        self::assertCount(2, $this->gateway->cachedEntityList($this->values));
    }

    /** @dataProvider failingReads */
    public function testDatabaseFailureInABatchIsNotAnEmptyAnswer(callable $read): void
    {
        $failure = static function (): void { throw new CoreSyncException('CoreSync apply: БД недоступна'); };
        $this->map->onRead = $failure;
        $this->values->onRead = $failure;
        for ($attempt = 0; $attempt < 2; $attempt++) { // неудача не запоминается как "строк нет"
            try {
                $read($this->gateway, $this->values);
                self::fail('batch failure must abort the read');
            } catch (CoreSyncException $e) {
                self::assertStringContainsString('БД недоступна', $e->getMessage());
            }
        }
    }

    public function failingReads(): array
    {
        return [
            'map type' => [static function (MapGateway $map): void { $map->find(Contract::ENTITY_PRODUCT, '1'); }],
            'map owners' => [static function (MapGateway $map): void { $map->findByLocalId(Contract::ENTITY_PRODUCT, 1); }],
            'value' => [static function (MapGateway $map, $values): void { $map->cachedEntityOne($values, 1); }],
            'value batch' => [static function (MapGateway $map, $values): void { $map->prefetchEntityRows($values, [1, 2]); }],
            'list' => [static function (MapGateway $map, $values): void { $map->cachedEntityList($values); }],
            'window' => [static function (MapGateway $map, $values): void {
                (new EntityWindowReader($map, $values, [1, 2], ['id']))->take(1);
            }],
        ];
    }

    public function testWindowReaderHandsOutEachRowOnceAndThenAsksTheDatabase(): void
    {
        foreach (range(1, 5) as $id) {
            $this->valueRows->seed($id, 7, 't' . $id, ['ru' => 'v' . $id]);
        }
        $reader = new EntityWindowReader($this->gateway, $this->values, [1, 2, 3, 9, 4, 5], ['id', 'value'], 4);
        self::assertSame(['id' => 2, 'value' => 'v2'], (array) $reader->take(2));
        self::assertSame('v1', $reader->take(1)->value);
        self::assertFalse($reader->take(9));
        self::assertSame(1, $this->values->total());
        self::assertSame('v5', $reader->take(5)->value);
        self::assertSame(2, $this->values->total());

        $this->valueRows->labels[2][1] = 'новое';
        $this->valueRows->labels[3][1] = 'новое';
        self::assertSame('новое', $reader->take(2)->value, 'second read of a row goes to the database');
        self::assertSame('v3', $reader->take(3)->value);
        $this->valueRows->labels[4][1] = 'новое';
        $reader->forget();
        self::assertSame('новое', $reader->take(4)->value);
    }

    private function set(object $target, string $name, $value): void
    {
        $property = new \ReflectionProperty($target, $name);
        $property->setAccessible(true);
        $property->setValue($target, $value);
    }

    private function seedMap(string $type, string $externalId, int $localId, ?string $hash): void
    {
        $this->rows->add(['entity_type' => $type, 'external_id' => $externalId, 'local_id' => $localId,
            'applied_hash' => $hash, 'image_state' => null]);
    }
}
