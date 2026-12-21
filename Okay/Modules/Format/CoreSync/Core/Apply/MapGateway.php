<?php

namespace Okay\Modules\Format\CoreSync\Core\Apply;

use Okay\Core\Entity\Entity;
use Okay\Core\Database;
use Okay\Core\Config;
use Okay\Core\QueryFactory;
use Okay\Core\ServiceLocator;
use Okay\Core\Languages;
use Okay\Modules\Format\CoreSync\Core\Contract;
use Okay\Modules\Format\CoreSync\Core\Exceptions\CoreSyncException;

/**
 * Гейт карты владения sync'а (__format__coresync_map) — сердце идемпотентности applier'а.
 * По (entity_type, external_id) решает skip/update/create, ведёт applied_hash и обратное
 * разрешение external_id → local_id (FK: бренд/родитель/категория товара). Границы владения:
 * applier трогает в витрине ТОЛЬКО записи, попавшие в эту карту.
 *
 * $mapEntity — CoreSyncMapEntity из EntityFactory (mixed, как принято в Okay).
 */
class MapGateway
{
    /** @var mixed CoreSyncMapEntity */
    private $map;
    private $stringLimits = [];

    /** @var array<string, array<string, int>> кэш external_id → local_id по типу (для FK-разрешения) */
    private $localIdCache = [];

    /**
     * Типы, чьи строки applier читает на каждую строку снимка. Журнал связей (feature_link) и служебные
     * метки сюда не входят: их состояние решает владение и всегда читается из базы.
     */
    const CACHED_TYPES = [
        Contract::ENTITY_CATEGORY => true,
        Contract::ENTITY_BRAND => true,
        Contract::ENTITY_FEATURE => true,
        Contract::ENTITY_FEATURE_VALUE => true,
        Contract::ENTITY_PRODUCT => true,
        Contract::ENTITY_VARIANT => true,
    ];

    /** Сколько id уходит в один запрос сущности. */
    const ENTITY_BATCH = 500;

    /** @var bool кеш чтений включён (только внутри apply(), после замка каталога) */
    private $readCache = false;

    /** @var bool чтения идут мимо кеша: решение принимается под замком транзакции */
    private $directReads = false;

    /** @var Languages|null язык чтения сущностей: у кешированных строк он часть ключа */
    private $languages;

    /** @var array<string, MapRowCache> тип => строки карты */
    private $mapRows = [];

    /** @var array<string, array<int, array<int, array<int, object>>>> класс => язык => id => строки find() */
    private $entityRows = [];

    /** @var array<string, array<int, array<int, object>>> класс => язык => все строки find() без фильтра */
    private $entityLists = [];

    /** @var bool|null completed-маркер, прочитанный один раз на lifetime gateway (= один apply) */
    private $bindCompletedCache;

    /**
     * @param mixed $mapEntity
     */
    public function __construct($mapEntity)
    {
        $this->map = $mapEntity;
    }

    /**
     * Включить кеш чтений на один apply(). Без него каждое чтение = запрос: так работают тик картинок,
     * хранилище документов и всё, что читает карту точечно.
     */
    public function enableReadCache(?Languages $languages): void
    {
        $this->dropReadCache();
        $this->languages = $languages;
        $this->readCache = true;
    }

    public function disableReadCache(): void
    {
        $this->dropReadCache();
        $this->readCache = false;
    }

    /**
     * Выполнить работу, читая базу напрямую: под блокировкой строк решение принимается по тому, что
     * заблокировано. Записи внутри сбрасывают кеш как обычно, исключение (откат) сбрасывает его целиком.
     */
    public function withDirectReads(callable $work): void
    {
        $previous = $this->directReads;
        $this->directReads = true;
        try {
            $work();
        } catch (\Throwable $e) {
            $this->clearLocalIdCache();
            throw $e;
        } finally {
            $this->directReads = $previous;
        }
    }

    private function dropReadCache(): void
    {
        $this->mapRows = [];
        $this->entityRows = [];
        $this->entityLists = [];
    }

    /**
     * Строка карты для (type, external_id) или null. Для проверки после записи не годится: ей нужен
     * {@see findStored()}.
     *
     * @return object|null
     */
    public function find(string $entityType, string $externalId)
    {
        $cache = $this->mapCache($entityType);
        if ($cache === null) {
            return $this->findStored($entityType, $externalId);
        }
        if ($cache->isStale($externalId)) {
            $cache->refresh($externalId, $this->findStored($entityType, $externalId));
        }
        $row = $cache->get($externalId);
        if ($row !== null || $cache->provesAbsent($externalId)) {
            return $row;
        }

        return $this->findStored($entityType, $externalId);
    }

    /** Строки типа, прочитанные одним запросом; null = читать по одной (кеш выключен или тип не кешируется). */
    private function mapCache(string $entityType): ?MapRowCache
    {
        if (!$this->readCache || $this->directReads || !isset(self::CACHED_TYPES[$entityType])) {
            return null;
        }
        if (!isset($this->mapRows[$entityType])) {
            $this->mapRows[$entityType] = new MapRowCache($this->findRows(['entity_type' => $entityType]));
        }

        return $this->mapRows[$entityType];
    }

