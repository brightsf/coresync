<?php

namespace Tests\Modules\Format\CoreSync\Integration;

use Okay\Core\Config;
use Okay\Core\Design;
use Okay\Core\EntityFactory;
use Okay\Core\FrontTranslations;
use Okay\Core\Request;
use Okay\Core\Router;
use Okay\Core\Settings;
use Okay\Core\TplMod\Parser;
use Okay\Core\TplMod\TplMod;
use Okay\Entities\FeaturesEntity;
use Okay\Entities\FeaturesValuesEntity;
use Okay\Helpers\FilterHelper;
use Okay\Modules\Format\CoreSync\Core\NdjsonGzReader;
use Okay\Modules\Format\CoreSync\Frontend\Okay421CategoryFeatureAdapter;
use Okay\Modules\Format\SeoFilter\Helpers\SeoFilterHelper;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Smarty;

require_once dirname(__DIR__) . '/CategoryFeatureSettingsOkay421Test.php';

/**
 * V5 sender/activation fixtures exercise the real NDJSON reader, Artaz adapter,
 * 4.2.1 URL parser, TplMod and Smarty. Run on the Artaz PHP 7.4 image.
 */
final class CategoryFeatureSettingsExchange extends TestCase
{
    private const MANAGED = 'coresync_category_feature_settings_managed';
    private const NODE = '30';

    public function testFullPolicyReplaysAndRollsBackAcrossArtazRenderingAndUrls(): void
    {
        $flow = (object) ['id' => 9, 'name' => 'Flow', 'url' => 'flow', 'range' => false];
        $size = (object) ['id' => 4, 'name' => 'Size', 'url' => 'size', 'range' => false];
        $available = (object) ['id' => 20, 'name' => 'Available', 'url' => 'available', 'range' => false];
        $legacy = (object) ['id' => 7, 'name' => 'Legacy', 'url' => 'legacy', 'range' => false];
        $flowValue = (object) ['id' => 91, 'feature_id' => 9, 'value' => '20 & 30', 'translit' => '20', 'to_index' => true];
        $sizeValue = (object) ['id' => 41, 'feature_id' => 4, 'value' => 'Large', 'translit' => 'large', 'to_index' => true];
        $availableValue = (object) ['id' => 201, 'feature_id' => 20, 'value' => 'In stock', 'translit' => 'stock', 'to_index' => true];
        $legacyValue = (object) ['id' => 71, 'feature_id' => 7, 'value' => 'Legacy blue', 'translit' => 'blue', 'to_index' => true];
        $features = $this->createMock(FeaturesEntity::class);
        $features->method('find')->willReturnCallback(static function (array $filter) use ($flow, $size): array {
            self::assertSame(1, $filter['visible']);
            return array_values(array_intersect_key([4 => $size, 9 => $flow], array_fill_keys($filter['id'], true)));
        });
        $values = $this->createMock(FeaturesValuesEntity::class);
        $values->method('getProductValuesIds')->willReturn([(object) ['product_id' => 100, 'value_id' => 91]]);
        $values->method('find')->willReturn([$flowValue]);
        $settings = $this->createMock(Settings::class);
        $settings->method('get')->with('format__filter_available_feature')->willReturn('20');
        $adapter = new Okay421CategoryFeatureAdapter($this->entityFactory($features, $values), $settings);
        $flow->features_values = [$flowValue];
        $legacy->features_values = [$legacyValue];
        $size->features_values = [$sizeValue];
        $available->features_values = [$availableValue];
        $native = [7 => $legacy, 9 => $flow, 20 => $available];

        $rules = [
            ['feature_external_id' => '500', 'position' => 0, 'show_in_filter' => true, 'show_in_preview' => false],
            ['feature_external_id' => '700', 'position' => 1, 'show_in_filter' => false, 'show_in_preview' => true],
            ['feature_external_id' => '900', 'position' => 2, 'show_in_filter' => true, 'show_in_preview' => true],
        ];
        // 500 has no product options in the fixture. Its dictionary entry is still required.
        $dictionary = ['500' => 4, '700' => 7, '900' => 9];
        $full = $this->fixtureRows($rules);
        $generation = $this->activateFixture($full, $dictionary, null);
        self::assertSame($generation, $this->activateFixture($full, $dictionary, $generation), 'Replay');
        self::assertSame($generation, $this->activateFixture(null, $dictionary, $generation), 'Price/stock or legacy FULL');
        self::assertSame($generation, $this->activateFixture($full, ['900' => 9], $generation), 'Failed map leaves active policy');

        [$filterIds, $previewIds] = $generation;
        self::assertSame([4, 9], $filterIds);
        self::assertSame([7, 9], $previewIds);
        $facets = $adapter->catalogFeatures(30, $filterIds, $native);
        $preview = $adapter->previewValues([100], $previewIds);
        self::assertSame([4, 9, 20], array_keys($facets));
        self::assertSame([100 => [['feature_id' => 9, 'name' => 'Flow', 'values' => ['20 & 30']]]], $preview);
        self::assertSame([9 => [91 => '20']], $this->parse($facets, [$flowValue], 'flow-20'));
        self::assertSame([20 => [201 => 'stock']], $this->parse($facets, [$availableValue], 'available-stock'));
        self::assertFalse($this->parse($facets, [$legacyValue], 'legacy-blue'));
        self::assertSame([7 => [71 => 'blue']], $this->parse($native, [$legacyValue], 'legacy-blue'));
        self::assertSame([9 => [91 => '20']], $this->parse($facets, [], 'page-2', [9 => [91 => '20']]));

        $legacyTile = (object) ['name' => 'Old tile', 'values' => ['Old value']];
        $this->assertTheme($facets, $preview, [$legacyTile], true);
        // The incoming scene may have no values to render. It must never fall back.
        $empty = $this->activateFixture($this->fixtureRows([]), $dictionary, $generation);
        self::assertSame([[], []], $empty);
        self::assertSame([20], array_keys($adapter->catalogFeatures(30, $empty[0], $native)));
        $this->assertTheme($adapter->catalogFeatures(30, $empty[0], []), $adapter->previewValues([100], $empty[1]), [$legacyTile], true);
        $rollback = $this->activateFixture($this->fixtureRows(null), $dictionary, $generation);
        self::assertNull($rollback);
        $this->assertTheme($native, [], [$legacyTile], false);
    }

