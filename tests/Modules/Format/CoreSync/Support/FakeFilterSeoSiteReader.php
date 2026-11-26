<?php

namespace Tests\Modules\Format\CoreSync\Support;

use Okay\Modules\Format\CoreSync\Core\Apply\FilterSeoSiteReader;

/**
 * Сайт для FilterSeoApplier без БД: языки и "свойство в фильтре категории" задаются тестом.
 */
class FakeFilterSeoSiteReader extends FilterSeoSiteReader
{
    /** @var array<string, int> */
    public $languages;
    /** @var array<int, bool> местный id свойства => не в фильтре */
    public $notFilterable = [];
    /** @var \Throwable|null */
    public $languagesError;

    /** @param array<string, int> $languages */
    public function __construct(array $languages = ['ru' => 1, 'uk' => 2])
    {
        $this->languages = $languages;
    }

    public function languages(): array
    {
        if ($this->languagesError !== null) {
            throw $this->languagesError;
        }

        return $this->languages;
    }

    public function featureFilterable(int $featureId, int $categoryId): bool
    {
        return empty($this->notFilterable[$featureId]);
    }

    public function reset(): void
    {
    }
}
