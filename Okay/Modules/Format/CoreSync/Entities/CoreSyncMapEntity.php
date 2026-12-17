<?php

namespace Okay\Modules\Format\CoreSync\Entities;

use Okay\Core\Entity\Entity;
use Okay\Modules\Format\CoreSync\Core\Contract;
use Okay\Modules\Format\CoreSync\Core\Exceptions\CoreSyncException;

/**
 * Карта владения sync'а: границы того, что модуль вправе трогать в витрине.
 * (external_id ядра → local_id Okay; applied_hash — skip-инвариант; image_state — coarse-флаг картинок.)
 */
class CoreSyncMapEntity extends Entity
{
    protected static $fields = [
        'id',
        'entity_type',
        'external_id',
        'local_id',
        'applied_hash',
        'image_state',
    ];

    protected static $table = '__format__coresync_map';
    protected static $tableAlias = 'csm';
    protected static $defaultOrderFields = [
        'id ASC',
    ];

    /**
     * Checked-вариант generic find(): Okay Entity глотает Database::query()===false и затем читает
     * пустой/предыдущий result как штатное «строк нет». Для ownership-map это небезопасно: отсутствие
     * строки разрешает MAP_CREATE. Здесь отказ запроса отличим и всегда прерывает apply.
     *
     * @param array<string, mixed> $filter
     * @return array<int, object>
     * @throws CoreSyncException карта недоступна для чтения
     */
    public function findChecked(array $filter = []): array
    {
        try {
            $select = $this->getSelect($filter);
        } catch (\Throwable $e) {
            throw new CoreSyncException('CoreSync apply: БД недоступна при чтении карты', 0, $e);
        }

        return $this->checkedResults($select, 'CoreSync apply: БД недоступна при чтении карты');
    }

    /**
     * @param array<string, mixed> $filter
     * @return object|false
     * @throws CoreSyncException карта недоступна для чтения
     */
    public function findOneChecked(array $filter = [])
    {
        $filter['limit'] = 1;
        $rows = $this->findChecked($filter);

        return empty($rows) ? false : reset($rows);
    }

    /**
     * Checked post-write read для urlMatches(). Целевая Okay Entity строит и выполняет запрос своим
     * штатным findOne(); этот канал меняет только реакцию на Database::query()===false.
     *
     * @param mixed $entity Okay Entity с findOne()
     * @param array<string, mixed> $filter
     * @return object|false
     * @throws CoreSyncException БД недоступна для post-write проверки
     */
    public function findEntityOneChecked($entity, array $filter)
    {
        return $this->readEntityChecked(
            $entity,
            'findOne',
            $filter,
            'CoreSync apply: БД недоступна при проверке сохранённой сущности'
        );
    }

    /**
     * @param mixed $entity Okay Entity с find()
     * @param array<string, mixed> $filter
     * @return array<int, object>
     * @throws CoreSyncException БД недоступна для чтения целевой сущности
     */
    public function findEntityChecked($entity, array $filter): array
    {
        return $this->readEntityChecked(
            $entity,
            'find',
            $filter,
            'CoreSync apply: БД недоступна при проверке сохранённой сущности'
        );
    }

    /**
     * @param mixed $entity Okay Entity
     * @param array<int, int> $ids
     * @return array<int, int> id из списка, чьи строки есть в таблице сущности; ошибка БД бросает исключение
     */
    public function existingEntityIdsChecked($entity, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $select = $this->queryFactory->newSelect();
        $select->from($entity::getTable())
            ->cols(['id'])
            ->where('id IN (:ids)')
            ->bindValue('ids', array_map('intval', $ids));

        return array_map('intval', array_column(
            $this->checkedResults($select, 'CoreSync apply: БД недоступна при проверке удалённых строк витрины'),
            'id'
        ));
    }

    /** @return array<int, object> Checked, indexed-prefix read of one product's v5 link ledger. */
    public function findFeatureLinksForProductChecked(int $productId): array
    {
        if ($productId < 1) {
            throw new CoreSyncException('CoreSync apply: invalid product for feature-link ledger');
        }
        $select = $this->queryFactory->newSelect();
        $select->from(self::getTable())
            ->cols(static::$fields)
            ->where('entity_type = :entity_type')
            ->where('external_id LIKE :external_prefix')
            ->bindValues([
                'entity_type' => Contract::ENTITY_FEATURE_LINK,
                'external_prefix' => 'p' . $productId . ':v%',
            ]);

        return $this->checkedResults($select, 'CoreSync apply: feature-link ledger read failed');
    }

