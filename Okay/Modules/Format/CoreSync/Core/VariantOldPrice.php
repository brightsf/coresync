<?php

namespace Okay\Modules\Format\CoreSync\Core;

/**
 * Поле old_price строки варианта V5 (variant_old_price 1.0.0, b2bCRM
 * docs/contracts/satellite/variant-old-price/v1/old-price.schema.json и README раздел 3).
 *
 * Ключа нет: старую цену витрины не трогать. Объект: записать amount в compare_price. null: стереть.
 * Удержание цены (price_action hold) старую цену не несёт; если ключ всё же пришёл, он не применяется,
 * как и цена. Неверная форма или валюта, не равная валюте price этой строки, = ошибка строки: вариант
 * не применяется, файл и соседние варианты применяются. Допуск самого ключа (есть ли ключ манифеста)
 * проверяет ProductV5Validator, это ошибка файла.
 */
final class VariantOldPrice
{
    const ACTION_ABSENT = 'absent';
    const ACTION_SET = 'set';
    const ACTION_CLEAR = 'clear';
    const ACTION_INVALID = 'invalid';

    /** Коды ошибок строки (issue в журнале прогона, счётчик errors отчёта). */
    const ISSUE_INVALID = 'old_price_invalid';
    const ISSUE_CURRENCY = 'old_price_currency_mismatch';

    /** Схема контракта: положительная десятичная строка без знака, ноль не шлётся никогда. */
    const AMOUNT_PATTERN = '/\A(?!0+(?:\.0+)?\z)[0-9]+(?:\.[0-9]+)?\z/';
    const CURRENCY_PATTERN = '/\A[A-Z]{3}\z/';

    /**
     * @param array<string, mixed> $variant строка варианта как в пакете
     * @return array{action: string, amount?: string, code?: string}
     */
    public static function resolve(array $variant): array
    {
        if (!array_key_exists(Contract::VARIANT_OLD_PRICE_FIELD, $variant)
            || ($variant['price_action'] ?? null) === Contract::FULL_VARIANT_PRICE_HOLD) {
            return ['action' => self::ACTION_ABSENT];
        }
        $value = $variant[Contract::VARIANT_OLD_PRICE_FIELD];
        if ($value === null) {
            return ['action' => self::ACTION_CLEAR];
        }
        $keys = is_array($value) ? array_keys($value) : [];
        sort($keys, SORT_STRING);
        if ($keys !== ['amount', 'currency']
            || !is_string($value['amount']) || preg_match(self::AMOUNT_PATTERN, $value['amount']) !== 1
            || !is_string($value['currency']) || preg_match(self::CURRENCY_PATTERN, $value['currency']) !== 1) {
            return ['action' => self::ACTION_INVALID, 'code' => self::ISSUE_INVALID];
        }
        $price = $variant['price'] ?? null;
        if (!is_array($price) || !is_string($price['currency'] ?? null) || $price['currency'] !== $value['currency']) {
            return ['action' => self::ACTION_INVALID, 'code' => self::ISSUE_CURRENCY];
        }

        return ['action' => self::ACTION_SET, 'amount' => $value['amount']];
    }

    /**
     * Часть отпечатка варианта: только при наличии ключа в строке (снимок без поля даёт прежний
     * отпечаток). Удержание цены поле не применяет и в отпечаток его не берёт.
     *
     * @param array<string, mixed> $variant
     * @return array{present: bool, value?: array{amount: string, currency: string}|null}
     */
    public static function hashPart(array $variant): array
    {
        if (!array_key_exists(Contract::VARIANT_OLD_PRICE_FIELD, $variant)
            || ($variant['price_action'] ?? null) === Contract::FULL_VARIANT_PRICE_HOLD) {
            return ['present' => false];
        }
        $value = $variant[Contract::VARIANT_OLD_PRICE_FIELD];

        return ['present' => true, 'value' => is_array($value)
            ? ['amount' => (string) ($value['amount'] ?? ''), 'currency' => (string) ($value['currency'] ?? '')]
            : null];
    }
}
