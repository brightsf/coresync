<?php

namespace Okay\Modules\Format\CoreSync\Frontend;

use Okay\Core\EntityFactory;
use Okay\Core\Settings;
use Okay\Entities\FeaturesEntity;
use Okay\Entities\FeaturesValuesEntity;

/** Reads Artaz dictionaries in the current Okay language after CoreSync has resolved local IDs. */
final class Okay421CategoryFeatureAdapter implements CategoryFeaturePlatformAdapter
{
    private EntityFactory $entityFactory;
    private ?Settings $settings;

    /** Okay 4.2.1 entities are not container services: they are handed out by EntityFactory->get(). */
    public function __construct(EntityFactory $entityFactory, ?Settings $settings = null)
    {
        $this->entityFactory = $entityFactory;
        $this->settings = $settings;
    }

    public function catalogFeatures(int $categoryId, array $orderedLocalFeatureIds, array $nativeFeatures): array
    {
        // The caller has resolved the category's policy. In Artaz the native list was already
        // filtered by categories_features.in_filter and cannot supply all managed definitions.
        $features = $this->visibleFeatures($orderedLocalFeatureIds);
        // FilterAvailable supplies its calculated facet through the native category relation.
        // Keep that single local facet if it was available in this category.
        $availableId = $this->settings === null ? 0 : (int) $this->settings->get('format__filter_available_feature');
        if ($availableId > 0 && !isset($features[$availableId])) {
            foreach ($nativeFeatures as $feature) {
                if ((int) $feature->id === $availableId) {
                    $features[$availableId] = $feature;
                    break;
                }
            }
        }

        $position = 0;
        foreach ($features as $id => $feature) {
            $features[$id] = clone $feature;
            $features[$id]->in_filter = 1;
            // CatalogHelper sorts again by this field before passing the array to Smarty.
            $features[$id]->position = $position++;
        }

        return $features;
    }

    public function previewValues(array $productIds, array $orderedLocalFeatureIds): array
    {
        if ($productIds === [] || $orderedLocalFeatureIds === []) {
            return [];
        }

        $features = $this->visibleFeatures($orderedLocalFeatureIds);
        if ($features === []) {
            return [];
        }

        /** @var FeaturesValuesEntity $valuesEntity */
        $valuesEntity = $this->entityFactory->get(FeaturesValuesEntity::class);
        $requested = array_fill_keys($productIds, true);
        $productsByValue = [];
        foreach ($valuesEntity->getProductValuesIds($productIds) as $link) {
            if (isset($requested[$link->product_id])) {
                $productsByValue[(int) $link->value_id][(int) $link->product_id] = true;
            }
        }
        if ($productsByValue === []) {
            return [];
        }

        $byProduct = [];
        foreach ($valuesEntity->find(['id' => array_keys($productsByValue), 'feature_id' => array_keys($features)]) as $value) {
            if (!isset($features[$value->feature_id]) || $value->value === null || $value->value === '') {
                continue;
            }
            foreach (array_keys($productsByValue[$value->id] ?? []) as $productId) {
                $byProduct[$productId][$value->feature_id][(int) $value->id] = (string) $value->value;
            }
        }

        $result = [];
        foreach (array_keys($requested) as $productId) {
            foreach ($features as $id => $feature) {
                if (isset($byProduct[$productId][$id])) {
                    $result[$productId][] = [
                        'feature_id' => $id,
                        'name' => (string) $feature->name,
                        'values' => array_values($byProduct[$productId][$id]),
                    ];
                }
            }
        }

        return $result;
    }

    private function visibleFeatures(array $orderedIds): array
    {
        if ($orderedIds === []) {
            return [];
        }

        /** @var FeaturesEntity $featuresEntity */
        $featuresEntity = $this->entityFactory->get(FeaturesEntity::class);
        $byId = [];
        foreach ($featuresEntity->find(['id' => $orderedIds, 'visible' => 1]) as $feature) {
            $byId[(int) $feature->id] = $feature;
        }

        $ordered = [];
        foreach ($orderedIds as $id) {
            if (isset($byId[$id])) {
                $ordered[(int) $id] = $byId[$id];
            }
        }

        return $ordered;
    }
}