    public function testTplModRemovesLegacyFormControlsOnlyForManagedCategories(): void
    {
        $host = $this->host();
        $module = dirname(__DIR__, 5) . '/Okay/Modules/Format/CoreSync';
        $config = json_decode(file_get_contents($module . '/Init/module.json'), false, 512, JSON_THROW_ON_ERROR);
        $mods = $config->modifications->backend[0]->changes;
        $guard = $mods[0]->appendBefore;
        $mods[0]->appendBefore = file_get_contents($module . '/Backend/design/html/' . $guard);
        $input = file_get_contents($host . '/backend/design/html/category.tpl');
        self::assertSame(1, substr_count($input, $mods[0]->find));
        $from = strpos($input, '{if $categoryFeatures}');
        $to = strpos($input, '{$block = {get_design_block block="category_custom_block"}}', $from);
        $source = substr($input, $from, $to - $from);
        // Close-markup surrounding the test fragment belongs to the outer category layout.
        $source = substr($source, 0, strrpos($source, '{/if}') + strlen('{/if}'));
        $parser = new Parser();
        $parsed = $parser->parse($source);
        $mod = new TplMod($parser, $this->createMock(Config::class));
        $walk = new ReflectionMethod($mod, 'walkByFile');
        $walk->setAccessible(true);
        $walk->invokeArgs($mod, [&$parsed, $mods]);
        $build = new ReflectionMethod($mod, 'build');
        $build->setAccessible(true);
        $template = $build->invoke($mod, $parsed);
        $smarty = $this->smarty();
        $smarty->registerPlugin('function', 'url', static fn (): string => '/feature');
        $smarty->registerResource('file', new class extends \Smarty_Resource_Custom {
            protected function fetch($name, &$source, &$mtime)
            {
                $source = '<i></i>';
                $mtime = time();
            }
        });
        $smarty->assign('categoryFeatures', [(object) ['feature_id' => 9, 'position' => 0, 'name' => 'Flow', 'in_filter' => 1, 'in_preview' => 1]]);
        $smarty->assign('btr', (object) ['general_name' => 'Name', 'features_in_filter' => 'Filter']);
        $smarty->assign(self::MANAGED, false);
        $legacyHtml = $smarty->fetch('string:' . $template);
        self::assertStringContainsString('name="feature_positions[9]"', $legacyHtml);
        self::assertStringContainsString('name="features[9][in_filter]"', $legacyHtml);
        self::assertStringContainsString('name="features[9][in_preview]"', $legacyHtml);
        $smarty->assign(self::MANAGED, true);
        $managedHtml = $smarty->fetch('string:' . $template);
        self::assertStringNotContainsString('name="feature_positions[', $managedHtml);
        self::assertStringNotContainsString('name="features[', $managedHtml);
    }

