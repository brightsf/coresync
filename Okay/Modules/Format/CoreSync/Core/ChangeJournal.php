<?php

declare(strict_types=1);

namespace Okay\Modules\Format\CoreSync\Core;

use Okay\Core\Database;
use Okay\Core\QueryFactory;
use Okay\Core\Settings;
use Okay\Modules\Format\CoreSync\Core\Exceptions\CoreSyncException;
use Psr\Log\LoggerInterface;

/**
 * What an exchange changed: value before, value after, supplier and warehouse. Rows are collected in
 * memory and written in batches. The journal is never a reason to stop an exchange: no public method called
 * during the exchange throws, and the first failed write switches the journal off until the next exchange.
 *
 * Staff only: rows hold purchase prices and MRC.
 */
class ChangeJournal
{
    public const TABLE = '__format__coresync_change_journal';
    public const READY = 'format_coresync_change_journal_ready';
    public const RETENTION_DAYS = 60;
    public const PAGE_SIZE = 50;
    /** The page counts and turns over no more rows than this: the table may hold millions. */
    public const MAX_LISTED = 10000;
    /** Fits a full index on every supported MySQL. */
    public const SUPPLIER_LENGTH = 190;

    public const PRICE = 'price';
    public const OLD_PRICE = 'old_price';
    public const CURRENCY = 'currency';
    public const STOCK = 'stock';
    public const MRC = 'mrc';
    public const PURCHASE = 'purchase';
    public const SUPPLIER_STOCK = 'supplier_stock';
    public const OFFER_ADDED = 'offer_added';
    public const OFFER_REMOVED = 'offer_removed';
    public const VISIBLE = 'visible';
    public const VARIANT_CREATED = 'variant_created';
    /** Service row: the exchange changed more than the journal may hold, new_value is the number of lost rows. */
    public const LIMIT = 'limit';

    private const BATCH = 500;
    /** One mass exchange of a 30 000 variant catalog gives about 150 000 rows. */
    private const MAX_ROWS_PER_RUN = 200000;
    /** About 1.5 GB with indexes. A full table stops recording, the retention term is never cut silently. */
    private const MAX_ROWS_IN_TABLE = 5000000;
    private const CLEANUP_BATCH = 10000;
    private const CLEANUP_MAX_BATCHES = 20;

    private $db;
    private $queries;
    private $settings;
    private $logger;

    private $jobId = 0;
    private $snapshotVersion = 0;
    private $active = false;
    private $left = 0;
    private $lost = 0;
    /** @var array<int, array<string, mixed>> */
    private $buffer = [];

    public function __construct(Database $db, QueryFactory $queries, Settings $settings, ?LoggerInterface $logger = null)
    {
        $this->db = $db;
        $this->queries = $queries;
        $this->settings = $settings;
        $this->logger = $logger;
    }

    // ------------------------------------------------------------------ writing

    public function begin(int $jobId, int $snapshotVersion): void
    {
        $this->active = false;
        $this->buffer = [];
        $this->lost = 0;
        $this->jobId = $jobId;
        $this->snapshotVersion = $snapshotVersion;
        try {
            if (!Contract::changeJournal($this->settings->get(Contract::SETTINGS_KEY))
                || !$this->settings->get(self::READY)) {
                return;
            }
            // The ID span is an upper estimate of the row count and needs no table scan.
            $span = (int) ($this->rows('SELECT COALESCE(MAX(id) - MIN(id) + 1, 0) AS span FROM ' . self::TABLE)[0]->span ?? 0);
            $this->left = max(0, min($this->maxRowsPerRun(), $this->maxRowsInTable() - $span));
            $this->active = true;
        } catch (\Throwable $e) {
            $this->fail($e);
        }
    }

    public function isActive(): bool
    {
        return $this->active;
    }

