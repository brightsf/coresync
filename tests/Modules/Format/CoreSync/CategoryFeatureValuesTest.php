<?php

namespace Tests\Modules\Format\CoreSync;

use Okay\Core\Design;
use Okay\Core\Router;
use Okay\Core\Settings;
use Okay\Modules\Format\CoreSync\Core\Apply\CategoryFeatureSettingsResolver;
use Okay\Modules\Format\CoreSync\Core\Apply\CategoryFeatureSettingsStore;
use Okay\Modules\Format\CoreSync\Frontend\CategoryFeaturePlatformAdapter;
use Okay\Modules\Format\CoreSync\Frontend\CategoryFeatureSettingsExtender;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

final class CategoryFeatureValuesTest extends TestCase
{
    /** @dataProvider routes */
    public function testValuesUseTheCurrentCategoryPolicyBeforeUrlParsing(string $route): void
    {
        $routeProperty = new ReflectionProperty(Router::class, 'currentRouteName');
        $routeProperty->setAccessible(true);
        $previous = $routeProperty->getValue();
        $routeProperty->setValue(null, $route);
        $enabled = true;
        $settings = $this->createMock(Settings::class);
        $settings->method('get')->willReturnCallback(static function ($key) use (&$enabled) {
            if ($key === CategoryFeatureSettingsResolver::ENABLED) { return $enabled; }
            if ($key === CategoryFeatureSettingsResolver::READY) { return true; }
            return [];
        });
        $store = $this->createMock(CategoryFeatureSettingsStore::class);
        $store->method('generation')->willReturn(['version' => 1, 'categories' => [30 => [
            ['feature_id' => 9, 'show_in_filter' => true],
            ['feature_id' => 7, 'show_in_filter' => false],
            ['feature_id' => 4, 'show_in_filter' => true],
        ], 31 => []]]);
        $resolver = new CategoryFeatureSettingsResolver($settings, $store);
        $adapter = $this->createMock(CategoryFeaturePlatformAdapter::class);
        $adapter->method('catalogFeatures')->willReturn([]);
        $extender = new CategoryFeatureSettingsExtender($resolver, $adapter, $this->createMock(Design::class));
        $native = ['category_id' => [30, 31], 'visible' => 1, 'features' => [9 => [91]]];
        try {
            $extender->catalogFeatures([], (object) ['id' => 30]);
            self::assertTrue(method_exists($extender, 'featureValuesFilter'), 'Managed values must bypass the native category-feature JOIN');
            $expected = $native;
            unset($expected['category_id']);
            $expected['coresync_category_features'] = ['category_ids' => [30, 31], 'feature_ids' => [9, 4]];
            self::assertSame($expected, $extender->featureValuesFilter($native));
            $enabled = false;
            self::assertSame($native, $extender->featureValuesFilter($native));
            $enabled = true;
            $extender->catalogFeatures([], (object) ['id' => 31]);
            self::assertSame([], $extender->featureValuesFilter($native)['coresync_category_features']['feature_ids']);
            $extender->catalogFeatures([], (object) ['id' => 99]);
            self::assertSame($native, $extender->featureValuesFilter($native));
        } finally {
            $routeProperty->setValue(null, $previous);
        }
    }

    public function testSitemapUsesExplicitCategoryWithoutChangingStorefrontContext(): void
    {
        $settings = $this->createMock(Settings::class);
        $settings->method('get')->willReturnCallback(static function ($key) {
            return in_array($key, [CategoryFeatureSettingsResolver::ENABLED, CategoryFeatureSettingsResolver::READY], true) ? 1 : [];
        });
        $store = $this->createMock(CategoryFeatureSettingsStore::class);
        $store->method('generation')->willReturn(['version' => 1, 'categories' => [
            30 => [['feature_id' => 9, 'show_in_filter' => true], ['feature_id' => 7, 'show_in_filter' => false]],
        ]]);
        $resolver = new CategoryFeatureSettingsResolver($settings, $store);
        $adapter = $this->createMock(CategoryFeaturePlatformAdapter::class);
        $features = [9 => (object)['id' => 9]];
        $adapter->expects(self::once())->method('catalogFeatures')->with(30, [9], [])->willReturn($features);
        $design = $this->createMock(Design::class);
        $design->expects(self::never())->method('assign');
        $extender = new CategoryFeatureSettingsExtender($resolver, $adapter, $design);
        self::assertTrue(method_exists($extender, 'sitemapFeatures'), 'Sitemap needs its own explicit policy context');
        self::assertSame($features, $extender->sitemapFeatures([], (object)['id' => 30]));
        $native = ['category_id' => [30, 31], 'feature_id' => [9], 'visible' => 1];
        $managed = $extender->sitemapValuesFilter($native, $native, (object)['id' => 30]);
        self::assertSame(['category_ids' => [30, 31], 'feature_ids' => [9]], $managed['coresync_category_features']);
        self::assertArrayNotHasKey('category_id', $managed);
        self::assertSame($native, $extender->sitemapValuesFilter($native, $native, (object)['id' => 99]));
        self::assertSame($native, $extender->featureValuesFilter($native), 'Sitemap does not set the mutable storefront category');
    }

    public function routes(): array
    {
        return [['category'], ['category_features']];
    }
}