    /**
     * Выполнить РОВНО штатный read-метод целевой Entity, временно сделав её Database fail-closed.
     * Это сохраняет owned-форму запроса (JOIN'ы VariantsEntity::find(), in-memory семантику
     * CategoriesEntity::findOne(), extenders) и отличает только query()===false от «строк нет».
     * Исходный Database восстанавливается даже при исключении.
     *
     * @param mixed $entity Okay Entity
     * @param array<string, mixed> $filter
     * @return mixed
     */
    private function readEntityChecked($entity, string $method, array $filter, string $failMessage)
    {
        try {
            $dbProperty = new \ReflectionProperty(Entity::class, 'db');
            $dbProperty->setAccessible(true);
            $database = $dbProperty->getValue($entity);
            $checkedDatabase = new class($database, $failMessage) {
                /** @var mixed */
                private $database;
                /** @var string */
                private $failMessage;

                /** @param mixed $database */
                public function __construct($database, string $failMessage)
                {
                    $this->database = $database;
                    $this->failMessage = $failMessage;
                }

                /** @param mixed $query */
                public function query($query, $debug = false)
                {
                    $result = $this->database->query($query, $debug);
                    if ($result === false) {
                        throw new CoreSyncException($this->failMessage);
                    }

                    return $result;
                }

                /** @param array<int, mixed> $arguments */
                public function __call(string $name, array $arguments)
                {
                    return call_user_func_array([$this->database, $name], $arguments);
                }
            };
            $dbProperty->setValue($entity, $checkedDatabase);
        } catch (\Throwable $e) {
            throw new CoreSyncException($failMessage, 0, $e);
        }

        try {
            return $entity->$method($filter);
        } catch (CoreSyncException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new CoreSyncException($failMessage, 0, $e);
        } finally {
            $dbProperty->setValue($entity, $database);
        }
    }

    /**
     * «Полное перепринятие» (лечение дрифта): applied_hash строк-СУЩНОСТЕЙ → NULL, image_state товаров
     * → pending. Следующий прогон переприменяет всё той же версией (raw-update — не дёргаем
     * chain-extensions на десятках тысяч строк).
     *
     * Метки bind (entity_type=bind_marker) — состояние ФАЗЫ, а не применённое значение, и под сброс НЕ
     * попадают: applied_hash у них несёт флаг. Сброс по всей таблице гасил активную метку прерванного
     * bind (force-reapply при прерванном bind → частичная карта → следующий прогон уходит в full →
     * ДУБЛИ каталога, ровно то, от чего метка стоит) и отметку «bind выполнен» (→ возврат петли
     * D-SAT-BIND-LOOP-NEVER-APPLIES). Фильтр — замкнутый allow-list Contract::ENTITY_TYPES: новый тип
     * сущности карты обязан попасть в него, чтобы перепринимался.
     */
    public function resetForReapply(): void
    {
        $resetHash = $this->queryFactory->newUpdate();
        $resetHash->table(self::getTable())
            ->set('applied_hash', null) // → SET applied_hash = NULL
            ->where('entity_type IN (:entity_types)')
            ->bindValue('entity_types', Contract::ENTITY_TYPES);

        $resetImages = $this->queryFactory->newUpdate();
        $resetImages->table(self::getTable())
            ->cols(['image_state' => Contract::IMAGE_STATE_PENDING]) // bound-значение
            ->where('entity_type = :type')
            ->where('image_state IS NOT NULL')
            ->bindValue('type', Contract::ENTITY_PRODUCT);

        // Атомарно (D-OKAY-DB-NO-TX): оба UPDATE под транзакцией — частичное перепринятие
        // (сброшенные хэши без сброшенных image_state) невозможно. query() при ошибке возвращает
        // false и НЕ бросает → проверяем каждый шаг, false → rollBack + громкий провал.
        $this->runInTransaction(
            [$resetHash, $resetImages],
            'resetForReapply: не удалось сбросить карту перепринятия (rollback выполнен)'
        );
    }

