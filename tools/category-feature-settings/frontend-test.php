<?php

namespace Okay\Core {
    class EntityFactory
    {
        public $entities;

        public function get($class)
        {
            return $this->entities[$class];
        }
    }

    class Design
    {
        public $category;
        public $vars = [];

        public function assign(string $name, $value): void
        {
            $this->vars[$name] = $value;
        }

        public function getVar($name)
        {
            return $name === 'category' ? $this->category : ($this->vars[$name] ?? null);
        }
    }

    class Settings {}

    class ServiceLocator
    {
        public static $services = [];

        public static function getInstance(): self
        {
            return new self();
        }

        public function hasService(string $name): bool
        {
            return isset(self::$services[$name]);
        }

        public function getService(string $name)
        {
            return self::$services[$name];
        }
    }

    class Router
    {
        public static $name;

        public static function getCurrentRouteName()
        {
            return self::$name;
        }
    }
}

namespace Okay\Core\DebugBar {
    class DebugBar
    {
        public static function startExtensionExecution($trigger, $extension): void {}
        public static function finishExtensionExecution($trigger, $extension): void {}
    }
}

namespace Okay\Core\Modules\Extender {
    interface ExtensionInterface {}
}

namespace Okay\Modules\Format\CoreSync\Core\Apply {
    class CategoryFeatureSettingsResolver
    {
        public $rows;
        public $calls = [];

        public function forCategory(int $categoryId): ?array
        {
            $this->calls[] = $categoryId;

            return $this->rows[$categoryId] ?? null;
        }
    }
}

namespace {
    use Okay\Core\Design;
    use Okay\Core\EntityFactory;
    use Okay\Core\Router;
    use Okay\Entities\FeaturesEntity;
    use Okay\Entities\FeaturesValuesEntity;
    use Okay\Modules\Format\CoreSync\Core\Apply\CategoryFeatureSettingsResolver;
    use Okay\Modules\Format\CoreSync\Frontend\CategoryFeatureSettingsExtender;
    use Okay\Modules\Format\CoreSync\Frontend\Okay452CategoryFeatureAdapter;

    function same($expected, $actual, string $case): void
    {
        if ($expected !== $actual) {
            throw new RuntimeException($case . ': expected ' . var_export($expected, true)
                . ', got ' . var_export($actual, true));
        }
    }

    function localRule(int $id, int $position, bool $facet, bool $preview): array
    {
        return ['feature_id' => $id, 'position' => $position, 'show_in_filter' => $facet, 'show_in_preview' => $preview];
    }

    class NativeEntityFixture
    {
        public $calls = [];
        public $rows;
        public $links = [];
        private $mappedBy;
        private $unlimited = false;

        public function noLimit(): self
        {
            $this->unlimited = true;

            return $this;
        }

        public function mappedBy(string $field): self
        {
            $this->mappedBy = $field;

            return $this;
        }

        public function find(array $filter): array
        {
            $this->calls[] = [$filter, $this->unlimited];
            $rows = [];
            foreach ($this->rows as $row) {
                foreach ($filter as $field => $values) {
                    if ($field !== 'product_id' && !in_array($row->$field, (array) $values, true)) {
                        continue 2;
                    }
                }
                if ($this->mappedBy === null) {
                    $rows[] = $row;
                } else {
                    $rows[$row->{$this->mappedBy}] = $row;
                }
            }
            $this->mappedBy = null;
            $this->unlimited = false;

            return $rows;
        }

        public function getProductValuesIds(array $productIds): array
        {
            $this->calls[] = ['product links', $productIds];

            return array_values(array_filter($this->links, static function ($link) use ($productIds) {
                return in_array($link->product_id, $productIds, true);
            }));
        }
    }

    $module = ($argv[1] ?? getcwd()) . '/Okay/Modules/Format/CoreSync';
    foreach (['CategoryFeaturePlatformAdapter', 'Okay452CategoryFeatureAdapter', 'CategoryFeatureSettingsExtender'] as $file) {
        if (!is_file($module . '/Frontend/' . $file . '.php')) {
            fwrite(STDERR, "FAIL storefront policy entry point missing: $file\n");
            exit(1);
        }
        require $module . '/Frontend/' . $file . '.php';
    }

    $native = new NativeEntityFixture();
    $native->rows = [
        (object) ['id' => 20, 'name' => 'Серія', 'visible' => 1, 'in_filter' => 1],
        (object) ['id' => 30, 'name' => 'Наявність', 'visible' => 1, 'in_filter' => 1],
        (object) ['id' => 10, 'name' => 'Довжина <м>', 'visible' => 1, 'in_filter' => 0, 'show_in_product' => 0],
        (object) ['id' => 40, 'name' => 'Видалено з вітрини', 'visible' => 0, 'in_filter' => 1],
    ];
    $values = new NativeEntityFixture();
    $values->rows = [
        (object) ['id' => 23, 'feature_id' => 20, 'value' => '  '],
        (object) ['id' => 12, 'feature_id' => 10, 'value' => '<30 & 50>'],
        (object) ['id' => 11, 'feature_id' => 10, 'value' => '0'],
        (object) ['id' => 21, 'feature_id' => 20, 'value' => 'M-1'],
        (object) ['id' => 31, 'feature_id' => 30, 'value' => 'Зараз'],
    ];
    $values->links = array_map(static function (array $link): object {
        return (object) ['product_id' => $link[0], 'value_id' => $link[1]];
    }, [[1, 11], [1, 12], [1, 21], [1, 31], [2, 23], [3, 11], [2, 999]]);

