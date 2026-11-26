<?php

namespace Okay\Modules\Format\CoreSync\Core\Apply;

use Okay\Modules\Format\CoreSync\Core\StagedSnapshotFile;

/**
 * Чтение одного файла filter_seo целиком с проверками уровня файла (контракт filter-seo/v1, README
 * раздел 3): байты и sha256 по манифесту, читаемость gzip и JSON каждой строки, `external_id` у каждой
 * строки, порядок по возрастанию как чисел, отсутствие дублей, число строк = files[].rows.
 * Любое нарушение = ошибка всего файла: ни одна строка не применяется.
 *
 * Файлы SEO фильтра небольшие (записи канала), поэтому строки держатся в памяти: проверка файла
 * обязана закончиться раньше записи первой строки.
 */
class FilterSeoFileReader
{
    /**
     * @param array<string, mixed> $spec запись manifest.files (name, sha256, bytes, rows)
     * @return array{error: array{ref:?string}|null, rows: array<int, array{line: array<string, mixed>, native: mixed}>}
     */
    public function read(string $path, array $spec): array
    {
        $fail = static function (?string $ref): array {
            return ['error' => ['ref' => $ref], 'rows' => []];
        };
        $expected = strtolower((string) ($spec['sha256'] ?? ''));
        if ($expected === '' || !StagedSnapshotFile::matches($path, $expected, $spec)) {
            return $fail(null);
        }
        $gz = @gzopen($path, 'rb');
        if ($gz === false) {
            return $fail(null);
        }

        $rows = [];
        $seen = [];
        $previous = null;
        try {
            while (($raw = gzgets($gz)) !== false) {
                $trimmed = trim($raw);
                if ($trimmed === '') {
                    continue;
                }
                $line = json_decode($trimmed, true);
                $native = json_decode($trimmed);
                if (!is_array($line) || !is_object($native)) {
                    return $fail(null);
                }
                $externalId = $line['external_id'] ?? null;
                if (!FilterSeoRowValidator::isId($externalId)) {
                    return $fail(null);
                }
                if (isset($seen[$externalId])) {
                    return $fail($externalId);
                }
                if ($previous !== null && FilterSeoRowValidator::compareIds($previous, $externalId) > 0) {
                    return $fail($externalId);
                }
                $seen[$externalId] = true;
                $previous = $externalId;
                $rows[] = ['line' => $line, 'native' => $native];
            }
            if (!gzeof($gz)) {
                return $fail(null);
            }
        } finally {
            gzclose($gz);
        }
        if (!is_int($spec['rows'] ?? null) || count($rows) !== $spec['rows']) {
            return $fail(null);
        }

        return ['error' => null, 'rows' => $rows];
    }
}
