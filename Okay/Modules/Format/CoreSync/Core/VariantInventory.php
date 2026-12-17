<?php

declare(strict_types=1);

namespace Okay\Modules\Format\CoreSync\Core;

use Okay\Modules\Format\CoreSync\Core\Exceptions\ManifestException;

final class VariantInventory
{
    public const CAPABILITY = 'variant_inventory';
    public const VERSION = '1.0.0';
    public const RETURN_CONTEXT_CAPABILITY = 'variant_inventory_return_context';
    public const RETURN_CONTEXT_VERSION = '1.0.0';
    /** Rows carry supplier_sku, offer_url and purchase in addition to the legacy six keys. */
    public const OFFER_DETAILS_CAPABILITY = 'variant_inventory_offer_details';
    public const OFFER_DETAILS_VERSION = '1.0.0';
    /** The replace block carries a third key mrc: the variant MRC with its supplier and date. */
    public const MRC_CAPABILITY = 'variant_inventory_mrc';
    public const MRC_VERSION = '1.0.0';
    private const MRC_KEYS = ['amount', 'currency', 'source', 'calculated_at'];
    private const DETAIL_KEYS = ['supplier_sku', 'offer_url', 'purchase'];
    private const SUPPLIER_SKU_MAX = 255;
    private const OFFER_URL_MAX = 2048;