    /**
     * B. Объём владения обмена: COUNT по каждому типу сущности карты, ОДИН запрос (не N+1 по
     * Contract::ENTITY_TYPES). Служебные метки bind (entity_type=bind_marker) — состояние ФАЗЫ, не
     * сущность владения, поэтому фильтр — замкнутый allow-list Contract::ENTITY_TYPES (то же
     * основание, что у resetForReapply). Отсутствующий в выборке тип возвращается нулём — панели
     * не нужно самой достраивать список типов.
     *
     * @return array<string, int> entity_type => count, ключи — ровно Contract::ENTITY_TYPES
     */
    public function countByType(): array
    {
        $select = $this->queryFactory->newSelect();
        $select->cols(['entity_type', 'COUNT(*) AS count'])
            ->from(self::getTable())
            ->where('entity_type IN (:entity_types)')
            ->bindValue('entity_types', Contract::ENTITY_TYPES)
            ->groupBy(['entity_type']);

        $this->db->query($select);
        $rows = $this->db->results('count', 'entity_type');

        $counts = array_fill_keys(Contract::ENTITY_TYPES, 0);
        foreach ($rows as $type => $count) {
            if (array_key_exists($type, $counts)) {
                $counts[$type] = (int) $count;
            }
        }

        return $counts;
    }

    /**
     * Церемония «Связать заново» (D-SAT-BIND-REBIND-CEREMONY). Bind — ОДНОРАЗОВАЯ фаза: отметив
     * «bind отработал», модуль в bind больше не возвращается (фикс D-SAT-BIND-LOOP-NEVER-APPLIES).
     * Если оператор проставил SKU на витрине уже ПОСЛЕ первого (возможно холостого) bind, штатно
     * вернуть связывание можно только этим сбросом: снести строки владения товаров/вариантов И
     * погасить ОБЕ метки bind (in_progress + completed). Тогда следующий прогон снова увидит
     * «карта product/variant пуста + каталог непуст + метки сняты» → уйдёт в BIND и свяжет по SKU.
     *
     * ⚠ Это ДРУГАЯ операция, не resetForReapply: тот намеренно НЕ трогает bind_marker (иначе возврат
     * петли/дубли) и лишь зануляет applied_hash сущностей — строки владения остаются, count не падает
     * до 0, shouldBind() не срабатывает. Rebind, наоборот, обязан обнулить count product/variant.
     *
     * Владение категорий/брендов/свойств/редиректов НЕ трогаем — оно живёт независимо от связывания
     * товаров (bind матчит только товары/варианты по SKU).
     *
     * Атомарность: слой Okay\Core\Database транзакционного API не предоставляет (как и соседний
     * resetForReapply, идущий двумя отдельными запросами), поэтому существует промежуточное
     * состояние «выполнен только первый запрос» (crash процесса между двумя SQL; lock здесь не
     * держится — rebind()-контроллер зовёт метод вне SyncRunner).
     *
     * ПОРЯДОК ЗАПРОСОВ ОБЯЗАТЕЛЕН: сперва гашение меток, потом DELETE владения. Промежуточные
     * состояния двух порядков РАЗНЫЕ (приёмка stage-sat-rebind, пробы P1/P1'):
     *   • P1 (НЕБЕЗОПАСНЫЙ порядок, DELETE-first): строки product/variant снесены, метка completed
     *     ещё active → shouldBind() ложен по isBindCompleted → следующий АВТОНОМНЫЙ прогон (крон,
     *     без участия оператора) уходит в FULL с ПУСТОЙ картой → map->find промахивается по всем
     *     товарам → MAP_CREATE → весь каталог пере-СОЗДАЁТСЯ дублями. Состояние не самолечится:
     *     после ошибочного full повторный rebind находит дубль-SKU → conflict → 0 связано.
     *   • P1' (безопасный порядок, markers-first): метки сняты, карта владения ЕЩЁ на месте →
     *     shouldBind() ложен по непустой карте → следующий прогон = штатный идемпотентный FULL по
     *     живой карте (map->find попадает → UPDATE, дублей нет); оператор просто жмёт
     *     «Связать заново» ещё раз.
     * Замок порядка — testRebindCrashBetweenQueriesDoesNotDuplicateCatalog (BindTest): обратный
     * свап двух db->query красит его.
     */
    public function resetForRebind(): void
    {
        // 1) Гасим обе метки bind (in_progress + completed) ДО сноса владения — см. P1/P1' выше.
        //    completed держит «bind отработал» (без сброса shouldBind() вернёт false), in_progress —
        //    на случай прерванного bind. Одного UPDATE достаточно: обе метки делят entity_type.
        $clearMarkers = $this->queryFactory->newUpdate();
        $clearMarkers->table(self::getTable())
            ->set('applied_hash', null) // → SET applied_hash = NULL
            ->where('entity_type = :type')
            ->bindValue('type', Contract::ENTITY_BIND_MARKER);

        // 2) Снос владения товаров/вариантов: обнуляет их count → shouldBind() снова сможет сработать.
        $deleteEntities = $this->queryFactory->newDelete();
        $deleteEntities->from(self::getTable())
            ->where('entity_type IN (:entity_types)')
            ->bindValue('entity_types', [Contract::ENTITY_PRODUCT, Contract::ENTITY_VARIANT]);

        // Атомарно (D-OKAY-DB-NO-TX): транзакция делает промежуточное состояние «выполнен только
        // первый запрос» невозможным при штатном сбое (query() → false → rollBack). Порядок запросов
        // ПРЕЖНИЙ (markers-first) и внутри транзакции — defense-in-depth: если транзакция по какой-то
        // причине не защитит (частичный коммит), безопасен именно этот порядок (P1' выше). Массив
        // передаётся в порядке [гашение меток, DELETE] — runInTransaction исполняет его как есть.
        $this->runInTransaction(
            [$clearMarkers, $deleteEntities],
            'resetForRebind: не удалось сбросить связывание (rollback выполнен)'
        );
    }

