<?php

namespace Okay\Modules\Format\CoreSync\Core\Apply;

use Okay\Modules\Format\CoreSync\Core\Contract;

/**
 * Блок stats.filter_seo отчёта применения (контракт filter-seo/v1, apply-report.schema.json и README
 * раздел 9). Каждая полученная строка попадает ровно в один счётчик исхода; deleted и released считают
 * свои записи без строки и в received не входят. Issues: справочные adopted и released первыми,
 * не больше 50, полный счёт в issues_total.
 */
class FilterSeoReport
{
    const FILE_LANDINGS = 'landings';
    const FILE_META = 'meta';
    const MAX_ISSUES = 50;
    const REFERENCE_CODES = ['adopted', 'released'];

    /** @var array<string, array<string, int>> */
    private $counters = [
        self::FILE_LANDINGS => [
            'received' => 0, 'created' => 0, 'updated' => 0, 'unchanged' => 0, 'adopted' => 0,
            'disabled' => 0, 'skipped' => 0, 'failed' => 0, 'deleted' => 0, 'released' => 0,
        ],
        self::FILE_META => [
            'received' => 0, 'created' => 0, 'updated' => 0, 'unchanged' => 0,
            'disabled' => 0, 'skipped' => 0, 'failed' => 0, 'deleted' => 0,
        ],
    ];

    /** @var array<int, array{file:string, external_id:?string, code:string, ref:?string}> */
    private $issues = [];

    public function add(string $file, string $counter, int $by = 1): void
    {
        $this->counters[$file][$counter] += $by;
    }

    public function failOutstandingRows(string $file): void
    {
        $counts = $this->counters[$file];
        $outcomes = array_diff_key($counts, array_flip(['received', 'deleted', 'released']));
        $this->add($file, 'failed', $counts['received'] - array_sum($outcomes));
    }

    public function issue(string $file, ?string $externalId, string $code, ?string $ref = null): void
    {
        if ($ref !== null && mb_strlen($ref, 'UTF-8') > 255) {
            $ref = mb_substr($ref, 0, 255, 'UTF-8');
        }
        $this->issues[] = ['file' => $file, 'external_id' => $externalId, 'code' => $code, 'ref' => $ref];
    }

    public function hasFailures(): bool
    {
        if ($this->counters[self::FILE_LANDINGS]['failed'] > 0 || $this->counters[self::FILE_META]['failed'] > 0) {
            return true;
        }
        foreach ($this->issues as $issue) {
            if ($issue['code'] === 'write_failed'
                || ($issue['external_id'] === null && $issue['code'] === FilterSeoRowValidator::CODE_INVALID_ROW)) {
                return true;
            }
        }

        return false;
    }

    /** Keep ownership changes from the earlier pass, even beyond the serialized issue limit. */
    public function retainReferenceEvents(self $earlier): void
    {
        $events = [];
        foreach ($this->issues as $issue) {
            if (in_array($issue['code'], self::REFERENCE_CODES, true)) {
                $events[$issue['file']][$issue['code']][$issue['external_id']] = true;
            }
        }
        foreach ($earlier->issues as $issue) {
            $file = $issue['file'];
            $code = $issue['code'];
            $id = $issue['external_id'];
            if (!in_array($code, self::REFERENCE_CODES, true) || isset($events[$file][$code][$id])) {
                continue;
            }
            $events[$file][$code][$id] = true;
            $this->issues[] = $issue;
            if ($file === self::FILE_LANDINGS && $code === 'released') {
                $this->add($file, 'released');
            }
        }
    }

    /** Identical snapshot replay: retain writes whose rows are unchanged in the second pass. */
    public function retainSuccessfulPass(self $earlier): void
    {
        foreach ($this->counters as $file => &$counts) {
            foreach (['created', 'updated', 'adopted'] as $outcome) {
                if (!isset($counts[$outcome])) { continue; }
                $carry = min($counts['unchanged'], $earlier->counters[$file][$outcome]);
                $counts[$outcome] += $carry;
                $counts['unchanged'] -= $carry;
            }
            $counts['deleted'] += $earlier->counters[$file]['deleted'];
        }
        unset($counts);
        $this->retainReferenceEvents($earlier);
    }

    /** @return array<string, mixed> значение stats.filter_seo */
    public function toArray(): array
    {
        $groups = array_fill_keys(self::REFERENCE_CODES, []);
        $other = [];
        foreach ($this->issues as $issue) {
            if (isset($groups[$issue['code']])) {
                $groups[$issue['code']][] = $issue;
            } else {
                $other[] = $issue;
            }
        }
        $ordered = array_merge($groups['adopted'], $groups['released'], $other);

        return [
            'version'      => Contract::FILTER_SEO_VERSION,
            'landings'     => $this->counters[self::FILE_LANDINGS],
            'meta'         => $this->counters[self::FILE_META],
            'issues'       => array_slice($ordered, 0, self::MAX_ISSUES),
            'issues_total' => count($ordered),
        ];
    }
}
