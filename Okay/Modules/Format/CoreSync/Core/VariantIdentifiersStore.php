<?php

declare(strict_types=1);

namespace Okay\Modules\Format\CoreSync\Core;

use Okay\Core\Database;
use Okay\Core\QueryFactory;
use Okay\Modules\Format\CoreSync\Core\Exceptions\CoreSyncException;
use Okay\Modules\Format\CoreSync\Core\Exceptions\ManifestException;

class VariantIdentifiersStore
{
    public const TABLE = '__format__coresync_variant_identifiers';
    public const READY = 'format_coresync_variant_identifiers_ready';
    public const CAPABILITY = 'variant_identifiers';
    public const VERSION = '1.0.0';

    private $db;
    private $queries;

    public function __construct(Database $db, QueryFactory $queries)
    {
        $this->db = $db;
        $this->queries = $queries;
    }

    /** @return array{variant_sku:string,variant_code:?string}|null */
    public static function fromVariant(array $variant): ?array
    {
        $hasSku = array_key_exists('variant_sku', $variant);
        $hasCode = array_key_exists('variant_code', $variant);
        if (!$hasSku && !$hasCode) {
            return null;
        }

        $sku = $variant['variant_sku'] ?? null;
        $code = $variant['variant_code'] ?? null;
        if (!$hasSku || !$hasCode || !self::isIdentifier($sku) || ($code !== null && !self::isIdentifier($code))) {
            throw new ManifestException('Invalid variant_sku and variant_code pair');
        }

        return ['variant_sku' => $sku, 'variant_code' => $code];
    }

    public function reconcile(int $variantId, string $sku, ?string $code): void
    {
        $wanted = ['variant_sku' => $sku, 'variant_code' => $code];
        if (($this->forVariants([$variantId])[$variantId] ?? null) === $wanted) {
            return;
        }
        $this->query('INSERT INTO ' . self::TABLE . ' (variant_id, variant_sku, variant_code)'
            . ' VALUES (:variant_id, :variant_sku, :variant_code)'
            . ' ON DUPLICATE KEY UPDATE variant_sku = VALUES(variant_sku), variant_code = VALUES(variant_code)',
            ['variant_id' => $variantId] + $wanted
        );
        if (($this->forVariants([$variantId])[$variantId] ?? null) !== $wanted) {
            throw new CoreSyncException('Variant identifiers readback mismatch');
        }
    }

    public function rememberLegacyPriceStock(int $variantId, string $appliedHash, string $projectionHash): void
    {
        if ($this->matchesLegacyPriceStock($variantId, $appliedHash, $projectionHash)) {
            return;
        }
        $this->query('UPDATE ' . self::TABLE
            . ' SET legacy_applied_hash = :applied, legacy_projection_hash = :projection WHERE variant_id = :id',
            ['id' => $variantId, 'applied' => $appliedHash, 'projection' => $projectionHash]
        );
        if (!$this->matchesLegacyPriceStock($variantId, $appliedHash, $projectionHash)) {
            throw new CoreSyncException('Legacy price_stock projection readback mismatch');
        }
    }

    public function matchesLegacyPriceStock(int $variantId, string $appliedHash, string $projectionHash): bool
    {
        $this->query('SELECT variant_id FROM ' . self::TABLE
            . ' WHERE variant_id = :id AND legacy_applied_hash = :applied AND legacy_projection_hash = :projection',
            ['id' => $variantId, 'applied' => $appliedHash, 'projection' => $projectionHash]
        );

        return !empty($this->db->results());
    }

    /** @return array<int, array{variant_sku:string,variant_code:?string}> */
    public function forVariants(array $variantIds): array
    {
        $ids = array_unique(array_filter(array_map('intval', $variantIds)));
        if (!$ids) {
            return [];
        }
        $this->query('SELECT variant_id, variant_sku, variant_code FROM ' . self::TABLE
            . ' WHERE variant_id IN (' . implode(',', $ids) . ')', []);
        $result = [];
        foreach ($this->db->results() as $row) {
            $result[(int) $row->variant_id] = [
                'variant_sku' => (string) $row->variant_sku,
                'variant_code' => $row->variant_code === null ? null : (string) $row->variant_code,
            ];
        }

        return $result;
    }

    /** @param mixed $value */
    private static function isIdentifier($value): bool
    {
        return is_string($value) && preg_match('/\A[^\x00]{1,255}\z/u', $value) === 1;
    }

    private function query(string $statement, array $values): void
    {
        $query = $this->queries->newSqlQuery();
        $query->setStatement($statement);
        $query->bindValues($values);
        if ($this->db->query($query) === false) {
            throw new CoreSyncException('Variant identifiers database operation failed');
        }
    }
}