    /** Изменённая строка могла прийти на любой local_id: обратный поиск сначала перечитывает все изменённые. */
    private function refreshed(MapRowCache $cache, string $entityType): MapRowCache
    {
        foreach ($cache->staleKeys() as $externalId) {
            $cache->refresh($externalId, $this->findStored($entityType, $externalId));
        }

        return $cache;
    }

    /** Сброс строки до записи: и удачная, и прерванная запись оставляют её перечитываемой. */
    private function forgetRow(string $entityType, string $externalId): void
    {
        if (isset($this->mapRows[$entityType])) {
            $this->mapRows[$entityType]->forget($externalId);
        }
    }

    /**
     * Сброс строки, найденной по ключу. База сравнивает external_id без регистра, поэтому строка могла
     * прийти с другим написанием: в кеше она лежит под своим, перечитать надо оба.
     *
     * @param object $row
     */
    private function forgetFoundRow(string $entityType, $row, string $externalId): void
    {
        $this->forgetRow($entityType, $externalId);
        $stored = (string) ($row->external_id ?? $externalId);
        if ($stored !== $externalId) {
            $this->forgetRow($entityType, $stored);
        }
    }

    /**
     * Строка карты из базы, мимо кеша.
     *
     * @return object|null
     */
    private function findStored(string $entityType, string $externalId)
    {
        $filter = ['entity_type' => $entityType, 'external_id' => (string) $externalId];
        $row = method_exists($this->map, 'findOneChecked')
            ? $this->map->findOneChecked($filter)
            : $this->map->findOne($filter);

        return $row ?: null;
    }

    /** @return array<int, object> */
    public function featureLinkRowsForProduct(int $productId): array
    {
        if ($productId < 1) {
            throw new CoreSyncException('CoreSync apply: invalid feature-link product ID');
        }
        if (method_exists($this->map, 'findFeatureLinksForProductChecked')) {
            return $this->map->findFeatureLinksForProductChecked($productId);
        }
        $prefix = 'p' . $productId . ':v';
        return array_values(array_filter(
            $this->findRows(['entity_type' => Contract::ENTITY_FEATURE_LINK]),
            static function ($row) use ($prefix): bool {
                return strpos((string) ($row->external_id ?? ''), $prefix) === 0;
            }
        ));
    }

    /** @return array<int, object> */
    public function featureLifecycleFenceRows(): array
    {
        return $this->findRows(['entity_type'=>Contract::ENTITY_FEATURE_LIFECYCLE_FENCE]);
    }

    /** @return array<int, object> */
    public function featureLineageEventRows(): array
    {
        return $this->findRows(['entity_type'=>Contract::ENTITY_FEATURE_LINEAGE_EVENT]);
    }

    /** @param object $row */
    public function removeChecked($row): void
    {
        $type = (string) ($row->entity_type ?? '');
        $externalId = (string) ($row->external_id ?? '');
        $id = (int) ($row->id ?? 0);
        if ($type === '' || $externalId === '' || $id < 1) {
            throw new CoreSyncException('CoreSync apply: invalid map deletion target');
        }
        $this->forgetRow($type, $externalId);
        $result = $this->checkedEntityWrite($this->map, function () use ($id) {
            return $this->map->delete($id);
        }, 'map delete');
        if ($result === false || $this->findStored($type, $externalId) !== null) {
            throw new CoreSyncException('CoreSync apply: map delete failed or readback mismatch');
        }
        unset($this->localIdCache[$type][$externalId]);
    }

    /** @param mixed $entity @return array<int, int> */
    public function productValueIdsChecked($entity, int $productId): array
    {
        if ($productId < 1) {
            throw new CoreSyncException('CoreSync apply: invalid feature-link product ID');
        }
        $rows = $this->checkedEntityWrite($entity, static function () use ($entity, $productId) {
            return $entity->getProductValuesIds([$productId]);
        }, 'product feature links read');
        if (!is_array($rows)) {
            throw new CoreSyncException('CoreSync apply: feature-link read returned invalid rows');
        }
        $ids = [];
        foreach ($rows as $row) {
            if ((int) ($row->product_id ?? 0) !== $productId || (int) ($row->value_id ?? 0) < 1) {
                throw new CoreSyncException('CoreSync apply: feature-link read returned foreign row');
            }
            $ids[(int) $row->value_id] = (int) $row->value_id;
        }
        return array_values($ids);
    }

    /** @param mixed $entity */
    public function addProductValueChecked($entity, int $productId, int $valueId): void
    {
        $result = $this->checkedEntityWrite($entity, function () use ($entity, $productId, $valueId) {
            $ok = $entity->addProductValue($productId, $valueId);
            $affected = 1;
            if ($entity instanceof Entity) {
                $dbProperty = new \ReflectionProperty(Entity::class, 'db');
                $dbProperty->setAccessible(true);
                $affected = $dbProperty->getValue($entity)->affectedRows();
            }
            return [$ok, $affected];
        }, 'product feature link add');
        if ($result[0] !== true || (int) $result[1] !== 1
            || !in_array($valueId, $this->productValueIdsChecked($entity, $productId), true)) {
            throw new CoreSyncException('CoreSync apply: feature-link insert not proven');
        }
    }

