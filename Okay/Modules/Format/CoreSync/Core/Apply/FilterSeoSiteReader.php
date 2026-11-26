<?php

namespace Okay\Modules\Format\CoreSync\Core\Apply;

use Okay\Core\EntityFactory;
use Okay\Entities\FeaturesEntity;
use Okay\Modules\Format\CoreSync\Core\ProductContentLanguageCatalog;
use Okay\Modules\Format\SeoFilter\Entities\SeoFilterEntity;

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

    public function __construct(EntityFactory $entityFactory, ProductContentLanguageCatalog $languages)
    {
        $this->entityFactory = $entityFactory;
        $this->languages = $languages;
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
        /** @var FeaturesEntity $features */
        $features = $this->entityFactory->get(FeaturesEntity::class);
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
    }
}
