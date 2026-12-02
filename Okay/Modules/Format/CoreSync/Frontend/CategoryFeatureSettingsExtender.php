<?php

namespace Okay\Modules\Format\CoreSync\Frontend;

use Okay\Core\Design;
use Okay\Core\Modules\Extender\ExtensionInterface;
use Okay\Core\Router;
use Okay\Modules\Format\CoreSync\Core\Apply\CategoryFeatureSettingsResolver;

final class CategoryFeatureSettingsExtender implements ExtensionInterface
{
    private CategoryFeatureSettingsResolver $resolver;
    private CategoryFeaturePlatformAdapter $adapter;
    private Design $design;
    private ?int $categoryId = null;

    public function __construct(
        CategoryFeatureSettingsResolver $resolver,
        CategoryFeaturePlatformAdapter $adapter,
        Design $design
    ) {
        $this->resolver = $resolver;
        $this->adapter = $adapter;
        $this->design = $design;
    }

    public function catalogFeatures(array $nativeFeatures, object $category): array
    {
        $this->categoryId = null;
        if (!in_array(Router::getCurrentRouteName(), ['category', 'category_features'], true)) {
            $this->design->assign('coresync_category_feature_settings_managed', false);
            return $nativeFeatures;
        }

        $categoryId = (int) $category->id;
        $this->categoryId = $categoryId;
        $rows = $this->resolver->forCategory($categoryId);
        $this->design->assign('coresync_category_feature_settings_managed', $rows !== null);
        if ($rows === null) {
            return $nativeFeatures;
        }

        return $this->adapter->catalogFeatures($categoryId, $this->featureIds($rows, 'show_in_filter'), $nativeFeatures);
    }

    public function featureValuesFilter(array $filter): array
    {
        if ($this->categoryId === null || !isset($filter['category_id'])) {
            return $filter;
        }
        return $this->managedValuesFilter($filter, $this->categoryId);
    }

    private function managedValuesFilter(array $filter, int $categoryId): array
    {
        $rows = $this->resolver->forCategory($categoryId);
        if ($rows === null) {
            return $filter;
        }

        // CategoryController sets this before parsing selected URLs, including deferred requests.
        // Keep product membership and all other native facet constraints, replacing only the
        // dictionary/category relation which a CoreSync-managed category does not need.
        $filter['coresync_category_features'] = [
            'category_ids' => (array) $filter['category_id'],
            'feature_ids' => $this->featureIds($rows, 'show_in_filter'),
        ];
        unset($filter['category_id']);

        return $filter;
    }

    public function sitemapFeatures(array $nativeFeatures, object $category): array
    {
        $categoryId = (int) $category->id;
        $rows = $this->resolver->forCategory($categoryId);
        if ($rows === null) {
            return $nativeFeatures;
        }

        return $this->adapter->catalogFeatures($categoryId, $this->featureIds($rows, 'show_in_filter'), $nativeFeatures);
    }

    public function sitemapValuesFilter(array $filter, array $originalFilter, object $category): array
    {
        return $this->managedValuesFilter($filter, (int) $category->id);
    }

    public function backendCategory($category)
    {
        $categoryId = (int) ($category->id ?? 0);
        $this->design->assign(
            'coresync_category_feature_settings_managed',
            $categoryId > 0 && $this->resolver->forCategory($categoryId) !== null
        );

        return $category;
    }

    public function attachPreview(array $products, array $filter = []): array
    {
        // Ordinary categories and SeoFilter assign the current category before loading their list.
        if ($products === [] || Router::getCurrentRouteName() !== 'category') {
            return $products;
        }

        $category = $this->design->getVar('category');
        $categoryId = (int) ($category->id ?? 0);
        if ($categoryId <= 0 || !in_array($categoryId, array_map('intval', (array) ($filter['category_id'] ?? [])), true)) {
            return $products;
        }

        $rows = $this->resolver->forCategory($categoryId);
        if ($rows === null) {
            return $products;
        }

        $productIds = array_map('intval', array_column($products, 'id'));
        $featureIds = $this->featureIds($rows, 'show_in_preview');
        $preview = $featureIds === [] ? [] : $this->adapter->previewValues($productIds, $featureIds);
        foreach ($products as $product) {
            $product->coresync_category_feature_preview = $preview[(int) $product->id] ?? [];
        }

        return $products;
    }

    private function featureIds(array $rows, string $flag): array
    {
        $ids = [];
        foreach ($rows as $row) {
            if ($row[$flag]) {
                $ids[] = $row['feature_id'];
            }
        }

        return $ids;
    }
}