    /** @param mixed $entity */
    public function deleteProductValueChecked($entity, int $productId, int $valueId): void
    {
        $result = $this->checkedEntityWrite($entity, static function () use ($entity, $productId, $valueId) {
            return $entity->deleteProductValue($productId, [$valueId], null);
        }, 'product feature link delete');
        if ($result !== true || in_array($valueId, $this->productValueIdsChecked($entity, $productId), true)) {
            throw new CoreSyncException('CoreSync apply: feature-link delete failed or readback mismatch');
        }
    }

    /**
     * @param object|null $row строка карты (из find)
     * @return string Contract::MAP_SKIP | MAP_UPDATE | MAP_CREATE
     */
    public function decide($row, string $hash): string
    {
        if ($row === null) {
            return Contract::MAP_CREATE;
        }

        return ((string) $row->applied_hash === $hash) ? Contract::MAP_SKIP : Contract::MAP_UPDATE;
    }

    public function recordCreate(string $entityType, string $externalId, int $localId, string $hash, ?string $imageState = null): void
    {
        $this->forgetRow($entityType, (string) $externalId);
        $this->map->add([
            'entity_type'  => $entityType,
            'external_id'  => (string) $externalId,
            'local_id'     => $localId,
            'applied_hash' => $hash,
            'image_state'  => $imageState,
        ]);
        $this->localIdCache[$entityType][(string) $externalId] = $localId;
    }

    public function recordCreateChecked(
        string $entityType,
        string $externalId,
        int $localId,
        string $hash,
        ?string $imageState = null
    ): void {
        $this->forgetRow($entityType, (string) $externalId);
        $result = $this->checkedEntityWrite(
            $this->map,
            function () use ($entityType, $externalId, $localId, $hash, $imageState) {
                return $this->map->add([
                    'entity_type'  => $entityType,
                    'external_id'  => (string) $externalId,
                    'local_id'     => $localId,
                    'applied_hash' => $hash,
                    'image_state'  => $imageState,
                ]);
            },
            'map create'
        );
        if ($result === false || (int) $result < 1) {
            throw new CoreSyncException('CoreSync apply: map create failed');
        }
        $saved = $this->findStored($entityType, (string) $externalId);
        if ($saved === null
            || (int) ($saved->local_id ?? 0) !== $localId
            || (string) ($saved->applied_hash ?? '') !== $hash) {
            throw new CoreSyncException('CoreSync apply: map create readback mismatch');
        }
        $this->localIdCache[$entityType][(string) $externalId] = $localId;
    }

    /**
     * Create the durable product checkpoint before the product row exists.
     *
     * @return object exact pending map row
     */
    public function reserveProduct(string $externalId): object
    {
        $existing = $this->findStored(Contract::ENTITY_PRODUCT, $externalId);
        if ($existing !== null) {
            $this->assertProductCheckpoint($existing, $externalId, null, null);

            return $existing;
        }

        $this->forgetRow(Contract::ENTITY_PRODUCT, $externalId);
        $id = $this->checkedEntityWrite($this->map, function () use ($externalId) {
            return $this->map->add([
                'entity_type' => Contract::ENTITY_PRODUCT,
                'external_id' => $externalId,
                'local_id' => null,
                'applied_hash' => null,
                'image_state' => null,
            ]);
        }, 'product map reserve');
        if ($id === false || (int) $id < 1) {
            throw new CoreSyncException('CoreSync apply: не удалось зарезервировать product map');
        }

        $reserved = $this->findStored(Contract::ENTITY_PRODUCT, $externalId);
        if ($reserved === null) {
            throw new CoreSyncException('CoreSync apply: reservation product map не читается после записи');
        }
        $this->assertProductCheckpoint($reserved, $externalId, null, null);

        return $reserved;
    }

    /** @param object $reservation @return object attached pending map row */
    public function attachProduct($reservation, string $externalId, int $localId, ?string $imageState): object
    {
        if ($localId < 1) {
            throw new CoreSyncException('CoreSync apply: product reservation получил некорректный local_id');
        }
        $this->forgetFoundRow(Contract::ENTITY_PRODUCT, $reservation, $externalId);
        $result = $this->checkedEntityWrite($this->map, function () use ($reservation, $localId, $imageState) {
            return $this->map->update($reservation->id, [
                'local_id' => $localId,
                'applied_hash' => null,
                'image_state' => $imageState,
            ]);
        }, 'product map attach');
        if ($result === false) {
            throw new CoreSyncException('CoreSync apply: не удалось прикрепить product reservation');
        }

        $attached = $this->findStored(Contract::ENTITY_PRODUCT, $externalId);
        if ($attached === null) {
            throw new CoreSyncException('CoreSync apply: product reservation не читается после attach');
        }
        $this->assertProductCheckpoint($attached, $externalId, $localId, null);
        $this->localIdCache[Contract::ENTITY_PRODUCT][$externalId] = $localId;

        return $attached;
    }