    /**
     * @param array $issues Rejected auxiliary links and MRC, identified without echoing their contents.
     * @return array|null Null preserves inventory; an invalid row link becomes null in accepted rows.
     */
    public static function replacement($block, array &$issues = []): ?array
    {
        $issues = [];
        if ($block === ['action' => 'hold']) {
            return null;
        }
        $hasMrc = is_array($block) && array_key_exists('mrc', $block);
        if (!is_array($block) || count($block) !== ($hasMrc ? 3 : 2) || ($block['action'] ?? null) !== 'replace'
            || !is_array($block['rows'] ?? null) || !Contract::isList($block['rows'])) {
            throw new ManifestException('Invalid variant inventory action or rows');
        }

        $rows = [];
        foreach ($block['rows'] as $row) {
            // Older cores send exactly 6 keys; cores that saw variant_inventory_offer_details send exactly 9.
            $detailed = is_array($row) && count($row) === 9;
            if (!is_array($row) || (count($row) !== 6 && !$detailed)
                || ($detailed && array_diff(self::DETAIL_KEYS, array_keys($row)) !== [])
                || !is_string($row['key'] ?? null) || !preg_match('/^[a-z][a-z0-9:_-]{0,127}$/D', $row['key'])
                || !is_string($row['source'] ?? null) || trim($row['source']) === '' || strlen($row['source']) > 1024
                || !array_key_exists('warehouse', $row) || ($row['warehouse'] !== null
                    && (!is_string($row['warehouse']) || strlen($row['warehouse']) > 1024))
                || !array_key_exists('quantity', $row) || ($row['quantity'] !== null
                    && (!is_int($row['quantity']) || $row['quantity'] < 0))
                || !array_key_exists('observed_at', $row) || ($row['observed_at'] !== null
                    && (!is_string($row['observed_at']) || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D', $row['observed_at'])))
                || !array_key_exists('core_path', $row)) {
                throw new ManifestException('Invalid variant inventory row');
            }
            if (isset($rows[$row['key']])) {
                throw new ManifestException('Duplicate variant inventory row identity');
            }
            // Stock details remain useful even when an auxiliary return link is invalid.
            // Never render arbitrary paths, origins, extra keys or reordered query parameters.
            if (!is_string($row['core_path']) || !preg_match(
                '~^/(?:catalog/products/[1-9][0-9]*/edit\?tab=variants&variant=[1-9][0-9]*|matching\?match_id=[1-9][0-9]*&supplier_offer_id=[1-9][0-9]*&import_profile_id=[1-9][0-9]*(?:&return_product_id=[1-9][0-9]*)?(?:&return_variant_id=[1-9][0-9]*)?)$~D',
                $row['core_path']
            )) {
                $issues[] = ['code' => 'invalid_core_path', 'row_key' => $row['key']];
                $row['core_path'] = null;
            }
            if ($detailed) {
                $row = self::sanitizeDetails($row, $issues);
            }
            $rows[$row['key']] = $row;
        }
        ksort($rows, SORT_STRING);
        if ($hasMrc && $block['mrc'] !== null && self::mrc($block) === null) {
            $issues[] = ['code' => 'invalid_mrc'];
        }

        return array_values($rows);
    }

    /**
     * MRC of a block accepted by replacement(). Auxiliary like offer details: anything malformed is null.
     *
     * @param mixed $block
     * @return array{amount:string, currency:string, source:?string, calculated_at:?string}|null
     */
    public static function mrc($block): ?array
    {
        $mrc = is_array($block) ? ($block['mrc'] ?? null) : null;
        if (!is_array($mrc) || count($mrc) !== count(self::MRC_KEYS)
            || array_diff(self::MRC_KEYS, array_keys($mrc)) !== []
            || !self::isMoney($mrc['amount'], $mrc['currency'])
            || ($mrc['source'] !== null && (!is_string($mrc['source'])
                || trim($mrc['source']) === '' || strlen($mrc['source']) > 1024))
            || ($mrc['calculated_at'] !== null && !self::isUtcMoment($mrc['calculated_at']))) {
            return null;
        }

        // Fixed key order: the stored value is compared with ===.
        return [
            'amount' => $mrc['amount'],
            'currency' => $mrc['currency'],
            'source' => $mrc['source'],
            'calculated_at' => $mrc['calculated_at'],
        ];
    }

    /** Non-negative decimal string and an ISO code, never a float. */
    private static function isMoney($amount, $currency): bool
    {
        return is_string($amount) && preg_match('/^[0-9]{1,20}(?:\.[0-9]{1,8})?$/D', $amount) === 1
            && is_string($currency) && preg_match('/^[A-Z]{3}$/D', $currency) === 1;
    }

    private static function isUtcMoment($value): bool
    {
        if (!is_string($value)) {
            return false;
        }
        $moment = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $value, new \DateTimeZone('UTC'));

        return $moment !== false && $moment->format('Y-m-d\TH:i:s\Z') === $value;
    }

    /**
     * Offer details are auxiliary: a malformed value becomes null with an issue, the stock row stays.
     * Values are never truncated or rewritten, only accepted byte-exact or dropped.
     */
    private static function sanitizeDetails(array $row, array &$issues): array
    {
        $sku = $row['supplier_sku'];
        if ($sku !== null && (!is_string($sku)
            || !preg_match('/^.{0,' . self::SUPPLIER_SKU_MAX . '}$/Dsu', $sku))) {
            $issues[] = ['code' => 'invalid_supplier_sku', 'row_key' => $row['key']];
            $row['supplier_sku'] = null;
        }
        if ($row['offer_url'] !== null && !self::isOfferUrl($row['offer_url'])) {
            $issues[] = ['code' => 'invalid_offer_url', 'row_key' => $row['key']];
            $row['offer_url'] = null;
        }
        $purchase = $row['purchase'];
        if ($purchase !== null && (!is_array($purchase) || count($purchase) !== 2
            || !self::isMoney($purchase['amount'] ?? null, $purchase['currency'] ?? null))) {
            $issues[] = ['code' => 'invalid_purchase', 'row_key' => $row['key']];
            $row['purchase'] = null;
        }

        return $row;
    }

    /** Absolute http(s) address without userinfo, whitespace or control characters. */
    private static function isOfferUrl($url): bool
    {
        if (!is_string($url) || strlen($url) > self::OFFER_URL_MAX || preg_match('/[\x00-\x20\x7F]/', $url)
            || !preg_match('~^https?://([^/?#]*)~i', $url, $authority) || strpos($authority[1], '@') !== false) {
            return false;
        }
        $parts = parse_url($url);

        return is_array($parts) && ($parts['host'] ?? '') !== '' && !isset($parts['user']) && !isset($parts['pass']);
    }

    /**
     * Admin block view model: rows grouped by source in order of first appearance. Legacy rows
     * (6 keys) get null details so both formats render in one layout.
     *
     * @param array<int, array> $rows accepted rows
     * @return array<int, array{source:string, rows:array<int, array>}>
     */
    public static function displayGroups(array $rows): array
    {
        $groups = [];
        $index = [];
        foreach ($rows as $row) {
            $row += ['supplier_sku' => null, 'offer_url' => null, 'purchase' => null];
            $row['warehouse_label'] = $row['warehouse'] ?? 'По поставщику';
            $row['observed_label'] = !self::isUtcMoment($row['observed_at'])
                ? null : (new \DateTimeImmutable($row['observed_at']))->format('d.m.Y H:i');
            $row['purchase_label'] = is_array($row['purchase'])
                ? $row['purchase']['amount'] . ' ' . $row['purchase']['currency'] : null;
            $source = (string) $row['source'];
            if (!isset($index[$source])) {
                $index[$source] = count($groups);
                $groups[] = ['source' => $source, 'rows' => []];
            }
            $groups[$index[$source]]['rows'][] = $row;
        }

        return $groups;
    }

    /**
     * View model of the storefront staff block for one variant. Null means no data at all (no record,
     * or a record without rows and MRC). The template prints a dash for null; zero quantity stays "0",
     * zero purchase is a missing price. Rows without a single value and repeated offers are not shown.
     * Dates are Moscow time: the block is read by the shop staff. The admin card keeps its own labels.
     *
     * @param array{rows: array<int, array>, mrc: array|null}|null $block entry of VariantInventoryStore::blocksForVariants()
     * @return array{mrc: array{amount:?string, source:?string, calculated_at:?string}, groups: array<int, array{source:string, rows:array<int, array>}>}|null
     */
    public static function staffView(?array $block): ?array
    {
        $rows = (array) ($block['rows'] ?? []);
        $mrc = self::mrc(['mrc' => $block['mrc'] ?? null]);
        if ($rows === [] && $mrc === null) {
            return null;
        }

        $groups = self::displayGroups($rows);
        foreach ($groups as &$group) {
            $group['rows'] = self::staffRows($group['rows']);
        }
        unset($group);

        return [
            'mrc' => [
                'amount' => $mrc === null ? null : self::moneyLabel($mrc['amount'], $mrc['currency']),
                'source' => $mrc['source'] ?? null,
                'calculated_at' => self::moscowLabel($mrc['calculated_at'] ?? null),
            ],
            'groups' => $groups,
        ];
    }

    /** One line for a product list, for example "МРЦ 1 990 ₽, Supplier"; null without MRC. */
    public static function staffMrcLabel(?array $block): ?string
    {
        $mrc = self::mrc(['mrc' => $block['mrc'] ?? null]);

        return $mrc === null ? null : 'МРЦ ' . self::moneyLabel($mrc['amount'], $mrc['currency'])
            . ($mrc['source'] === null ? '' : ', ' . $mrc['source']);
    }

    /** @param array<int, array> $rows rows of one supplier from displayGroups() */
    private static function staffRows(array $rows): array
    {
        $result = [];
        $hasWarehouse = false;
        foreach ($rows as $row) {
            $row['supplier_sku'] = $row['supplier_sku'] === '' ? null : $row['supplier_sku'];
            if (is_array($row['purchase']) && trim($row['purchase']['amount'], '0.') === '') {
                $row['purchase'] = null;
            }
            $row['offer_url'] = is_string($row['offer_url']) && preg_match('~^https?://~i', $row['offer_url'])
                ? $row['offer_url'] : null;
            if ($row['supplier_sku'] === null && $row['quantity'] === null && $row['purchase'] === null
                && $row['observed_at'] === null && $row['offer_url'] === null) {
                continue;
            }
            $row['purchase_label'] = $row['purchase'] === null
                ? null : self::moneyLabel($row['purchase']['amount'], $row['purchase']['currency']);
            $row['quantity_label'] = $row['quantity'] === null ? null : (string) $row['quantity'];
            $row['observed_label'] = self::moscowLabel($row['observed_at']);
            $hasWarehouse = $hasWarehouse || $row['warehouse'] !== null;

            // Two supplier pages may carry one article with the same values: the freshest is shown.
            // Without an article only the page tells the offers apart.
            $same = json_encode([$row['warehouse'], $row['supplier_sku'], $row['quantity'], $row['purchase_label'],
                $row['supplier_sku'] === null ? $row['offer_url'] : null]);
            $seen = $result[$same] ?? null;
            if ($seen === null || (string) $row['observed_at'] > (string) $seen['observed_at']) {
                $row['offer_url'] = $row['offer_url'] ?? ($seen['offer_url'] ?? null);
                $result[$same] = $row;
            } elseif ($seen['offer_url'] === null) {
                $result[$same]['offer_url'] = $row['offer_url'];
            }
        }
        foreach ($result as &$row) {
            $row['warehouse_label'] = $row['warehouse'] ?? ($hasWarehouse ? 'Склад не указан' : null);
        }
        unset($row);

        return array_values($result);
    }

    private static function moscowLabel(?string $utc): ?string
    {
        return !self::isUtcMoment($utc) ? null : (new \DateTimeImmutable($utc))
            ->setTimezone(new \DateTimeZone('Europe/Moscow'))->format('d.m.Y H:i');
    }

    /** "486000.00" RUB reads as "486 000 ₽"; kopecks stay when they are not zero. String only, never a float. */
    private static function moneyLabel(string $amount, string $currency): string
    {
        [$whole, $fraction] = explode('.', $amount, 2) + [1 => ''];
        $whole = preg_replace('/\\B(?=(?:\\d{3})+$)/', "\u{00A0}", $whole);
        $fraction = rtrim($fraction, '0') === '' ? '' : ',' . str_pad($fraction, 2, '0');

        return $whole . $fraction . "\u{00A0}" . ($currency === 'RUB' ? '₽' : $currency);
    }
}