    /**
     * Исполнить упорядоченный список запросов в одной транзакции ядра. query() ядра при ошибке SQL
     * возвращает false и НЕ бросает — поэтому проверяем результат каждого шага: первый же false →
     * rollBack + CoreSyncException (громкий провал вызывающему, вместо тихого частичного сброса).
     * Любое исключение внутри → rollBack + проброс. Порядок запросов сохраняется как передан.
     *
     * @param array<int, \Aura\SqlQuery\QueryInterface> $queries запросы в порядке исполнения
     * @throws CoreSyncException шаг не выполнился (rollback уже сделан)
     */
    private function runInTransaction(array $queries, string $failMessage): void
    {
        // Guard непатченного ядра. Транзакционное API (beginTransaction/commit/rollBack/inTransaction)
        // добавлено В ЯДРО Okay\Core\Database отдельным коммитом (b0fc15d). Но артефакт самообновления
        // пакует ТОЛЬКО каталог CoreSync/ (tools/build-artifact.sh) — правка ядра до сателлита НЕ
        // доезжает: любая витрина с непатченным ядром (или обновившаяся артефактом) на безусловном
        // beginTransaction() словила бы PHP fatal «Call to undefined method» прямо на «Связать
        // заново»/reapply. Это несущий инвариант доставки, не бойскаутство. Четыре метода добавлялись
        // атомарно одним коммитом — достаточно проверить один. Ядро без tx-API → исполняем те же
        // запросы в том же порядке без транзакции (runWithoutTransaction): деградация = ровно
        // пред-harden семантика (markers-first порядок как defense-in-depth, per-step false → тот же
        // громкий CoreSyncException; физического отката нет — это и была старая модель D-OKAY-DB-NO-TX).
        if (!method_exists($this->db, 'beginTransaction')) {
            $this->runWithoutTransaction($queries, $failMessage);

            return;
        }

        $this->db->beginTransaction();
        try {
            foreach ($queries as $query) {
                if ($this->db->query($query) === false) {
                    throw new CoreSyncException($failMessage);
                }
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /**
     * Fallback-путь для непатченного ядра без tx-API (см. guard в runInTransaction). Те же запросы в
     * ТОМ ЖЕ порядке (для resetForRebind это markers-first — defense-in-depth), с той же per-step
     * проверкой query()===false → CoreSyncException. Отката физически нет (ядро транзакций не умеет) —
     * это ровно пред-harden модель: громкость провала сохраняется, атомарность недостижима.
     *
     * @param array<int, \Aura\SqlQuery\QueryInterface> $queries запросы в порядке исполнения
     * @throws CoreSyncException шаг не выполнился
     */
    private function runWithoutTransaction(array $queries, string $failMessage): void
    {
        foreach ($queries as $query) {
            if ($this->db->query($query) === false) {
                throw new CoreSyncException($failMessage);
            }
        }
    }

    /**
     * @param mixed $select Aura Select
     * @return array<int, object>
     * @throws CoreSyncException query()/results() не дали достоверного чтения
     */
    private function checkedResults($select, string $failMessage): array
    {
        try {
            if ($this->db->query($select) === false) {
                throw new CoreSyncException($failMessage);
            }

            return array_values((array) $this->db->results());
        } catch (CoreSyncException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new CoreSyncException($failMessage, 0, $e);
        }
    }
}