    $factory = new EntityFactory();
    $factory->entities = [FeaturesEntity::class => $native, FeaturesValuesEntity::class => $values];
    $design = new Design();
    $resolver = new CategoryFeatureSettingsResolver();
    $adapter = new Okay452CategoryFeatureAdapter($factory);
    $extender = new CategoryFeatureSettingsExtender($resolver, $adapter, $design);
    $resolver->rows = [
        5 => [localRule(10, 1, true, true), localRule(20, 2, true, true), localRule(30, 3, false, false), localRule(40, 4, true, true)],
        6 => [],
        8 => [localRule(20, 1, true, false), localRule(10, 2, false, true)],
    ];
    $design->category = (object) ['id' => '5', 'children' => [5, 8]];
    $oldFacets = [30 => $native->rows[1], 20 => $native->rows[0]];
    Router::$name = 'category';
    $filtered = $extender->catalogFeatures($oldFacets, $design->category);
    same([10, 20], array_keys($filtered), 'ordinary facets follow managed order and allow global off');
    same(true, $design->getVar('coresync_category_feature_settings_managed'), 'exact managed category is exposed to its theme');
    same(0, $filtered[10]->in_filter, 'independent rule leaves native flags untouched');
    same($native->rows[0]->id, $filtered[20]->id, 'reuse native feature identity by ID');
    same([0, 1], array_column($filtered, 'position'), 'managed positions follow policy without mutating native objects');
    same([[['id' => [10, 40], 'visible' => 1], true]], $native->calls, 'one unpaginated query for missing facet definitions');
    same([20], array_keys($extender->catalogFeatures($oldFacets, (object) ['id' => 8])), 'another category with same definitions follows its own independent flags');
    same([], $extender->catalogFeatures($oldFacets, (object) ['id' => 6]), 'managed empty removes all facets');
    same(true, $design->getVar('coresync_category_feature_settings_managed'), 'managed empty still exposes its exact category');
    same($oldFacets, $extender->catalogFeatures($oldFacets, (object) ['id' => 7]), 'unmanaged retains native facets');
    same(false, $design->getVar('coresync_category_feature_settings_managed'), 'unmanaged leaves no managed theme flag');
    Router::$name = 'category_features';
    same([10, 20], array_keys($extender->catalogFeatures($oldFacets, $design->category)), 'deferred route uses same effective facets');

    $products = [1 => (object) ['id' => '1'], 2 => (object) ['id' => '2']];
    Router::$name = 'category';
    $result = $extender->attachPreview($products, ['category_id' => [5, 8], 'brand_id' => [11]]);
    $previewField = 'coresync_category_feature_preview';
    same($products, $result, 'category and SEO list keep exact product objects and keys');
    same([
        ['feature_id' => 10, 'name' => 'Довжина <м>', 'values' => ['<30 & 50>', '0']],
        ['feature_id' => 20, 'name' => 'Серія', 'values' => ['M-1']],
    ], $result[1]->$previewField, 'only opted-in localized values in configured and native value order');
    same([], $result[2]->$previewField, 'empty or missing value never yields a preview row');
    same([
        [['product_id' => [1, 2], 'feature_id' => [10, 20]], true],
        ['product links', [1, 2]],
    ], $values->calls, 'localized values and product links read in two bounded batches');
    same([], $adapter->previewValues([], [10]), 'empty product input does not query the site');
    same([], $adapter->previewValues([1], []), 'empty feature input does not query the site');

    foreach (['main', 'search', 'brand', 'category_features', null] as $route) {
        Router::$name = $route;
        $outside = $extender->attachPreview([(object) ['id' => 1]], ['category_id' => 5]);
        same(false, isset($outside[0]->$previewField), 'outside category list must not receive a preview');
    }
    Router::$name = 'category';
    foreach ([['id' => [1]], ['category_id' => 8], []] as $otherFilter) {
        $other = $extender->attachPreview([(object) ['id' => 1]], $otherFilter);
        same(false, isset($other[0]->$previewField), 'unrelated lists on the category route must not receive a preview');
    }
    $design->category = (object) ['id' => 6];
    $managedEmpty = $extender->attachPreview([(object) ['id' => 1]], ['category_id' => 6]);
    same([], $managedEmpty[0]->$previewField, 'managed empty preview marks the product to suppress a theme fallback');
    $design->category = (object) ['id' => 7];
    $legacy = $extender->attachPreview([(object) ['id' => 1]], ['category_id' => 7]);
    same(false, isset($legacy[0]->$previewField), 'unmanaged preview preserves theme fallback');
    fwrite(STDOUT, "OK storefront category rule, facets, scope and preview batch reads\n");
    if (isset($argv[2])) {
        require __DIR__ . '/frontend-native.php';
    }
}
