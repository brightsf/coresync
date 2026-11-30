<?php

namespace Okay\Modules\Format\CoreSync\Core\Apply;

use Okay\Core\Config;
use Okay\Core\Database;
use Okay\Core\EntityFactory;
use Okay\Core\Modules\Modules;
use Okay\Core\QueryFactory;
use Okay\Core\ServiceLocator;
use Okay\Core\Settings;
use Okay\Entities\FeaturesEntity;
use Okay\Modules\Format\CoreSync\Core\Exceptions\ManifestException;
use Okay\Modules\Format\CoreSync\Core\ProductContentLanguageCatalog;
use Okay\Modules\Format\SeoFilter\Entities\SeoFilterEntity;
use Okay\Modules\Format\SeoFilter\Init\Init as SeoFilterInit;

/**
 * Чтения сайта для FilterSeoApplier. Все изменения SeoFilter остаются за его ExchangeApi.
 * Отдельный класс позволяет проверять применение без БД.
 */
class FilterSeoSiteReader
{
    /** @var EntityFactory */
    private $entityFactory;
    /** @var ProductContentLanguageCatalog */
    private $languages;
    /** @var array<int, array<int, bool>> feature_id => category_id => true */
    private $featureCategories = [];
    /** @var array<int, bool> */
    private $inFilter = [];
    private $visible = [];

    private $categoryFeatureSettings;
    private $modules;
    private $config;
    private $settings;
    private $nativeCategoryFlags = [];

    public function __construct(
        EntityFactory $entityFactory,
        ProductContentLanguageCatalog $languages,
        ?CategoryFeatureSettingsResolver $categoryFeatureSettings = null,
        ?Modules $modules = null,
        ?Config $config = null,
        ?Settings $settings = null
    ) {
        $this->entityFactory = $entityFactory;
        $this->languages = $languages;
        $this->categoryFeatureSettings = $categoryFeatureSettings;
        $this->modules = $modules;
        $this->config = $config;
        $this->settings = $settings;
    }

    /** @return array<string, int> href_lang => id языка сайта */
    public function languages(): array
    {
        return $this->languages->localIdsByHrefLang();
    }

    /**
     * Свойство строит адрес фильтра категории: отмечено "в фильтре" и привязано к категории.
     */
    public function featureFilterable(int $featureId, int $categoryId): bool
    {
        $policy = $this->categoryFeatureSettings === null ? null : $this->categoryFeatureSettings->forFilterSeo($categoryId);

        return $this->featureFilterableWithPolicy($featureId, $categoryId, $policy);
    }

    /** The published policy is independent of the current candidate projection. */
    public function publishedFeatureFilterable(int $featureId, int $categoryId): bool
    {
        $policy = $this->categoryFeatureSettings === null ? null : $this->categoryFeatureSettings->forCategory($categoryId);

        return $this->featureFilterableWithPolicy($featureId, $categoryId, $policy);
    }

    private function featureFilterableWithPolicy(int $featureId, int $categoryId, ?array $policy): bool
    {
        if ($policy === null || $this->localAvailabilityFacet($featureId)) {
            return $this->nativeFilterable($featureId, $categoryId);
        }

        return $this->policyFilterable($policy, $featureId) && $this->featureVisible($featureId);
    }

    /**
     * A visible landing remaining after this FULL is a published URL. Keep the active generation
     * if the candidate would break such a route.
     */
    public function assertCategoryFeatureTransition(array $before, array $after): void
    {
        if ($before === $after || $this->modules === null || !$this->modules->isActiveModule('Format', 'SeoFilter')) {
            return;
        }

        $this->reset();
        $landings = $this->entityFactory->get(SeoFilterEntity::class);
        foreach (array_keys($before + $after) as $categoryId) {
            $old = $before[$categoryId] ?? null;
            $next = $after[$categoryId] ?? null;
            if ($old === $next) {
                continue;
            }
            $pages = $landings->find(['category_id' => $categoryId, 'visible' => 1]);
            if (!$pages) {
                continue;
            }
            $pageIds = array_map('intval', array_column($pages, 'id'));
            $pageSet = array_fill_keys($pageIds, true);
            foreach ($this->readLandingConditions($pageIds) as $condition) {
                $pageId = filter_var($condition->page_id ?? null, FILTER_VALIDATE_INT);
                if ($pageId === false || !isset($pageSet[$pageId])) {
                    throw new ManifestException('Unreadable SEO condition for landing ' . implode(', ', $pageIds));
                }
                $featureId = filter_var($condition->feature_id ?? null, FILTER_VALIDATE_INT);
                if ($featureId === false || $featureId <= 0) {
                    throw new ManifestException('Unreadable SEO condition for landing ' . $pageId);
                }
                $availability = $this->localAvailabilityFacet($featureId);
                $legacy = $next === null || $old === null || $availability ? $this->nativeFilterable($featureId, $categoryId) : false;
                $wasFilterable = $old === null || $availability ? $legacy : $this->policyFilterable($old, $featureId);
                $willFilter = $next === null || $availability ? $legacy : $this->policyFilterable($next, $featureId);
                if (($wasFilterable || $old === null) && !$willFilter) {
                    throw new ManifestException('Category feature settings would disable a published SEO landing: category '
                        . $categoryId . ', feature ' . $featureId . ', landing ' . $pageId);
                }
            }
        }
    }

