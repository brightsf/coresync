<?php

namespace Okay\Modules\Format\CoreSync\Core\Apply;

use Aura\Sql\ExtendedPdo;
use Okay\Core\Config;
use Okay\Modules\Format\CoreSync\Core\Exceptions\ManifestException;
use Okay\Modules\Format\SeoFilter\Entities\SeoFilterEntity;
use Okay\Modules\Format\SeoFilter\Init\Init as SeoFilterInit;

/** Exact undo of a manual landing overwritten by a tentative category projection. */
class FilterSeoLandingSnapshot
{
    /** @var ExtendedPdo */
    private $pdo;
    /** @var string */
    private $prefix;
    private $transactional = false;

    public function __construct(ExtendedPdo $pdo, Config $config)
    {
        $this->pdo = $pdo;
        $this->prefix = (string) $config->get('db_prefix');
    }

    public function capture(int $id): array
    {
        $this->assertTransactionalTables();
        $snapshot = [];
        foreach ($this->tables() as $table => $column) {
            $snapshot[$table] = $this->pdo->fetchAll('SELECT * FROM ' . $this->quote($table)
                . ' WHERE ' . $this->quote($column) . ' = ?', [$id]);
        }
        $main = $snapshot[$this->table(SeoFilterEntity::getTable())];
        if (count($main) !== 1 || (string) $main[0]['external_id'] !== '') {
            throw new ManifestException('Cannot capture the manual SEO landing ' . $id);
        }

        return $snapshot;
    }

    public function undo(int $id, string $owner, ?array $snapshot, callable $mutate): void
    {
        $this->assertTransactionalTables();
        if ($this->pdo->inTransaction() || !$this->pdo->beginTransaction()) {
            throw new ManifestException('Cannot open a transaction to restore SEO landing ' . $id);
        }

        try {
            $main = $this->table(SeoFilterEntity::getTable());
            $current = $this->pdo->fetchOne('SELECT external_id FROM ' . $this->quote($main) . ' WHERE id = ? FOR UPDATE', [$id]);
            if ((string) ($current['external_id'] ?? '') !== $owner) {
                throw new ManifestException('SEO landing ownership changed before restoration: ' . $id);
            }

            if ($snapshot !== null) {
                $this->restoreRows($id, $main, $snapshot);
            }
            // ExchangeApi invalidates the registry. The map change shares the transaction.
            $mutate();
            if ($snapshot !== null && $snapshot[$main][0]['external_id'] !== null) {
                $this->pdo->perform('UPDATE ' . $this->quote($main) . ' SET external_id = ? WHERE id = ?',
                    [$snapshot[$main][0]['external_id'], $id]);
            }
            if (!$this->pdo->commit()) {
                throw new ManifestException('Cannot commit restoration of SEO landing ' . $id);
            }
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    private function restoreRows(int $id, string $main, array $snapshot): void
    {
        foreach ($this->tables() as $table => $column) {
            if ($table === $main) {
                $row = $snapshot[$table][0];
                unset($row['id'], $row['external_id']);
                $assignments = array_map(function (string $field): string {
                    return $this->quote($field) . ' = ?';
                }, array_keys($row));
                $this->pdo->perform('UPDATE ' . $this->quote($table) . ' SET ' . implode(', ', $assignments)
                    . ' WHERE id = ?', array_merge(array_values($row), [$id]));
                continue;
            }

            $this->pdo->perform('DELETE FROM ' . $this->quote($table) . ' WHERE ' . $this->quote($column) . ' = ?', [$id]);
            foreach ($snapshot[$table] as $row) {
                $columns = array_map([$this, 'quote'], array_keys($row));
                $bind = implode(', ', array_fill(0, count($row), '?'));
                $this->pdo->perform('INSERT INTO ' . $this->quote($table)
                    . ' (' . implode(', ', $columns) . ') VALUES (' . $bind . ')', array_values($row));
            }
        }
    }

    private function assertTransactionalTables(): void
    {
        if ($this->transactional) {
            return;
        }

        $tables = array_keys($this->tables());
        $engines = $this->pdo->fetchPairs(
            'SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (:tables)',
            ['tables' => $tables]
        );
        foreach ($tables as $table) {
            if (($engines[$table] ?? null) !== 'InnoDB') {
                throw new ManifestException('Tentative SEO landing changes require InnoDB tables');
            }
        }
        $this->transactional = true;
    }

    /** @return array<string, string> physical table => landing reference */
    private function tables(): array
    {
        return [
            $this->table(SeoFilterEntity::getTable()) => 'id',
            $this->table(SeoFilterEntity::getLangTable()) => 'format__seo_pages_id',
            $this->table(SeoFilterInit::SEO_PAGE_FEATURE_RELATION_TABLE) => 'page_id',
            $this->table(SeoFilterInit::SEO_PAGE_REDIRECTS_TABLE) => 'page_id',
        ];
    }

    private function table(string $name): string
    {
        return $this->prefix . ltrim($name, '_');
    }

    private function quote(string $name): string
    {
        return '`' . str_replace('`', '``', $name) . '`';
    }
}
