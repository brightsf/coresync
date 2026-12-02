<?php

namespace Okay\Modules\Format\CoreSync\Frontend;

use Okay\Core\Modules\AbstractModuleEntityFilter;

/** A managed dictionary is scoped by policy and products, without native category-feature links. */
final class CategoryFeatureValuesFilter extends AbstractModuleEntityFilter
{
    public function apply(array $policy): void
    {
        if ($policy['feature_ids'] === [] || $policy['category_ids'] === []) {
            $this->select->where('1 = 0');
            return;
        }

        $this->select->where('f.id IN (:coresync_filter_features)')
            ->bindValue('coresync_filter_features', $policy['feature_ids']);
        $this->select->join('INNER', '__products_categories AS cs_filter_pc',
            'cs_filter_pc.product_id = pf.product_id AND cs_filter_pc.category_id IN (:coresync_filter_categories)')
            ->bindValue('coresync_filter_categories', $policy['category_ids']);
    }
}
