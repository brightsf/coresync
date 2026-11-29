<?php

namespace Okay\Modules\Format\CoreSync\Frontend;

interface CategoryFeaturePlatformAdapter
{
    /**
     * @param list<int> $orderedLocalFeatureIds
     * @param array<int, object> $nativeFeatures
     * @return array<int, object> Native feature objects keyed by local feature ID in display order.
     */
    public function catalogFeatures(int $categoryId, array $orderedLocalFeatureIds, array $nativeFeatures): array;

    /**
     * @param list<int> $productIds
     * @param list<int> $orderedLocalFeatureIds
     * @return array<int, list<array{feature_id:int, name:string, values:list<string>}>>
     */
    public function previewValues(array $productIds, array $orderedLocalFeatureIds): array;
}