    public function testSubcategoryTileKeepsNativeFeaturesOnManagedParentPage(): void
    {
        $legacy = (object) ['name' => 'Subcategory feature', 'values' => ['Native value']];
        [, $tile] = $this->renderTheme([], null, [$legacy], true);

        self::assertStringContainsString('Subcategory feature', $tile);
        self::assertStringNotContainsString('style="height: auto;', $tile);
    }

    public function testLegacyExclusionsIgnoreJsonObjects(): void
    {
        $facet = (object) ['id' => 9, 'name' => 'Flow', 'url' => 'flow', 'range' => false, 'features_values' => []];
        [$panel] = $this->renderTheme([9 => $facet], null, [], false, '{"0":9}');

        self::assertStringContainsString('data-feature="9"', $panel);
    }

    private function assertTheme(array $facets, array $preview, array $legacyTile, bool $managed): void
    {
        [$panel, $tile] = $this->renderTheme($facets, $preview, $legacyTile, $managed);
        self::assertStringContainsString('SKU-1', $tile);
        self::assertStringContainsString('BrandCo', $tile);
        if ($managed) {
            self::assertStringContainsString('style="height: auto; min-height: 105px"', $tile);
            self::assertStringNotContainsString('Old tile', $tile);
            if ($facets !== []) {
                self::assertStringContainsString('href="/published/flow-20"', $panel);
                self::assertLessThan(strpos($panel, 'data-feature="9"'), strpos($panel, 'data-feature="4"'));
                self::assertStringContainsString('20 &amp; 30', $tile);
            }
        } else {
            self::assertStringNotContainsString('style="height: auto;', $tile);
            self::assertStringNotContainsString('data-feature="9"', $panel);
            self::assertStringContainsString('data-feature="7"', $panel);
            self::assertStringContainsString('Old tile', $tile);
        }
    }

    private function renderTheme(array $facets, ?array $preview, array $legacyTile, bool $managed, string $excludedFeatures = '[9]'): array
    {
        $smarty = $this->smarty();
        $smarty->assign(self::MANAGED, $managed);
        $smarty->assign('category', (object) ['excluded_features' => $excludedFeatures]);
        $smarty->assign('catalog_features', $facets);
        $smarty->assign('selected_catalog_features', []);
        $smarty->assign('seoFilterPagesUrls', ['/published/flow-20']);
        $smarty->assign('seo_hide_filter', false);
        $smarty->assign('furlRoute', 'category');
        $smarty->assign('lang', (object) ['features_all' => 'All', 'features_manufacturer' => 'Brand', 'product_sku' => 'SKU']);
        $smarty->registerPlugin('function', 'furl', static function (array $args): string {
            foreach ($args['params'] as $key => $value) {
                if (!in_array($key, ['route', 'page'], true) && $value !== null) {
                    return '/published/' . $key . '-' . $value;
                }
            }
            return '/catalog';
        });
        $smarty->registerPlugin('function', 'get_design_block', static function (array $args): string {
            self::assertSame('coresync_category_feature_preview', $args['block']);
            self::assertSame(100, $args['vars']['coresync_preview_product']->id);
            return implode('', array_map(static function (array $row): string {
                return '<p>' . htmlspecialchars($row['name']) . ': ' . htmlspecialchars(implode(', ', $row['values'])) . '</p>';
            }, $args['vars']['coresync_preview_product']->coresync_category_feature_preview ?? []));
        });
        $product = (object) [
            'id' => 100,
            'brand' => 'BrandCo', 'variant' => (object) ['sku' => 'SKU-1'], 'main_features' => $legacyTile,
        ];
        if ($preview !== null) {
            $product->coresync_category_feature_preview = $preview[100] ?? [];
        }
        $smarty->assign('product', $product);
        $panel = $smarty->fetch('string:' . $this->fragment('features.tpl', '{* catalog_features filter *}', '{* Other filters *}'));
        $tile = $smarty->fetch('string:' . $this->fragment('product_list.tpl', '{$has_managed_preview = ', '<div class="product_preview__bottom">', '</div>'));

        return [$panel, $tile];
    }

