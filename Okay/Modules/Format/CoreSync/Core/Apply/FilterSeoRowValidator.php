<?php

namespace Okay\Modules\Format\CoreSync\Core\Apply;

/**
 * Проверка строк filter-landings / filter-meta по контракту filter_seo 1.0.0 (b2bCRM
 * docs/contracts/satellite/filter-seo/v1: схемы filter-landing / filter-meta и README раздел 3).
 *
 * Только ошибки строки: схема (включая форму контейнеров, порядок условий и истории, хэш строки),
 * HTML длиннее 61440 байт (text_too_long, проверяется раньше схемы), язык сайта без перевода в строке.
 * Ошибки файла (порядок и дубли external_id, sha256) проверяет {@see FilterSeoFileReader}.
 *
 * Чистая функция над строкой и списком языков сайта, без БД.
 */
class FilterSeoRowValidator
{
    const CODE_INVALID_ROW = 'invalid_row';
    const CODE_TEXT_TOO_LONG = 'text_too_long';

    const HTML_MAX_BYTES = 61440;
    const ID_PATTERN = '/\A[1-9][0-9]*\z/';
    const SLUG_PATTERN = '/\A[a-z0-9](?:[a-z0-9-]{0,118}[a-z0-9])?\z/';
    const ROBOTS = ['index,follow', 'noindex,follow', 'noindex,nofollow'];
    const DISABLED_REASONS = ['manual', 'few_products', 'invalid'];
    const META_TYPES = ['brand', 'feature', 'brand_feature', 'feature_feature'];
    /** Переменные меты пересечения: только эти восемь (README раздел 5). */
    const META_VARIABLES = [
        'category', 'category_h1', 'sitename', 'brand', 'feature_name', 'feature_val', 'feature_name_2', 'feature_val_2',
    ];

    const LANDING_KEYS = [
        'category_external_id', 'brand_external_id', 'conditions', 'slug', 'redirect_from', 'position',
        'enabled', 'disabled_reason', 'visible_products', 'robots', 'adopt_existing', 'translations',
    ];
    const LANDING_TRANSLATION_KEYS = [
        'language', 'name', 'h1', 'meta_title', 'meta_description', 'meta_keywords', 'annotation_html', 'description_html',
    ];
    const META_KEYS = [
        'category_external_id', 'type', 'feature_external_id', 'second_feature_external_id',
        'enabled', 'disabled_reason', 'robots', 'translations',
    ];
    const META_TRANSLATION_KEYS = [
        'language', 'h1', 'meta_title', 'meta_description', 'meta_keywords', 'annotation_html', 'description_html',
    ];
    const HTML_FIELDS = ['annotation_html', 'description_html'];

    /**
     * @param array<string, mixed> $line строка, декодированная в массив
     * @param mixed $native та же строка, декодированная объектами (форма контейнеров JSON)
     * @param array<int, string> $siteLanguages href_lang языков сайта
     * @return array{code:string, ref:?string}|null null — строка годна
     */
    public function landingError(array $line, $native, array $siteLanguages): ?array
    {
        return $this->check($line, $native, $siteLanguages, false);
    }

    /**
     * @param array<string, mixed> $line
     * @param mixed $native
     * @param array<int, string> $siteLanguages
     * @return array{code:string, ref:?string}|null
     */
    public function metaError(array $line, $native, array $siteLanguages): ?array
    {
        return $this->check($line, $native, $siteLanguages, true);
    }