    /**
     * Changes of the variant fields about to be written. Call before the write, pass to add() after it.
     *
     * @param object|null $before variant as VariantsEntity returns it
     * @param array<string, mixed> $fields fields of the write
     * @return array<int, array<string, mixed>>
     */
    public function variantChanges(int $variantId, $before, array $fields): array
    {
        if (!$this->active || !is_object($before)) {
            return [];
        }

        return $this->guarded(function () use ($variantId, $before, $fields): array {
            $rows = [];
            foreach (['price' => self::PRICE, 'compare_price' => self::OLD_PRICE] as $field => $kind) {
                if (array_key_exists($field, $fields)) {
                    $rows[] = $this->difference($variantId, $kind, self::money($before->$field ?? null), self::money($fields[$field]));
                }
            }
            if (array_key_exists('currency_id', $fields)) {
                $rows[] = $this->difference($variantId, self::CURRENCY, (string) (int) ($before->currency_id ?? 0), (string) (int) $fields['currency_id']);
            }
            if (array_key_exists('stock', $fields)) {
                // The entity replaces NULL (always in stock) with the order limit and raises the infinity flag.
                $stock = !empty($before->infinity) || ($before->stock ?? null) === null ? null : (string) (int) $before->stock;
                $rows[] = $this->difference($variantId, self::STOCK, $stock, $fields['stock'] === null ? null : (string) (int) $fields['stock']);
            }

            return array_values(array_filter($rows));
        });
    }

    /** @return array<int, array<string, mixed>> */
    public function createdVariant(int $variantId, array $fields): array
    {
        return $this->active && $variantId > 0
            ? [$this->row($variantId, self::VARIANT_CREATED, null, self::money($fields['price'] ?? null))] : [];
    }

    /**
     * @param array{rows: array<int, array>, mrc: array|null} $before stored block
     * @param array<int, array> $rows accepted rows
     * @param array|null $mrc accepted MRC
     * @return array<int, array<string, mixed>>
     */
    public function inventoryChanges(int $variantId, array $before, array $rows, ?array $mrc): array
    {
        if (!$this->active) {
            return [];
        }

        return $this->guarded(function () use ($variantId, $before, $rows, $mrc): array {
            $result = [];
            $source = $mrc['source'] ?? $before['mrc']['source'] ?? null;
            $result[] = $this->difference($variantId, self::MRC, self::amount($before['mrc'] ?? null), self::amount($mrc), $source);

            $old = array_column($before['rows'] ?? [], null, 'key');
            $new = array_column($rows, null, 'key');
            foreach ($new as $key => $row) {
                if (!isset($old[$key])) {
                    $result[] = $this->row($variantId, self::OFFER_ADDED, null, self::offer($row), $row['source'], $row['warehouse']);
                    continue;
                }
                $was = $old[$key];
                $result[] = $this->difference($variantId, self::SUPPLIER_STOCK, self::quantity($was), self::quantity($row), $row['source'], $row['warehouse']);
                // Rows stored by cores without offer details have no purchase key: nothing to compare with.
                if (array_key_exists('purchase', $was) && array_key_exists('purchase', $row)) {
                    $result[] = $this->difference($variantId, self::PURCHASE, self::amount($was['purchase']), self::amount($row['purchase']), $row['source'], $row['warehouse']);
                }
            }
            foreach (array_diff_key($old, $new) as $row) {
                $result[] = $this->row($variantId, self::OFFER_REMOVED, self::offer($row), null, $row['source'], $row['warehouse']);
            }

            return array_values(array_filter($result));
        });
    }

    /** @param mixed $before @return array<int, array<string, mixed>> */
    public function visibilityChange(int $productId, $before, int $after): array
    {
        if (!$this->active || !is_object($before) || !isset($before->visible)) {
            return [];
        }
        $row = $this->difference(0, self::VISIBLE, (string) (int) $before->visible, (string) $after);

        return $row === null ? [] : [['product_id' => $productId] + $row];
    }

    private function guarded(callable $changes): array
    {
        try {
            return $changes();
        } catch (\Throwable $e) {
            $this->fail($e);

            return [];
        }
    }

    /** @param array<int, array<string, mixed>> $rows confirmed changes */
    public function add(array $rows): void
    {
        if (!$this->active) {
            return;
        }
        foreach ($rows as $row) {
            if ($this->left <= 0) {
                $this->lost++;
                continue;
            }
            $this->left--;
            $this->buffer[] = $row + ['created' => gmdate('Y-m-d H:i:s', $this->now())];
        }
        if (count($this->buffer) >= self::BATCH) {
            $this->flush();
        }
    }

    /** End of the exchange, also a failed or cancelled one: everything already applied stays in the journal. */
    public function finish(): void
    {
        if (!$this->active) {
            return;
        }
        if ($this->lost > 0) {
            $this->buffer[] = $this->row(0, self::LIMIT, null, (string) $this->lost) + ['created' => gmdate('Y-m-d H:i:s', $this->now())];
            $this->warning('CoreSync: журнал изменений заполнен, не записано строк: ' . $this->lost);
        }
        $this->flush();
        $this->active = false;
    }