    private function parse(array $facets, array $values, string $uri, ?array $seo = null)
    {
        $seoHelper = $this->createMock(SeoFilterHelper::class);
        $seoHelper->method('getActivePage')->willReturn($seo === null ? null : (object) ['currentFeatures' => $seo]);
        $helper = $this->getMockBuilder(FilterHelper::class)->setConstructorArgs([
            $this->createMock(EntityFactory::class), $this->createMock(Settings::class),
            $this->createMock(Request::class), $this->createMock(Router::class), $this->createMock(Design::class),
            $this->createMock(FrontTranslations::class), $seoHelper,
        ])->onlyMethods(['getFeaturesValues'])->getMock();
        $helper->method('getFeaturesValues')->willReturn($values);
        $helper->setFeatures($facets);
        return $helper->getCurrentFeatures($uri);
    }

    private function fragment(string $file, string $start, string $end, string $trimClosing = ''): string
    {
        $data = file_get_contents($this->host() . '/design/artaz/html/' . $file);
        $begin = strpos($data, $start);
        self::assertNotFalse($begin);
        $finish = strpos($data, $end, $begin);
        self::assertNotFalse($finish);
        $part = substr($data, $begin, $finish - $begin);
        if ($trimClosing !== '') {
            $part = substr($part, 0, strrpos($part, $trimClosing));
        }
        return $part;
    }

    private function fixtureRows(?array $rules): array
    {
        $data = ['features' => $rules];
        $encoded = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $line = json_encode(['external_id' => self::NODE, 'hash' => hash('sha256', $encoded), 'data' => $data], JSON_THROW_ON_ERROR);
        $path = tempnam(sys_get_temp_dir(), 'catfilt-421');
        try {
            file_put_contents($path, gzencode($rules === null ? '' : $line . "\n"));
            $result = (new NdjsonGzReader())->readAll($path);
            $count = $rules === null ? 0 : 1;
            self::assertSame(['total' => $count, 'valid' => $count, 'broken' => 0], $result['stats']);
            return $result['lines'];
        } finally {
            unlink($path);
        }
    }

    private function activateFixture(?array $rows, array $dictionary, ?array $previous): ?array
    {
        if ($rows === null) {
            return $previous;
        }
        foreach ($rows as $row) {
            self::assertSame(self::NODE, $row['external_id']);
            self::assertSame(hash('sha256', json_encode($row['data'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)), $row['hash']);
            $filters = $preview = [];
            foreach ($row['data']['features'] as $rule) {
                if (!isset($dictionary[$rule['feature_external_id']])) {
                    return $previous;
                }
                $id = $dictionary[$rule['feature_external_id']];
                if ($rule['show_in_filter']) {
                    $filters[] = $id;
                }
                if ($rule['show_in_preview']) {
                    $preview[] = $id;
                }
            }
            return [$filters, $preview];
        }
        return null;
    }

    private function smarty(): Smarty
    {
        $smarty = new Smarty();
        $smarty->setCompileDir(sys_get_temp_dir());
        $smarty->force_compile = true;
        return $smarty;
    }

    private function host(): string
    {
        return getenv('CORESYNC_OKAY_ROOT') ?: '/host';
    }

    private function entityFactory(FeaturesEntity $features, FeaturesValuesEntity $values): EntityFactory
    {
        $factory = $this->createMock(EntityFactory::class);
        $factory->method('get')->willReturnMap([
            [FeaturesEntity::class, $features],
            [FeaturesValuesEntity::class, $values],
        ]);

        return $factory;
    }
}
