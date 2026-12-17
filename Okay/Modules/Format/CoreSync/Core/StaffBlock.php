<?php

declare(strict_types=1);

namespace Okay\Modules\Format\CoreSync\Core;

use Okay\Core\Settings;

/**
 * Data of the staff block on the product page and of the MRC line in product lists. The gates run from the cheapest to the dearest, and every
 * refusal returns before the inventory store is touched: the setting, the session, the manager, the store.
 */
final class StaffBlock
{
    private $settings;
    private $store;
    private $access;

    public function __construct(Settings $settings, VariantInventoryStore $store, StaffAccess $access)
    {
        $this->settings = $settings;
        $this->store = $store;
        $this->access = $access;
    }

    /**
     * @param array<int, int|string> $variantIds variants of one product
     * @param mixed $sessionAdmin $_SESSION['admin']
     * @return array<int, array|null>|null view by variant ID (null: no data); null: show nothing
     */
    public function forVariants(array $variantIds, $sessionAdmin): ?array
    {
        $blocks = $this->blocks($variantIds, $sessionAdmin);
        if ($blocks === null) {
            return null;
        }
        $views = [];
        foreach ($variantIds as $id) {
            $views[(int) $id] = VariantInventory::staffView($blocks[(int) $id] ?? null);
        }

        return $views;
    }

    /**
     * @param array<int, int|string> $variantIds variants of a product list
     * @param mixed $sessionAdmin $_SESSION['admin']
     * @return array<int, string>|null MRC line by variant ID, only for variants with MRC; null: show nothing
     */
    public function mrcLabels(array $variantIds, $sessionAdmin): ?array
    {
        $blocks = $this->blocks($variantIds, $sessionAdmin);

        return $blocks === null ? null : array_filter(array_map([VariantInventory::class, 'staffMrcLabel'], $blocks));
    }

    /** @param mixed $sessionAdmin */
    private function blocks(array $variantIds, $sessionAdmin): ?array
    {
        $config = (array) $this->settings->get(Contract::SETTINGS_KEY);
        if (!Contract::staffBlock($config) || !$this->access->allows($sessionAdmin)
            || !$this->settings->get(VariantInventoryStore::READY)) {
            return null;
        }

        return $this->store->blocksForVariants($variantIds, VariantInventoryStore::scope($config));
    }
}