    /** Removes rows older than the retention term, a bounded number per exchange. Throws for the caller to log. */
    public function cleanup(): int
    {
        if (!$this->settings->get(self::READY)) {
            return 0;
        }
        $border = gmdate('Y-m-d H:i:s', $this->now() - self::RETENTION_DAYS * 86400);
        $deleted = 0;
        for ($i = 0; $i < self::CLEANUP_MAX_BATCHES; $i++) {
            $this->execute('DELETE FROM ' . self::TABLE . ' WHERE created < :border ORDER BY created LIMIT ' . self::CLEANUP_BATCH, ['border' => $border]);
            $count = (int) $this->db->affectedRows();
            $deleted += $count;
            if ($count < self::CLEANUP_BATCH) {
                break;
            }
        }

        return $deleted;
    }

    // ------------------------------------------------------------------ reading

    /**
     * @param array{query?:string, kind?:string, supplier?:string, from?:string, to?:string} $filter days are Moscow days
     * @return array{rows: array<int, object>, total: int} total is at most MAX_LISTED
     */
    public function page(array $filter, int $page): array
    {
        [$where, $bind] = $this->conditions($filter);
        $total = (int) ($this->rows('SELECT COUNT(*) AS n FROM (SELECT 1 FROM ' . self::TABLE . ' j' . $where
            . ' LIMIT ' . self::MAX_LISTED . ') AS listed', $bind)[0]->n ?? 0);
        $offset = min(max(0, $page - 1) * self::PAGE_SIZE, self::MAX_LISTED - self::PAGE_SIZE);

        return ['total' => $total, 'rows' => $this->rows('SELECT j.* FROM ' . self::TABLE . ' j' . $where
            . ' ORDER BY j.id DESC LIMIT ' . self::PAGE_SIZE . ' OFFSET ' . $offset, $bind)];
    }

    /** @return array<int, string> */
    public function suppliers(): array
    {
        return array_column($this->rows('SELECT DISTINCT supplier FROM ' . self::TABLE . ' WHERE supplier IS NOT NULL ORDER BY supplier'), 'supplier');
    }

    /** Rows of the last exchanges that did not fit, newest first; empty in normal work. */
    public function lastLimit(): ?object
    {
        return $this->rows('SELECT * FROM ' . self::TABLE . ' WHERE kind = :kind ORDER BY id DESC LIMIT 1', ['kind' => self::LIMIT])[0] ?? null;
    }

    /** @return array{0: string, 1: array<string, mixed>} */
    private function conditions(array $filter): array
    {
        $where = ['j.kind <> :service'];
        $bind = ['service' => self::LIMIT];
        $query = trim((string) ($filter['query'] ?? ''));
        if ($query !== '') {
            $like = '%' . addcslashes($query, '%_\\') . '%';
            $where[] = '(j.sku LIKE :sku OR j.product_id IN (SELECT p.id FROM __products p WHERE p.name LIKE :name))';
            $bind += ['sku' => $like, 'name' => $like];
        }
        foreach (['kind', 'supplier'] as $field) {
            if (($filter[$field] ?? '') !== '') {
                $where[] = 'j.' . $field . ' = :' . $field;
                $bind[$field] = (string) $filter[$field];
            }
        }
        foreach (['from' => ['>=', 0], 'to' => ['<', 1]] as $field => [$sign, $days]) {
            $day = \DateTimeImmutable::createFromFormat('!Y-m-d', (string) ($filter[$field] ?? ''), new \DateTimeZone('Europe/Moscow'));
            if ($day !== false) {
                $where[] = 'j.created ' . $sign . ' :' . $field;
                $bind[$field] = $day->modify('+' . $days . ' day')->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
            }
        }

        return [' WHERE ' . implode(' AND ', $where), $bind];
    }

    // ------------------------------------------------------------------ internals

    /** Writes the collected rows now, for example before a long media phase. */
    public function flush(): void
    {
        if (!$this->active || $this->buffer === []) {
            return;
        }
        $rows = $this->buffer;
        $this->buffer = [];
        try {
            foreach (array_chunk($rows, self::BATCH) as $chunk) {
                $this->insert($chunk);
            }
        } catch (\Throwable $e) {
            $this->fail($e);
        }
    }