    /** @param object $checkpoint @return object finalized map row */
    public function finalizeProduct(
        $checkpoint,
        string $externalId,
        int $localId,
        string $hash,
        ?string $imageState
    ): object {
        $this->forgetFoundRow(Contract::ENTITY_PRODUCT, $checkpoint, $externalId);
        $result = $this->checkedEntityWrite(
            $this->map,
            function () use ($checkpoint, $localId, $hash, $imageState) {
                return $this->map->update($checkpoint->id, [
                    'local_id' => $localId,
                    'applied_hash' => $hash,
                    'image_state' => $imageState,
                ]);
            },
            'product map finalize'
        );
        if ($result === false) {
            throw new CoreSyncException('CoreSync apply: не удалось финализировать product map');
        }

        $final = $this->findStored(Contract::ENTITY_PRODUCT, $externalId);
        if ($final === null) {
            throw new CoreSyncException('CoreSync apply: product map не читается после finalize');
        }
        $this->assertProductCheckpoint($final, $externalId, $localId, $hash);
        $this->localIdCache[Contract::ENTITY_PRODUCT][$externalId] = $localId;

        return $final;
    }

    /** A rolled-back native repair must not leave redirected IDs or rows read inside it in this run's cache. */
    public function clearLocalIdCache(): void
    {
        $this->localIdCache = [];
        $this->dropReadCache();
    }

    /** Returns a diagnostic before a long source string could be silently truncated. */
    public function stringLengthError($entity, string $field, string $value): ?string
    {
        $length = mb_strlen($value, 'UTF-8');
        if ($length <= 255 || !$entity instanceof Entity) { return null; }
        $key = get_class($entity) . ':' . $field;
        if (!array_key_exists($key, $this->stringLimits)) {
            $services = ServiceLocator::getInstance();
            $db = $services->getService(Database::class);
            $queryFactory = $services->getService(QueryFactory::class);
            $prefix = (string) $services->getService(Config::class)->get('db_prefix');
            $tables = [$prefix . substr($entity::getTable(), 2)];
            if ($entity::getLangTable() !== null && in_array($field, $entity::getLangFields(), true)) {
                $tables[] = $prefix . substr($entity::getLangTable(), 2);
            }
            $query = $queryFactory->newSqlQuery();
            $query->setStatement('SELECT MIN(CHARACTER_MAXIMUM_LENGTH) AS capacity,'
                . " MIN(CASE WHEN DATA_TYPE IN ('tinytext','text','mediumtext','longtext','binary','varbinary')"
                . ' THEN CHARACTER_OCTET_LENGTH ELSE NULL END) AS byte_capacity FROM information_schema.COLUMNS'
                . ' WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (:tables) AND COLUMN_NAME = :field');
            $query->bindValues(['tables' => $tables, 'field' => $field]);
            if ($db->query($query) === false) {
                throw new CoreSyncException('CoreSync apply: cannot inspect source column capacity');
            }
            $row = $db->result();
            $this->stringLimits[$key] = [
                'characters' => $row->capacity === null ? null : (int)$row->capacity,
                'bytes' => $row->byte_capacity === null ? null : (int)$row->byte_capacity,
            ];
        }
        $limit = $this->stringLimits[$key];
        if ($limit['characters'] !== null && $length > $limit['characters']) {
            return $field . ' length ' . $length . ' exceeds target column limit ' . $limit['characters'];
        }
        if ($limit['bytes'] !== null && strlen($value) > $limit['bytes']) {
            return $field . ' byte length ' . strlen($value) . ' exceeds target column limit ' . $limit['bytes'];
        }
        return null;
    }

    /** @param mixed $entity */
    public function addEntityChecked($entity, array $fields, string $label): int
    {
        $localId = $this->checkedEntityWrite($entity, static function () use ($entity, $fields) {
            return $entity->add($fields);
        }, $label . ' add');
        if ($localId === false || (int) $localId < 1) {
            throw new CoreSyncException('CoreSync apply: add failed for ' . $label);
        }
        $localId = (int) $localId;
        $this->forgetEntity($entity, $localId);
        $this->assertEntityFields($entity, $localId, $fields, $label);

        return $localId;
    }

    /** @param mixed $entity */
    public function updateEntityChecked($entity, int $localId, array $fields, string $label): void
    {
        $this->forgetEntity($entity, $localId);
        $result = $this->checkedEntityWrite($entity, static function () use ($entity, $localId, $fields) {
            return $entity->update($localId, $fields);
        }, $label . ' update');
        if ($result === false) {
            throw new CoreSyncException('CoreSync apply: update failed for ' . $label);
        }
        $this->assertEntityFields($entity, $localId, $fields, $label);
    }

    /** @param mixed $entity */
    private function assertEntityFields($entity, int $localId, array $expected, string $label): void
    {
        $saved = $this->findEntityOne($entity, ['id' => $localId]);
        if ($saved === false) {
            throw new CoreSyncException('CoreSync apply: entity missing after write for ' . $label);
        }
        foreach ($expected as $field => $value) {
            if (!$this->entityFieldMatches($saved, $field, $value)) {
                throw new CoreSyncException('CoreSync apply: write readback mismatch for ' . $label . '.' . $field);
            }
        }
    }

    /** @param object $saved @param array<string, mixed> $expected */
    public function changedVariantFields($saved, array $expected): array
    {
        foreach ($expected as $field => $value) {
            if ($this->entityFieldMatches($saved, $field, $value)) {
                unset($expected[$field]);
            }
        }

        return $expected;
    }

    /** @param object $saved @param mixed $expected */
    private function entityFieldMatches($saved, string $field, $expected): bool
    {
        if (!property_exists($saved, $field)) {
            return false;
        }

        if ($field === 'stock' && property_exists($saved, 'infinity')) {
            $storedUnlimited = in_array($saved->infinity, [true, 1, '1'], true);
            if ($storedUnlimited) {
                return $expected === null;
            }
        }

        return $expected === null
            ? $saved->$field === null
            : (string) $saved->$field === (string) $expected;
    }

