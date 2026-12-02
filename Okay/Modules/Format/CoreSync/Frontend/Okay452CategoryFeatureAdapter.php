<?php

namespace Okay\Modules\Format\CoreSync\Frontend;

use Okay\Core\EntityFactory;
use Okay\Entities\FeaturesEntity;
use Okay\Entities\FeaturesValuesEntity;

final class Okay452CategoryFeatureAdapter implements CategoryFeaturePlatformAdapter
{
    private EntityFactory $entityFactory;

    public function __construct(EntityFactory $entityFactory)
    {
        $this->entityFactory = $entityFactory;
    }

    public function catalogFeatures(int $categoryId, array $orderedLocalFeatureIds, array $nativeFeatures): array
    {
        if ($orderedLocalFeatureIds === []) {
            return [];
        }

        $features = [];
        foreach ($nativeFeatures as $feature) {
            $features[(int) $feature->id] = $feature;
        }

        $missingIds = array_values(array_diff($orderedLocalFeatureIds, array_keys($features)));
        if ($missingIds !== []) {
            $features += $this->visibleFeatures($missingIds);
        }

        $orderedFeatures = [];
        foreach ($orderedLocalFeatureIds as $featureId) {
            if (isset($features[$featureId])) {
                $orderedFeatures[$featureId] = clone $features[$featureId];
                $orderedFeatures[$featureId]->position = count($orderedFeatures) - 1;
            }
        }

        return $orderedFeatures;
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

        /** @var FeaturesValuesEntity $entity */
        $entity = $this->entityFactory->get(FeaturesValuesEntity::class);
        $values = $entity->noLimit()->mappedBy('id')->find([
            'product_id' => $productIds,
            'feature_id' => array_values(array_intersect($orderedLocalFeatureIds, array_keys($features))),
        ]);
        if (empty($values)) {
            return [];
        }

        $productsByValue = [];
        foreach ($entity->getProductValuesIds($productIds) as $link) {
            $valueId = (int) $link->value_id;
            if (isset($values[$valueId])) {
                $productsByValue[$valueId][] = (int) $link->product_id;
            }
        }

        $valuesByProduct = [];
        foreach ($values as $value) {
            $text = trim((string) $value->value);
            if ($text === '') {
                continue;
            }
            foreach ($productsByValue[(int) $value->id] ?? [] as $productId) {
                $valuesByProduct[$productId][(int) $value->feature_id][] = $text;
            }
        }

        $preview = [];
        foreach ($valuesByProduct as $productId => $productValues) {
            foreach ($orderedLocalFeatureIds as $featureId) {
                if (isset($productValues[$featureId])) {
                    $preview[$productId][] = [
                        'feature_id' => $featureId,
                        'name' => (string) $features[$featureId]->name,
                        'values' => array_values(array_unique($productValues[$featureId])),
                    ];
                }
            }
        }

        return $preview;
    }

    private function visibleFeatures(array $featureIds): array
    {
        /** @var FeaturesEntity $entity */
        $entity = $this->entityFactory->get(FeaturesEntity::class);

        return (array) $entity->noLimit()->mappedBy('id')->find(['id' => $featureIds, 'visible' => 1]);
    }
}