    private function insert(array $rows): void
    {
        $ids = array_values(array_unique(array_filter(array_column($rows, 'variant_id'))));
        $variants = [];
        if ($ids !== []) {
            foreach ($this->rows('SELECT id, product_id, sku FROM __variants WHERE id IN (' . implode(',', $ids) . ')') as $variant) {
                $variants[(int) $variant->id] = $variant;
            }
        }
        $values = [];
        $bind = ['job' => $this->jobId, 'version' => $this->snapshotVersion];
        foreach ($rows as $n => $row) {
            $variant = $variants[$row['variant_id']] ?? null;
            $cells = [
                'created' => $row['created'],
                'product_id' => (int) ($row['product_id'] ?? $variant->product_id ?? 0),
                'variant_id' => $row['variant_id'],
                'sku' => self::cut($variant === null ? null : (string) $variant->sku),
                'kind' => $row['kind'],
                'old_value' => self::cut($row['old_value']),
                'new_value' => self::cut($row['new_value']),
                'supplier' => self::cut($row['supplier'], self::SUPPLIER_LENGTH),
                'warehouse' => self::cut($row['warehouse']),
            ];
            $names = [];
            foreach ($cells as $name => $value) {
                $bind[$name . $n] = $value;
                $names[] = ':' . $name . $n;
            }
            $values[] = '(:job, :version, ' . implode(', ', $names) . ')';
        }
        $this->execute('INSERT INTO ' . self::TABLE . ' (job_id, snapshot_version, created, product_id, variant_id, sku, kind,'
            . ' old_value, new_value, supplier, warehouse) VALUES ' . implode(', ', $values), $bind);
    }

    private function difference(int $variantId, string $kind, ?string $old, ?string $new, ?string $supplier = null, ?string $warehouse = null): ?array
    {
        return $old === $new ? null : $this->row($variantId, $kind, $old, $new, $supplier, $warehouse);
    }

    private function row(int $variantId, string $kind, ?string $old, ?string $new, ?string $supplier = null, ?string $warehouse = null): array
    {
        return ['variant_id' => $variantId, 'kind' => $kind, 'old_value' => $old, 'new_value' => $new,
            'supplier' => $supplier, 'warehouse' => $warehouse];
    }

    /** "1990.00", "1990" and 1990 are one price; no price and zero are one "no price". */
    private static function money($value): ?string
    {
        $value = trim((string) $value);
        if (strpos($value, '.') !== false) {
            $value = rtrim(rtrim($value, '0'), '.');
        }

        return $value === '' || $value === '0' ? null : $value;
    }

    private static function amount(?array $money): ?string
    {
        $amount = $money === null ? null : self::money($money['amount']);

        return $amount === null ? null : $amount . ' ' . $money['currency'];
    }

    private static function quantity(array $row): ?string
    {
        return $row['quantity'] === null ? null : (string) $row['quantity'];
    }

    private static function offer(array $row): string
    {
        $purchase = self::amount($row['purchase'] ?? null);

        return 'остаток ' . (self::quantity($row) ?? 'не указан') . ($purchase === null ? '' : ', закупка ' . $purchase);
    }

    private static function cut(?string $value, int $length = 255): ?string
    {
        return $value === null ? null : mb_substr($value, 0, $length, 'UTF-8');
    }

    /** @return array<int, object> */
    private function rows(string $statement, array $bind = []): array
    {
        $this->execute($statement, $bind);

        return (array) $this->db->results();
    }

    private function execute(string $statement, array $bind = []): void
    {
        $query = $this->queries->newSqlQuery();
        $query->setStatement($statement);
        $query->bindValues($bind);
        if ($this->db->query($query) === false) {
            throw new CoreSyncException('Change journal database operation failed');
        }
    }

    private function fail(\Throwable $e): void
    {
        $this->active = false;
        $this->buffer = [];
        $this->warning('CoreSync: журнал изменений не записан, обмен продолжается: ' . $e->getMessage());
    }

    private function warning(string $message): void
    {
        if ($this->logger !== null) {
            $this->logger->warning($message);
        }
    }

    /** Seams for tests. */
    protected function now(): int
    {
        return time();
    }

    protected function maxRowsPerRun(): int
    {
        return self::MAX_ROWS_PER_RUN;
    }

    protected function maxRowsInTable(): int
    {
        return self::MAX_ROWS_IN_TABLE;
    }
}