    /**
     * Okay CRUD and Languages both swallow Database::query()===false. During an owned write,
     * temporarily replace both database references with a proxy that turns that exact signal into
     * an exception. Stubs keep their normal in-memory path.
     *
     * @param mixed $entity
     * @return mixed
     */
    private function checkedEntityWrite($entity, callable $write, string $label)
    {
        if (!$entity instanceof Entity) {
            return $write();
        }

        $entityDbProperty = new \ReflectionProperty(Entity::class, 'db');
        $entityDbProperty->setAccessible(true);
        $entityDatabase = $entityDbProperty->getValue($entity);
        $entityGuardInstalled = false;
        $languageDbProperty = null;
        $languageDatabase = null;
        $languageGuardInstalled = false;
        $languages = null;

        try {
            try {
                $entityDbProperty->setValue($entity, $this->failClosedDatabase($entityDatabase, $label));
                $entityGuardInstalled = true;

                $languageProperty = new \ReflectionProperty(Entity::class, 'lang');
                $languageProperty->setAccessible(true);
                $languages = $languageProperty->getValue($entity);
                if ($languages instanceof Languages) {
                    $languageDbProperty = new \ReflectionProperty(Languages::class, 'db');
                    $languageDbProperty->setAccessible(true);
                    $languageDatabase = $languageDbProperty->getValue($languages);
                    $languageDbProperty->setValue(
                        $languages,
                        $this->failClosedDatabase($languageDatabase, $label . ' language')
                    );
                    $languageGuardInstalled = true;
                }
            } catch (\Throwable $e) {
                throw new CoreSyncException('CoreSync apply: cannot guard database write for ' . $label, 0, $e);
            }

            try {
                return $write();
            } catch (CoreSyncException $e) {
                throw $e;
            } catch (\Throwable $e) {
                throw new CoreSyncException('CoreSync apply: write failed for ' . $label, 0, $e);
            }
        } finally {
            if ($languageGuardInstalled) {
                $languageDbProperty->setValue($languages, $languageDatabase);
            }
            if ($entityGuardInstalled) {
                $entityDbProperty->setValue($entity, $entityDatabase);
            }
        }
    }

    /** @param mixed $database @return object */
    private function failClosedDatabase($database, string $label): object
    {
        return new class($database, $label) {
            /** @var mixed */
            private $database;
            /** @var string */
            private $label;

            /** @param mixed $database */
            public function __construct($database, string $label)
            {
                $this->database = $database;
                $this->label = $label;
            }

            /** @param mixed $query @return mixed */
            public function query($query, $debug = false)
            {
                $result = $this->database->query($query, $debug);
                if ($result === false) {
                    throw new CoreSyncException('CoreSync apply: database query failed for ' . $this->label);
                }

                return $result;
            }

            /** @param array<int, mixed> $arguments @return mixed */
            public function __call(string $name, array $arguments)
            {
                return call_user_func_array([$this->database, $name], $arguments);
            }
        };
    }

    /** @param object $row */
    private function assertProductCheckpoint(
        $row,
        string $externalId,
        ?int $localId,
        ?string $appliedHash
    ): void {
        $savedLocalId = $row->local_id ?? null;
        $savedHash = $row->applied_hash ?? null;
        if ((string) ($row->entity_type ?? '') !== Contract::ENTITY_PRODUCT
            || (string) ($row->external_id ?? '') !== $externalId
            || ($localId === null ? $savedLocalId !== null : (int) $savedLocalId !== $localId)
            || ($appliedHash === null ? $savedHash !== null : (string) $savedHash !== $appliedHash)) {
            throw new CoreSyncException('CoreSync apply: product map checkpoint readback mismatch');
        }
    }

    /**
     * Bind-запись: «связано, но не применялось» — applied_hash=NULL (последующий full/price_stock
     * обновит связанное). Каталог при этом НЕ пишется (границы владения зафиксированы, значения — нет).
     *
     * ИДЕМПОТЕНТНО (RISK(v) M3, SAT-RT §0.1): при resume прерванного bind тот же external_id может
     * прийти повторно (crash посреди файла до чекпоинта → файл переобрабатывается). Уже связанная
     * запись → безопасный no-op (без повторного INSERT, иначе unique[entity_type,external_id] бросит
     * и/или родятся дубли строк карты). local_id обновляем, только если реально сместился (defensive).
     */
    public function recordBind(string $entityType, string $externalId, int $localId): void
    {
        $existing = $this->find($entityType, (string) $externalId);
        if ($existing !== null) {
            if ((int) $existing->local_id !== $localId) {
                $this->forgetFoundRow($entityType, $existing, (string) $externalId);
                $this->map->update($existing->id, ['local_id' => $localId]);
            }
            $this->localIdCache[$entityType][(string) $externalId] = $localId;

            return;
        }

        $this->forgetRow($entityType, (string) $externalId);
        $this->map->add([
            'entity_type'  => $entityType,
            'external_id'  => (string) $externalId,
            'local_id'     => $localId,
            'applied_hash' => null,
            'image_state'  => null,
        ]);
        $this->localIdCache[$entityType][(string) $externalId] = $localId;
    }

