<?php

namespace Okay\Modules\Format\CoreSync\Plugins;

use Okay\Core\Design;
use Okay\Core\SmartyPlugins\Func;
use Okay\Modules\Format\CoreSync\Core\StaffBlock;

/**
 * {coresync_staff_block var=name}: assigns the staff block of the product on the page, or nothing.
 * Customers and managers without the right get no assignment and no query to the inventory store.
 * A theme may have several places for the block (artaz has two): the first one on the page gets it.
 */
class AssignStaffBlock extends Func
{
    protected $tag = 'coresync_staff_block';

    private $design;
    private $staffBlock;
    /** @var array<int, true> products whose block is already on the page */
    private $shown = [];

    public function __construct(Design $design, StaffBlock $staffBlock)
    {
        $this->design = $design;
        $this->staffBlock = $staffBlock;
    }

    public function run($params, \Smarty_Internal_Template $smarty)
    {
        if (empty($params['var'])) {
            return '';
        }
        $smarty->assign($params['var'], false);
        $product = $this->design->getVar('product');
        $variants = is_object($product) ? array_values((array) ($product->variants ?? [])) : [];
        $productId = (int) ($product->id ?? 0);
        if (!$variants || isset($this->shown[$productId])) {
            return '';
        }

        $views = $this->staffBlock->forVariants(array_column($variants, 'id'), $_SESSION['admin'] ?? null);
        if ($views === null) {
            return '';
        }

        $items = [];
        foreach ($variants as $variant) {
            $label = trim((string) ($variant->name ?? ''));
            $items[] = ['id' => (int) $variant->id, 'label' => $label !== '' ? $label : (string) ($variant->sku ?? ''),
                'view' => $views[(int) $variant->id] ?? null];
        }
        $selected = is_object($product->variant ?? null) ? (int) $product->variant->id : $items[0]['id'];

        // Staff pages carry purchase prices: never let a shared cache keep them.
        if (!headers_sent()) {
            header('Cache-Control: private, no-store, max-age=0');
        }
        $this->shown[$productId] = true;
        $smarty->assign($params['var'], ['selected' => $selected, 'many' => count($items) > 1, 'variants' => $items]);

        return '';
    }
}