    /**
     * sha256 канонического data, как App\Channels\Satellite\CanonicalHash ядра: ассоциативные ключи
     * рекурсивно по порядку, списки как есть, JSON без экранирования юникода и слешей.
     *
     * @param array<mixed> $data
     */
    public static function canonicalHash(array $data): string
    {
        return hash('sha256', (string) json_encode(self::canonicalize($data), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /** Сравнение номеров-строк как чисел (без переполнения int). */
    public static function compareIds(string $a, string $b): int
    {
        if (strlen($a) !== strlen($b)) {
            return strlen($a) <=> strlen($b);
        }

        return strcmp($a, $b) <=> 0;
    }

    public static function isId($value): bool
    {
        return is_string($value) && preg_match(self::ID_PATTERN, $value) === 1;
    }

    /**
     * @param mixed $value
     * @return mixed
     */
    private static function canonicalize($value)
    {
        if (!is_array($value)) {
            return $value;
        }
        if ($value === [] || array_keys($value) === range(0, count($value) - 1)) {
            return array_map([self::class, 'canonicalize'], $value);
        }
        ksort($value, SORT_STRING);
        $out = [];
        foreach ($value as $key => $item) {
            $out[$key] = self::canonicalize($item);
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $line
     * @param mixed $native
     * @param array<int, string> $siteLanguages
     * @return array{code:string, ref:?string}|null
     */
    private function check(array $line, $native, array $siteLanguages, bool $meta): ?array
    {
        // 1. Длина HTML в байтах — раньше схемы: длинный текст всегда text_too_long.
        $translations = $line['data']['translations'] ?? null;
        if (is_array($translations)) {
            foreach ($translations as $translation) {
                foreach (self::HTML_FIELDS as $field) {
                    if (is_array($translation) && is_string($translation[$field] ?? null)
                        && strlen($translation[$field]) > self::HTML_MAX_BYTES) {
                        return ['code' => self::CODE_TEXT_TOO_LONG, 'ref' => $field];
                    }
                }
            }
        }

        // 2. Схема строки, форма контейнеров и хэш.
        $valid = $meta ? $this->metaShapeValid($line, $native) : $this->landingShapeValid($line, $native);
        if (!$valid || self::canonicalHash($line['data']) !== $line['hash']) {
            return ['code' => self::CODE_INVALID_ROW, 'ref' => null];
        }

        // 3. Язык сайта без перевода в строке — ошибка строки; лишний язык строки пропускается позже.
        $languages = array_column($line['data']['translations'], 'language');
        foreach ($siteLanguages as $siteLanguage) {
            if (!in_array($siteLanguage, $languages, true)) {
                return ['code' => self::CODE_INVALID_ROW, 'ref' => null];
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $line
     * @param mixed $native
     */
    private function lineShapeValid(array $line, $native, array $dataKeys): bool
    {
        return is_object($native) && is_object($native->data ?? null)
            && $this->exactKeys($line, ['external_id', 'hash', 'data'])
            && self::isId($line['external_id'])
            && is_string($line['hash']) && preg_match('/\A[0-9a-f]{64}\z/', $line['hash']) === 1
            && is_array($line['data']) && $this->exactKeys($line['data'], $dataKeys);
    }

    /**
     * @param array<string, mixed> $line
     * @param mixed $native
     */
    private function landingShapeValid(array $line, $native): bool
    {
        if (!$this->lineShapeValid($line, $native, self::LANDING_KEYS)) {
            return false;
        }
        $d = $line['data'];
        $n = $native->data;
        if (!self::isId($d['category_external_id'])
            || ($d['brand_external_id'] !== null && !self::isId($d['brand_external_id']))
            || !is_string($d['slug']) || preg_match(self::SLUG_PATTERN, $d['slug']) !== 1
            || !is_int($d['position']) || $d['position'] < 0
            || !is_int($d['visible_products']) || $d['visible_products'] < 0
            || !is_bool($d['adopt_existing'])
            || !in_array($d['robots'], self::ROBOTS, true)
            || !$this->enabledReasonValid($d['enabled'], $d['disabled_reason'])) {
            return false;
        }

        // conditions: 0-3 свойства по возрастанию без повторов, в каждом 1-20 значений по возрастанию.
        if (!is_array($n->conditions) || !is_array($d['conditions']) || count($d['conditions']) > 3) {
            return false;
        }
        $previousFeature = null;
        foreach ($d['conditions'] as $i => $condition) {
            if (!is_object($n->conditions[$i] ?? null) || !is_array($condition)
                || !$this->exactKeys($condition, ['feature_external_id', 'value_external_ids'])
                || !self::isId($condition['feature_external_id'])
                || ($previousFeature !== null && self::compareIds($previousFeature, $condition['feature_external_id']) >= 0)
                || !is_array($n->conditions[$i]->value_external_ids)
                || !$this->ascendingIds($condition['value_external_ids'], 1, 20)) {
                return false;
            }
            $previousFeature = $condition['feature_external_id'];
        }
        if ($d['brand_external_id'] === null && $d['conditions'] === []) {
            return false;
        }

        // redirect_from: до 20 адресов по алфавиту без повторов, тот же шаблон.
        if (!is_array($n->redirect_from) || !is_array($d['redirect_from']) || count($d['redirect_from']) > 20) {
            return false;
        }
        $previous = null;
        foreach ($d['redirect_from'] as $slug) {
            if (!is_string($slug) || preg_match(self::SLUG_PATTERN, $slug) !== 1
                || ($previous !== null && strcmp($previous, $slug) >= 0)) {
                return false;
            }
            $previous = $slug;
        }

        return $this->translationsValid($d['translations'], $n->translations, self::LANDING_TRANSLATION_KEYS,
            static function (string $field, string $value): bool {
                $length = mb_strlen($value, 'UTF-8');
                switch ($field) {
                    case 'name':
                        return $length >= 1 && $length <= 255;
                    case 'h1':
                        return $length >= 1 && $length <= 512;
                    case 'annotation_html':
                    case 'description_html':
                        return $length <= self::HTML_MAX_BYTES;
                    default:
                        return $length <= 512;
                }
            });
    }

    /**
     * @param array<string, mixed> $line
     * @param mixed $native
     */
    private function metaShapeValid(array $line, $native): bool
    {
        if (!$this->lineShapeValid($line, $native, self::META_KEYS)) {
            return false;
        }
        $d = $line['data'];
        $first = $d['feature_external_id'];
        $second = $d['second_feature_external_id'];
        if (($d['category_external_id'] !== null && !self::isId($d['category_external_id']))
            || !in_array($d['type'], self::META_TYPES, true)
            || ($first !== null && !self::isId($first))
            || ($second !== null && !self::isId($second))
            || !in_array($d['robots'], self::ROBOTS, true)
            || !$this->enabledReasonValid($d['enabled'], $d['disabled_reason'])) {
            return false;
        }
        switch ($d['type']) {
            case 'brand':
                if ($first !== null || $second !== null) {
                    return false;
                }
                break;
            case 'feature':
            case 'brand_feature':
                if ($second !== null) {
                    return false;
                }
                break;
            default: // feature_feature: второе только при первом и не равно ему
                if (($first === null && $second !== null) || ($second !== null && $second === $first)) {
                    return false;
                }
        }

        return $this->translationsValid($d['translations'], $native->data->translations, self::META_TRANSLATION_KEYS,
            function (string $field, string $value): bool {
                $max = in_array($field, self::HTML_FIELDS, true) ? self::HTML_MAX_BYTES : 512;

                return mb_strlen($value, 'UTF-8') <= $max && $this->variablesAllowed($value);
            });
    }

    /**
     * @param mixed $translations
     * @param mixed $native
     * @param array<int, string> $keys
     * @param callable(string, string):bool $fieldValid
     */
    private function translationsValid($translations, $native, array $keys, callable $fieldValid): bool
    {
        if (!is_array($native) || !is_array($translations) || $translations === []) {
            return false;
        }
        $seen = [];
        foreach ($translations as $i => $translation) {
            if (!is_object($native[$i] ?? null) || !is_array($translation) || !$this->exactKeys($translation, $keys)) {
                return false;
            }
            foreach ($keys as $field) {
                if (!is_string($translation[$field])) {
                    return false;
                }
                if ($field === 'language') {
                    if ($translation[$field] === '' || isset($seen[$translation[$field]])) {
                        return false;
                    }
                    $seen[$translation[$field]] = true;
                    continue;
                }
                if (!$fieldValid($field, $translation[$field])) {
                    return false;
                }
            }
        }

        return true;
    }

    /** Любое `{$` в тексте обязано открывать одну из восьми переменных. */
    private function variablesAllowed(string $value): bool
    {
        $offset = 0;
        while (($pos = strpos($value, '{$', $offset)) !== false) {
            $ok = false;
            foreach (self::META_VARIABLES as $name) {
                $token = '{$' . $name . '}';
                if (substr_compare($value, $token, $pos, strlen($token)) === 0) {
                    $ok = true;
                    break;
                }
            }
            if (!$ok) {
                return false;
            }
            $offset = $pos + 2;
        }

        return true;
    }

    /**
     * @param mixed $enabled
     * @param mixed $reason
     */
    private function enabledReasonValid($enabled, $reason): bool
    {
        if ($enabled === true) {
            return $reason === null;
        }

        return $enabled === false && in_array($reason, self::DISABLED_REASONS, true);
    }

    /**
     * @param mixed $values
     */
    private function ascendingIds($values, int $min, int $max): bool
    {
        if (!is_array($values) || count($values) < $min || count($values) > $max
            || array_keys($values) !== range(0, count($values) - 1)) {
            return false;
        }
        $previous = null;
        foreach ($values as $value) {
            if (!self::isId($value) || ($previous !== null && self::compareIds($previous, $value) >= 0)) {
                return false;
            }
            $previous = $value;
        }

        return true;
    }

    /**
     * @param array<mixed> $data
     * @param array<int, string> $keys
     */
    private function exactKeys(array $data, array $keys): bool
    {
        $actual = array_keys($data);
        sort($actual, SORT_STRING);
        sort($keys, SORT_STRING);

        return $actual === $keys;
    }
}