    /**
     * Взвести sticky-метку «bind в процессе» (RISK(v) M3, §0.1) ДО первой записи карты. Держит
     * shouldBind() истинным через любой interrupt/resume, пока bind не завершён полностью.
     */
    public function markBindInProgress(): void
    {
        $row = $this->find(Contract::ENTITY_BIND_MARKER, Contract::BIND_MARKER_EXTERNAL_ID);
        if ($row === null) {
            $this->map->add([
                'entity_type'  => Contract::ENTITY_BIND_MARKER,
                'external_id'  => Contract::BIND_MARKER_EXTERNAL_ID,
                'local_id'     => null,
                'applied_hash' => Contract::BIND_MARKER_ACTIVE,
                'image_state'  => null,
            ]);

            return;
        }
        if ((string) $row->applied_hash !== Contract::BIND_MARKER_ACTIVE) {
            $this->map->update($row->id, ['applied_hash' => Contract::BIND_MARKER_ACTIVE]);
        }
    }

    /**
     * Снять метку «bind в процессе» — bind завершён полностью; следующий прогон применяет связанное
     * через full/price_stock (shouldBind() снова смотрит на реальную пустоту карты).
     */
    public function clearBindInProgress(): void
    {
        $row = $this->find(Contract::ENTITY_BIND_MARKER, Contract::BIND_MARKER_EXTERNAL_ID);
        if ($row !== null && (string) $row->applied_hash === Contract::BIND_MARKER_ACTIVE) {
            $this->map->update($row->id, ['applied_hash' => null]);
        }
    }

    public function isBindInProgress(): bool
    {
        $row = $this->find(Contract::ENTITY_BIND_MARKER, Contract::BIND_MARKER_EXTERNAL_ID);

        return $row !== null && (string) $row->applied_hash === Contract::BIND_MARKER_ACTIVE;
    }

    /**
     * Отметить «bind по этой витрине отработал» (D-SAT-BIND-LOOP-NEVER-APPLIES). Взводится ПОСЛЕ
     * полного прохода всех products-файлов, в том числе когда связано 0 (легальный исход: у витрины
     * нет ни одного нашего SKU) — именно этот случай раньше давал вечную петлю bind→bound→bind.
     * Идемпотентно: повторный bind (напр. после потери чекпоинта) не плодит строк.
     */
    public function markBindCompleted(): void
    {
        $row = $this->find(Contract::ENTITY_BIND_MARKER, Contract::BIND_MARKER_DONE_EXTERNAL_ID);
        if ($row === null) {
            $this->map->add([
                'entity_type'  => Contract::ENTITY_BIND_MARKER,
                'external_id'  => Contract::BIND_MARKER_DONE_EXTERNAL_ID,
                'local_id'     => null,
                'applied_hash' => Contract::BIND_MARKER_ACTIVE,
                'image_state'  => null,
            ]);
            $this->bindCompletedCache = true;

            return;
        }
        if ((string) $row->applied_hash !== Contract::BIND_MARKER_ACTIVE) {
            $this->map->update($row->id, ['applied_hash' => Contract::BIND_MARKER_ACTIVE]);
        }
        $this->bindCompletedCache = true;
    }

    public function isBindCompleted(): bool
    {
        if ($this->bindCompletedCache !== null) {
            return $this->bindCompletedCache;
        }
        $row = $this->find(Contract::ENTITY_BIND_MARKER, Contract::BIND_MARKER_DONE_EXTERNAL_ID);

        $this->bindCompletedCache = $row !== null
            && (string) $row->applied_hash === Contract::BIND_MARKER_ACTIVE;

        return $this->bindCompletedCache;
    }

    /**
     * Снять метку «bind по этой витрине отработал» (церемония «Связать заново»,
     * D-SAT-BIND-REBIND-CEREMONY). Симметрична clearBindInProgress: после сброса isBindCompleted()
     * снова ложна, и следующий прогон с пустой картой product/variant + непустым каталогом уходит в
     * BIND. Production-путь церемонии сносит владение и гасит метки одним SQL
     * (CoreSyncMapEntity::resetForRebind); этот примитив — точечный симметричный аналог
     * clearBindInProgress для работы поверх уже резолвнутой карты.
     */
    public function clearBindCompleted(): void
    {
        $row = $this->find(Contract::ENTITY_BIND_MARKER, Contract::BIND_MARKER_DONE_EXTERNAL_ID);
        if ($row !== null && (string) $row->applied_hash === Contract::BIND_MARKER_ACTIVE) {
            $this->map->update($row->id, ['applied_hash' => null]);
        }
        $this->bindCompletedCache = false;
    }

    /**
     * Число строк карты данного типа.
     */
    public function count(string $entityType): int
    {
        return count($this->findRows(['entity_type' => $entityType]));
    }

    /**
     * Строки карты данного типа, уже указывающие на local_id. Нужны dictionary-bind/apply, чтобы
     * один локальный category/brand нельзя было тихо связать с двумя external_id.
     *
     * @return array<int, object>
     */
    public function findByLocalId(string $entityType, int $localId): array
    {
        $cache = $this->mapCache($entityType);
        if ($cache !== null) {
            return $this->refreshed($cache, $entityType)->byLocalId($localId);
        }

        return $this->findRows(['entity_type' => $entityType, 'local_id' => $localId]);
    }

