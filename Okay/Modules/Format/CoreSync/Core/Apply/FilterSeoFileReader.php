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
        $decoded = fopen('php://temp', 'w+b');
        if ($decoded === false) {
            return $fail(null);
        }

        $rows = [];
        $seen = [];
        $previous = null;
        try {
            if (!$this->decodeGzip($path, $decoded) || !rewind($decoded)) {
                return $fail(null);
            }
            while (($raw = fgets($decoded)) !== false) {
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
            if (!feof($decoded)) {
                return $fail(null);
            }
        } finally {
            fclose($decoded);
        }
        if (!is_int($spec['rows'] ?? null) || count($rows) !== $spec['rows']) {
            return $fail(null);
        }

        return ['error' => null, 'rows' => $rows];
    }

    /**
     * gzopen пропускает незапакованный вход и частично декодирует обрезанный gzip. Для файла,
     * отсутствие строк в котором означает удаление, каждый member должен пройти проверку CRC/ISIZE.
     *
     * @param resource $decoded
     */
    private function decodeGzip(string $path, $decoded): bool
    {
        $input = @fopen($path, 'rb');
        if ($input === false) {
            return false;
        }

        $decoder = null;
        $completed = false;
        try {
            while (!feof($input)) {
                $chunk = fread($input, 8192);
                if ($chunk === false) {
                    return false;
                }
                while ($chunk !== '') {
                    if ($decoder === null) {
                        $decoder = inflate_init(ZLIB_ENCODING_GZIP);
                        if ($decoder === false) {
                            return false;
                        }
                    }

                    $previousLength = inflate_get_read_len($decoder);
                    $output = @inflate_add($decoder, $chunk, ZLIB_SYNC_FLUSH);
                    $consumed = inflate_get_read_len($decoder) - $previousLength;
                    if ($output === false || $consumed <= 0 || fwrite($decoded, $output) !== strlen($output)) {
                        return false;
                    }
                    $chunk = substr($chunk, $consumed);
                    if (inflate_get_status($decoder) === ZLIB_STREAM_END) {
                        $completed = true;
                        $decoder = null;
                    }
                }
            }

            return $completed && $decoder === null;
        } finally {
            fclose($input);
        }
    }
}
