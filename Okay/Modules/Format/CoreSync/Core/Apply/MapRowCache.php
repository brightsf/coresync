<?php

namespace Okay\Modules\Format\CoreSync\Core\Apply;

/**
 * Строки одного типа карты владения, прочитанные одним запросом. Отвечает только тогда, когда ответ
 * доказан прочитанным; в остальных случаях строку решает база (см. MapGateway::find()).
 */
final class MapRowCache
{
    /**
     * Символы, которые все сравнения MySQL без регистра различают между собой (кроме регистра букв).
     * Вне набора (пробел в хвосте, диакритика, кириллица) две разные строки могут оказаться одним ключом.
     */
    const COMPARABLE_KEY = '/^[A-Za-z0-9:._\/-]+$/D';

    /** @var array<int|string, object> external_id => строка */
    private $rows = [];
    /** @var array<int, array<int|string, bool>> local_id => external_id => true */
    private $byLocalId = [];
    /** @var array<int|string, bool> ключи в нижнем регистре: занятые сейчас или занятые раньше */
    private $folded = [];
    /** @var bool среди ключей есть несравнимый */
    private $opaque = false;
    /** @var array<int|string, bool> external_id => запись изменила строку, перечитать */
    private $stale = [];

    /** @param array<int, object> $rows */
    public function __construct(array $rows)
    {
        foreach ($rows as $row) {
            $this->remember($row);
        }
    }

    /** @return object|null */
    public function get(string $externalId)
    {
        return isset($this->rows[$externalId]) ? clone $this->rows[$externalId] : null;
    }

    /** Строки точно нет: ни сама запись, ни отличие регистром или сравнением базы её не дают. */
    public function provesAbsent(string $externalId): bool
    {
        return !$this->opaque && !isset($this->folded[strtolower($externalId)])
            && preg_match(self::COMPARABLE_KEY, $externalId) === 1;
    }

    /** @return array<int, object> в порядке id, как отдаёт запрос */
    public function byLocalId(int $localId): array
    {
        $rows = [];
        foreach ($this->byLocalId[$localId] ?? [] as $externalId => $present) {
            $rows[] = clone $this->rows[$externalId];
        }
        usort($rows, static function ($a, $b): int {
            return (int) $a->id <=> (int) $b->id;
        });

        return $rows;
    }

    /** @return array<int|string, object> */
    public function all(): array
    {
        return $this->rows;
    }

    public function isStale(string $externalId): bool
    {
        return isset($this->stale[$externalId]);
    }

    /** @return array<int, string> */
    public function staleKeys(): array
    {
        return array_map('strval', array_keys($this->stale));
    }

    /** Строка перечитана из базы после записи. */
    public function refresh(string $externalId, $row): void
    {
        $this->forget($externalId);
        unset($this->stale[$externalId]);
        if ($row !== null && (string) $row->external_id === $externalId) {
            $this->remember($row);
        }
    }

    public function forget(string $externalId): void
    {
        $row = $this->rows[$externalId] ?? null;
        if ($row !== null) {
            unset($this->rows[$externalId], $this->byLocalId[(int) $row->local_id][$externalId]);
        }
        $this->stale[$externalId] = true;
        $this->fold($externalId);
    }

    /** @param object $row */
    private function remember($row): void
    {
        $externalId = (string) $row->external_id;
        $this->rows[$externalId] = clone $row;
        if (($row->local_id ?? null) !== null) {
            $this->byLocalId[(int) $row->local_id][$externalId] = true;
        }
        $this->fold($externalId);
    }

    private function fold(string $externalId): void
    {
        $this->folded[strtolower($externalId)] = true;
        $this->opaque = $this->opaque || preg_match(self::COMPARABLE_KEY, $externalId) !== 1;
    }
}