    /** Read relations directly: SeoFilter 0.0.1 separates values and ranges when binding a page. */
    protected function readLandingConditions(array $pageIds): array
    {
        $message = 'Cannot read SEO conditions for landing ' . implode(', ', $pageIds);
        try {
            $services = ServiceLocator::getInstance();
            $database = $services->getService(Database::class);
            $select = $services->getService(QueryFactory::class)->newSelect()
                ->cols(['page_id', 'feature_id'])
                ->from(SeoFilterInit::SEO_PAGE_FEATURE_RELATION_TABLE)
                ->where('page_id IN (:ids)')
                ->bindValue('ids', $pageIds);
            // Okay's Query::results() does not check the boolean returned by Database::query().
            if ($database->query($select)) {
                return $database->results();
            }
        } catch (\Throwable $e) {
            throw new ManifestException($message, 0, $e);
        }

        throw new ManifestException($message);
    }

    private function isOkay421(): bool
    {
        return $this->config !== null && $this->config->version === '4.2.1';
    }

    private function localAvailabilityFacet(int $featureId): bool
    {
        return $this->isOkay421() && $this->settings !== null && $featureId > 0
            && $featureId === (int) $this->settings->get('format__filter_available_feature');
    }

    private function featureVisible(int $featureId): bool
    {
        if (!array_key_exists($featureId, $this->visible)) {
            $feature = $this->entityFactory->get(FeaturesEntity::class)->findOne(['id' => $featureId]);
            $this->visible[$featureId] = is_object($feature) && (int) ($feature->visible ?? 0) === 1;
        }

        return $this->visible[$featureId];
    }

    private function policyFilterable(array $policy, int $featureId): bool
    {
        foreach ($policy as $row) {
            if ($row['feature_id'] === $featureId) {
                return $row['show_in_filter'];
            }
        }

        return false;
    }

    private function nativeFilterable(int $featureId, int $categoryId): bool
    {
        /** @var FeaturesEntity $features */
        $features = $this->entityFactory->get(FeaturesEntity::class);
        if ($this->isOkay421()) {
            if (!isset($this->nativeCategoryFlags[$categoryId][$featureId])) {
                $rows = $features->find(['id' => $featureId, 'category_id' => $categoryId, 'in_filter' => 1, 'visible' => 1]);
                $this->nativeCategoryFlags[$categoryId][$featureId] = !empty($rows);
            }

            return $this->nativeCategoryFlags[$categoryId][$featureId];
        }
        if (!array_key_exists($featureId, $this->inFilter)) {
            $feature = $features->findOne(['id' => $featureId]);
            $this->inFilter[$featureId] = is_object($feature) && (int) ($feature->in_filter ?? 0) === 1;
            $this->featureCategories[$featureId] = [];
            foreach ((array) $features->getFeatureCategories($featureId) as $linked) {
                $this->featureCategories[$featureId][(int) $linked] = true;
            }
        }

        return $this->inFilter[$featureId] && isset($this->featureCategories[$featureId][$categoryId]);
    }

    /**
     * Видимые ручные посадочные читаются свежим запросом после применения файла: только так
     * учитываются страницы, заново перенятые или освобождённые в этом прогоне.
     *
     * @return array<string, true>
     */
    public function visibleManualLandingSets(int $categoryId): array
    {
        /** @var SeoFilterEntity $landings */
        $landings = $this->entityFactory->get(SeoFilterEntity::class);
        $pages = $landings->find(['category_id' => $categoryId, 'visible' => 1, 'source' => 'manual']);
        if (!$pages) {
            return [];
        }

        $sets = [];
        foreach ($landings->bindFeatures($pages) as $page) {
            $features = [];
            foreach ($page->features as $condition) {
                $value = (int) $condition->feature_value_id;
                if ($value <= 0 || (string) $condition->feature_url === '' || (string) $condition->value_url === '') {
                    continue 2; // Диапазоны и значения без ЧПУ не совпадают с обычным фильтром.
                }
                $features[(int) $condition->feature_id][] = $value;
            }
            $sets[self::landingSetKey((int) $page->brand_id, $features)] = true;
        }

        return $sets;
    }

    /** @param array<int, array<int, int>> $features */
    public static function landingSetKey(int $brandId, array $features): string
    {
        ksort($features, SORT_NUMERIC);
        $parts = [(string) $brandId];
        foreach ($features as $id => $values) {
            $values = array_unique($values);
            sort($values, SORT_NUMERIC);
            $parts[] = $id . ':' . implode(',', $values);
        }

        return implode('|', $parts);
    }

    /** Новый прогон читает сайт заново. */
    public function reset(): void
    {
        $this->featureCategories = [];
        $this->inFilter = [];
        $this->visible = [];
        $this->nativeCategoryFlags = [];
    }
}
