<?php

declare(strict_types=1);

namespace Okay\Modules\Format\CoreSync\Core\Apply;

use Okay\Core\Settings;
use Okay\Modules\Format\CoreSync\Core\Contract;
use Okay\Modules\Format\CoreSync\Core\VariantInventoryStore;

final class CategoryFeatureSettingsResolver
{
    public const ENABLED = 'format_coresync_category_feature_settings_enabled';
    public const READY = 'format_coresync_category_feature_settings_ready';

    private $settings;
    private $store;
    private $pending;
    private $published = [];

    public function __construct(Settings $settings, CategoryFeatureSettingsStore $store)
    {
        $this->settings = $settings;
        $this->store = $store;
    }

    public static function requested(Settings $settings): bool
    {
        return in_array($settings->get(self::ENABLED), [true, 1, '1'], true);
    }

    public static function enabled(Settings $settings): bool
    {
        return self::requested($settings) && self::ready($settings);
    }

    public static function ready(Settings $settings): bool
    {
        return in_array($settings->get(self::READY), [true, 1, '1'], true);
    }

    public function forCategory(int $categoryId): ?array
    {
        return $this->active()[$categoryId] ?? null;
    }

    public function forFilterSeo(int $categoryId): ?array
    {
        return $this->pending === null ? $this->forCategory($categoryId) : ($this->pending[$categoryId] ?? null);
    }

    public function active(): array
    {
        if (!self::enabled($this->settings)) {
            return [];
        }

        $scope = $this->scope();
        if (!isset($this->published[$scope])) {
            $this->published[$scope] = $this->store->generation($scope)['categories'] ?? [];
        }

        return $this->published[$scope];
    }

    public function withinProjection(?array $projection, callable $apply): void
    {
        $restore = $this->pending;
        $this->pending = $projection;
        try {
            $apply();
        } finally {
            $this->pending = $restore;
        }
    }

    public function publish(int $version, array $projection): void
    {
        if (self::enabled($this->settings)) {
            $scope = $this->scope();
            $this->store->publish($scope, $version, $projection);
            $this->published[$scope] = $projection;
        }
    }

    /** Publish and finish deferred SEO together, restoring the resolver cache on rollback. */
    public function publishAndApply(int $version, array $projection, callable $apply): void
    {
        $previous = $this->published;
        try {
            $this->store->transaction(function () use ($version, $projection, $apply): void {
                $this->publish($version, $projection);
                $this->withinProjection($projection, $apply);
            });
        } catch (\Throwable $e) {
            $this->published = $previous;
            throw $e;
        }
    }

    private function scope(): string
    {
        return VariantInventoryStore::scope((array) $this->settings->get(Contract::SETTINGS_KEY));
    }
}
