<?php

declare(strict_types=1);

namespace Okay\Modules\Format\CoreSync\Extenders;

use Okay\Core\Modules\Extender\ExtensionInterface;
use Okay\Modules\Format\CoreSync\Core\VariantIdentifiersStore;

final class VariantIdentifiersProductExtender implements ExtensionInterface
{
    private $store;

    public function __construct(VariantIdentifiersStore $store)
    {
        $this->store = $store;
    }

    /** @param object|false $product */
    public function attachVariantIdentifiers($product)
    {
        if (!is_object($product) || empty($product->variants)) {
            return $product;
        }
        $byId = $this->store->forVariants(array_column($product->variants, 'id'));
        foreach ($product->variants as $variant) {
            $fields = $byId[(int) $variant->id] ?? null;
            if ($fields === null) {
                continue;
            }
            $variant->coresync_variant_sku = $fields['variant_sku'];
            $variant->coresync_variant_code = $fields['variant_code'];
        }

        return $product;
    }
}
