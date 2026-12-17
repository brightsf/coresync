<?php

declare(strict_types=1);

namespace Okay\Modules\Format\CoreSync\Extenders;

use Okay\Core\Modules\Extender\ExtensionInterface;
use Okay\Modules\Format\CoreSync\Core\StaffBlock;

/** MRC line of the shown variant in product lists, for staff only (the gates are in StaffBlock). */
final class StaffListExtender implements ExtensionInterface
{
    private $staffBlock;

    public function __construct(StaffBlock $staffBlock)
    {
        $this->staffBlock = $staffBlock;
    }

    /** Chain extension of ProductsHelper::getList(). */
    public function getList($products)
    {
        return $this->attach($products, $_SESSION['admin'] ?? null);
    }

    /** @param mixed $sessionAdmin $_SESSION['admin'] */
    public function attach($products, $sessionAdmin)
    {
        $byVariant = [];
        foreach ((array) $products as $product) {
            if (!empty($product->variant->id)) {
                $byVariant[(int) $product->variant->id][] = $product;
            }
        }
        $labels = $byVariant ? $this->staffBlock->mrcLabels(array_keys($byVariant), $sessionAdmin) : null;
        if (!$labels) {
            return $products;
        }
        foreach ($labels as $variantId => $label) {
            foreach ($byVariant[$variantId] as $product) {
                $product->coresync_staff_mrc = $label;
            }
        }
        // Staff pages carry MRC: never let a shared cache keep them.
        if (!headers_sent()) {
            header('Cache-Control: private, no-store, max-age=0');
        }

        return $products;
    }
}
