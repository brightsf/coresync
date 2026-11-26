<?php

namespace Okay\Modules\Format\CoreSync\Core\Apply;

use Okay\Core\EntityFactory;
use Okay\Entities\FeaturesEntity;
use Okay\Modules\Format\CoreSync\Core\ProductContentLanguageCatalog;

/**
 * Что FilterSeoApplier читает у самого сайта (не через SeoFilter): языки и участие свойства в
 * фильтре категории. Отдельный класс, чтобы FilterSeoApplier проверялся без БД.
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

    /** Новый прогон читает сайт заново. */
    public function reset(): void
    {
        $this->featureCategories = [];
        $this->inFilter = [];
    }
}
