<?php

declare(strict_types=1);

namespace Okay\Modules\Format\CoreSync\Core;

/** Journal rows in the words of the admin page. Times are Moscow time, storage is UTC. */
final class ChangeJournalView
{
    public const KINDS = [
        ChangeJournal::PRICE => 'Цена',
        ChangeJournal::OLD_PRICE => 'Старая цена',
        ChangeJournal::CURRENCY => 'Валюта цены',
        ChangeJournal::STOCK => 'Остаток на сайте',
        ChangeJournal::MRC => 'МРЦ',
        ChangeJournal::PURCHASE => 'Закупка',
        ChangeJournal::SUPPLIER_STOCK => 'Остаток поставщика',
        ChangeJournal::OFFER_ADDED => 'Появился поставщик или склад',
        ChangeJournal::OFFER_REMOVED => 'Пропал поставщик или склад',
        ChangeJournal::VISIBLE => 'Показ товара',
        ChangeJournal::VARIANT_CREATED => 'Вариант создан',
    ];

    private const INVENTORY = [ChangeJournal::PURCHASE, ChangeJournal::SUPPLIER_STOCK, ChangeJournal::OFFER_ADDED, ChangeJournal::OFFER_REMOVED];

    /**
     * @param array<int, object> $rows
     * @param array<int, string> $names product names by ID; a deleted product has none
     * @param array<string, string> $currencies currency codes by ID
     * @return array<int, array<string, mixed>>
     */
    public static function rows(array $rows, array $names, array $currencies): array
    {
        return array_map(static function ($row) use ($names, $currencies): array {
            $kind = (string) $row->kind;
            $productId = (int) $row->product_id;

            return [
                'time' => self::moscow((string) $row->created),
                'version' => (int) $row->snapshot_version,
                'product_id' => isset($names[$productId]) ? $productId : 0,
                'product' => $names[$productId] ?? 'Товар удалён',
                'sku' => (string) $row->sku,
                'kind' => self::KINDS[$kind] ?? $kind,
                'old' => self::value($kind, $row->old_value, $currencies),
                'new' => self::value($kind, $row->new_value, $currencies),
                'supplier' => (string) $row->supplier,
                'warehouse' => $row->warehouse === null && in_array($kind, self::INVENTORY, true) ? 'По поставщику' : (string) $row->warehouse,
            ];
        }, $rows);
    }

    public static function moscow(string $utc): string
    {
        return (new \DateTimeImmutable($utc, new \DateTimeZone('UTC')))
            ->setTimezone(new \DateTimeZone('Europe/Moscow'))->format('d.m.Y H:i');
    }

    private static function value(string $kind, ?string $value, array $currencies): string
    {
        if ($kind === ChangeJournal::STOCK && $value === null) {
            return 'всегда в наличии';
        }
        if ($value === null) {
            return 'нет';
        }
        if ($kind === ChangeJournal::VISIBLE) {
            return $value === '1' ? 'показан' : 'скрыт';
        }
        if ($kind === ChangeJournal::CURRENCY) {
            return $currencies[$value] ?? $value;
        }
        if (in_array($kind, [ChangeJournal::PRICE, ChangeJournal::OLD_PRICE, ChangeJournal::VARIANT_CREATED, ChangeJournal::MRC, ChangeJournal::PURCHASE], true)
            && preg_match('/^(\d+)(\.\d+)?( [A-Z]{3})?$/D', $value, $part)) {
            $label = preg_replace('/\B(?=(\d{3})+$)/', ' ', $part[1])
                . ($part[2] ?? '' ? ',' . str_pad(substr($part[2], 1), 2, '0') : '') . str_replace(' RUB', ' ₽', $part[3] ?? '');

            return str_replace(' ', "\u{00A0}", $label); // a sum never breaks across lines
        }

        return $value;
    }
}