    /**
     * Обновить applied_hash существующей строки (price_stock: точечный skip-инвариант по варианту).
     *
     * @param object $row
     */
    public function setHash($row, string $hash): void
    {
        $this->forgetRow((string) ($row->entity_type ?? ''), (string) ($row->external_id ?? ''));
        $this->map->update($row->id, ['applied_hash' => $hash]);
    }

    /**
     * Обновить coarse-флаг image_state строки товара (для admin/reapply).
     */
    public function updateImageState(string $productExternalId, string $state): void
    {
        $row = $this->find(Contract::ENTITY_PRODUCT, $productExternalId);
        if ($row !== null) {
            $this->forgetFoundRow(Contract::ENTITY_PRODUCT, $row, $productExternalId);
            $this->map->update($row->id, ['image_state' => $state]);
        }
    }

    /**
     * @param object $row строка карты (из find)
     */
    public function recordUpdate($row, int $localId, string $hash, ?string $imageState = null): void
    {
        $this->forgetRow((string) $row->entity_type, (string) $row->external_id);
        $this->map->update($row->id, [
            'local_id'     => $localId,
            'applied_hash' => $hash,
            'image_state'  => $imageState,
        ]);
        $this->localIdCache[(string) $row->entity_type][(string) $row->external_id] = $localId;
    }

    public function recordUpdateChecked(
        $row,
        int $localId,
        string $hash,
        ?string $imageState = null
    ): void {
        $this->forgetRow((string) $row->entity_type, (string) $row->external_id);
        $result = $this->checkedEntityWrite(
            $this->map,
            function () use ($row, $localId, $hash, $imageState) {
                return $this->map->update($row->id, [
                    'local_id'     => $localId,
                    'applied_hash' => $hash,
                    'image_state'  => $imageState,
                ]);
            },
            'map update'
        );
        if ($result === false) {
            throw new CoreSyncException('CoreSync apply: map update failed');
        }
        $saved = $this->findStored((string) $row->entity_type, (string) $row->external_id);
        if ($saved === null
            || (int) ($saved->local_id ?? 0) !== $localId
            || (string) ($saved->applied_hash ?? '') !== $hash) {
            throw new CoreSyncException('CoreSync apply: map update readback mismatch');
        }
        $this->localIdCache[(string) $row->entity_type][(string) $row->external_id] = $localId;
    }

    /**
     * Разрешение external_id → local_id (для FK). null — сущность не применена (нет в карте).
     */
    public function localId(string $entityType, string $externalId): ?int
    {
        if (isset($this->localIdCache[$entityType][(string) $externalId])) {
            return $this->localIdCache[$entityType][(string) $externalId];
        }
        $row = $this->find($entityType, (string) $externalId);
        if ($row === null || $row->local_id === null) {
            return null;
        }
        $localId = (int) $row->local_id;
        $this->localIdCache[$entityType][(string) $externalId] = $localId;

        return $localId;
    }

    /**
     * Все external_id → local_id данного типа (для absent-фазы: карта минус снапшот).
     *
     * @return array<string, int>
     */
    public function allLocalIds(string $entityType): array
    {
        $out = [];
        $cache = $this->mapCache($entityType);
        $rows = $cache !== null ? $this->refreshed($cache, $entityType)->all() : $this->findRows(['entity_type' => $entityType]);
        foreach ($rows as $row) {
            if ($row->local_id !== null) {
                $out[(string) $row->external_id] = (int) $row->local_id;
            }
        }

        return $out;
    }

    /**
     * Checked post-write read для Applier::urlMatches(). В production CoreSyncMapEntity выполняет
     * Select целевой Entity через Database с проверкой query()===false; тестовые in-memory Entity
     * остаются на штатном findOne(), потому что базы у них нет по построению.
     *
     * @param mixed $entity Okay Entity или тестовый стаб
     * @return object|false
     */
    public function findEntityOne($entity, array $filter)
    {
        if (method_exists($this->map, 'findEntityOneChecked')) {
            return $this->map->findEntityOneChecked($entity, $filter);
        }

        return $entity->findOne($filter);
    }

    /**
     * @param mixed $entity Okay Entity или тестовый стаб
     * @return array<int, object>
     */
    public function findEntityRows($entity, array $filter): array
    {
        if (method_exists($this->map, 'findEntityChecked')) {
            return $this->map->findEntityChecked($entity, $filter);
        }

        return $entity->find($filter);
    }

    /**
     * Строка сущности по id из кеша прогона. Только для решений до записи: проверка записанного читает
     * {@see findEntityOne()}. Без кеша это то же чтение одной строки.
     *
     * @param mixed $entity Okay Entity или тестовый стаб
     * @return object|false
     */
    public function cachedEntityOne($entity, int $id)
    {
        $language = $this->entityCacheLanguage();
        if ($language === null) {
            return $this->findEntityOne($entity, ['id' => $id]);
        }
        $rows = $this->cachedEntityRows($entity, $id);

        return $rows === [] ? false : reset($rows);
    }

