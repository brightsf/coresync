<?php

declare(strict_types=1);

namespace Okay\Modules\Format\CoreSync\Extenders;

use Okay\Core\Languages;
use Okay\Core\Modules\AbstractModuleEntityFilter;
use Okay\Core\ServiceLocator;
use Okay\Entities\ProductsEntity;
use Okay\Modules\Format\CoreSync\Core\VariantIdentifiersStore;

final class VariantIdentifiersKeywordFilter extends AbstractModuleEntityFilter
{
    public function apply($keywords): void
    {
        $product = ProductsEntity::getTableAlias();
        $lang = ServiceLocator::getInstance()->getService(Languages::class)->getLangAlias($product);
        $table = VariantIdentifiersStore::TABLE;
        foreach (explode(' ', (string) $keywords) as $index => $word) {
            $name = 'cs_keyword_name_' . $index;
            $meta = 'cs_keyword_meta_' . $index;
            $sku = 'cs_keyword_sku_' . $index;
            $rawSku = 'cs_keyword_variant_sku_' . $index;
            $code = 'cs_keyword_variant_code_' . $index;
            $pattern = '%' . $word . '%';

            $this->select->where("({$lang}.name LIKE :{$name} OR {$lang}.meta_keywords LIKE :{$meta}"
                . " OR {$product}.id IN (SELECT product_id FROM __variants WHERE sku LIKE :{$sku})"
                . " OR {$product}.id IN (SELECT v.product_id FROM __variants v JOIN {$table} i ON i.variant_id = v.id"
                . " WHERE i.variant_sku LIKE :{$rawSku} OR i.variant_code LIKE :{$code}))");
            $this->select->bindValues([
                $name => $pattern, $meta => $pattern, $sku => $pattern, $rawSku => $pattern, $code => $pattern,
            ]);
        }
    }
}