    /**
     * @param mixed $entity Okay Entity или тестовый стаб
     * @return array<int, object>
     */
    public function cachedEntityRows($entity, int $id): array
    {
        $language = $this->entityCacheLanguage();
        if ($language === null) {
            return $this->findEntityRows($entity, ['id' => $id]);
        }
        $class = get_class($entity);
        if (!isset($this->entityRows[$class][$language][$id])) {
            $this->entityRows[$class][$language][$id] = array_values($this->findEntityRows($entity, ['id' => $id]));
        }

        return $this->entityRows[$class][$language][$id];
    }

    /**
     * Прочитать строки, которые сейчас понадобятся, пачкой на текущем языке. Без кеша ничего не делает.
     *
     * @param mixed $entity Okay Entity или тестовый стаб
     * @param array<int, int> $ids
     */
    public function prefetchEntityRows($entity, array $ids): void
    {
        $language = $this->entityCacheLanguage();
        if ($language === null) {
            return;
        }
        $class = get_class($entity);
        $missing = [];
        foreach ($ids as $id) {
            if ((int) $id > 0 && !isset($this->entityRows[$class][$language][(int) $id])) {
                $missing[(int) $id] = (int) $id;
            }
        }
        foreach (array_chunk($missing, self::ENTITY_BATCH) as $chunk) {
            $found = $this->findEntityRowsByIds($entity, $chunk);
            foreach ($chunk as $id) {
                $this->entityRows[$class][$language][$id] = $found[$id] ?? [];
            }
        }
    }

    /**
     * Запомнить уже прочитанные строки. Выборка обязана быть полной по каждому id в ней (фильтр по
     * родителю, без лимита), язык текущий.
     *
     * @param mixed $entity Okay Entity или тестовый стаб
     * @param array<int, object> $rows
     */
    public function rememberEntityRows($entity, array $rows): void
    {
        $language = $this->entityCacheLanguage();
        if ($language === null) {
            return;
        }
        foreach ($this->groupById($rows) as $id => $group) {
            $this->entityRows[get_class($entity)][$language][$id] = $group;
        }
    }

    /**
     * Все строки сущности (find() без фильтра) из кеша прогона, до первой записи в неё.
     *
     * @param mixed $entity Okay Entity или тестовый стаб
     * @return array<int, object>
     */
    public function cachedEntityList($entity): array
    {
        $language = $this->entityCacheLanguage();
        if ($language === null) {
            return $this->findEntityRows($entity, []);
        }
        $class = get_class($entity);
        if (!isset($this->entityLists[$class][$language])) {
            $this->entityLists[$class][$language] = $this->findEntityRows($entity, []);
        }

        return $this->entityLists[$class][$language];
    }

    /**
     * Сущность записана: строка id (или все строки) перечитывается на каждом языке, потому что запись на
     * основном языке меняет и значение без перевода. Зовётся и для записей мимо updateEntityChecked().
     *
     * @param mixed $entity Okay Entity или тестовый стаб
     */
    public function forgetEntity($entity, ?int $id = null): void
    {
        $class = get_class($entity);
        unset($this->entityLists[$class]);
        if ($id === null) {
            unset($this->entityRows[$class]);

            return;
        }
        foreach (array_keys($this->entityRows[$class] ?? []) as $language) {
            unset($this->entityRows[$class][$language][$id]);
        }
    }

    /** Язык ключа кеша сущностей; null = читать базу. */
    private function entityCacheLanguage(): ?int
    {
        return $this->readCache && !$this->directReads && $this->languages !== null
            ? (int) $this->languages->getLangId() : null;
    }

    /**
     * Штатный find() сущности по списку id. Лимит выборки снимается явно: список длиннее страницы Okay.
     *
     * @param mixed $entity Okay Entity или тестовый стаб
     * @param array<int, int> $ids
     * @return array<int, array<int, object>> id => строки в порядке выборки
     */
    public function findEntityRowsByIds($entity, array $ids): array
    {
        if ($ids === []) {
            return []; // пустой фильтр Okay пропускает и отдаёт всю таблицу
        }
        if (method_exists($entity, 'noLimit')) {
            $entity->noLimit();
        }

        return $this->groupById($this->findEntityRows($entity, ['id' => array_values($ids)]));
    }

    /**
     * @param array<int, object> $rows
     * @return array<int, array<int, object>>
     */
    private function groupById(array $rows): array
    {
        $groups = [];
        foreach ($rows as $row) {
            $groups[(int) $row->id][] = $row;
        }

        return $groups;
    }

    /**
     * Какие из id есть в таблице сущности. Читается только id, мимо штатного find(): его фильтры,
     * лимиты и расширения других модулей не должны выдать существующую строку за удалённую.
     *
     * @param mixed $entity Okay Entity или тестовый стаб
     * @param array<int, int> $ids
     * @return array<int, int>
     */
    public function existingEntityIds($entity, array $ids): array
    {
        if (method_exists($this->map, 'existingEntityIdsChecked')) {
            return $this->map->existingEntityIdsChecked($entity, $ids);
        }

        return array_map('intval', array_column($entity->find(['id' => $ids]), 'id'));
    }

    /**
     * @param array<string, mixed> $filter
     * @return array<int, object>
     */
    private function findRows(array $filter): array
    {
        if (method_exists($this->map, 'findChecked')) {
            return $this->map->findChecked($filter);
        }

        return $this->map->find($filter);
    }
}
