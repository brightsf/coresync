<?php

namespace Tests\Modules\Format\CoreSync;

use Okay\Core\Database;
use Okay\Core\Design;
use Okay\Core\Modules\Extender\ChainExtender;
use Okay\Core\Modules\Extender\ExtenderFacade;
use Okay\Core\OkayContainer\OkayContainer;
use Okay\Core\Router;
use Okay\Helpers\ProductsHelper;
use Okay\Modules\Format\CoreSync\Frontend\CategoryFeaturePlatformAdapter;
use Okay\Modules\Format\CoreSync\Frontend\CategoryFeatureSettingsExtender;
use Okay\Modules\Format\CoreSync\Frontend\Okay421CategoryFeatureAdapter;
use PHPUnit\Framework\TestCase;
use Tests\Modules\Format\CoreSync\Support\FakeHostDatabase;
use Tests\Modules\Format\CoreSync\Support\HostContainer;

/**
 * CoreSync 1.11.0 passed `new SR(FeaturesEntity::class)` to the 4.2.1 adapter. In Okay 4.2.1 entities
 * are not container services (EntityFactory->get() hands them out), so every storefront list failed
 * with "Service not found". CategoryFeatureSettingsOkay421Test mocks the entities and could not see it.
 * This test uses the host's real container, EntityFactory and entities; only the database is a fake.
 *
 * Needs the Okay 4.2.1 sources: run the suite with CORESYNC_OKAY_ROOT pointing at a 4.2.1 project
 * (RELEASING.md, second run). On any other host the test skips itself with a CORESYNC-HOST-SKIP reason;
 * tools/php74-suite/host-skip-list.txt documents it, so report.php counts it as host_skips instead of
 * an unexpected skip. A skip on a 4.2.1 host would still fail the gate.
 */
final class Okay421ContainerTest extends TestCase
{
    protected function setUp(): void
    {
        if (HostContainer::hostVersion() !== '4.2.1') {
            $this->markTestSkipped(HostContainer::HOST_SKIP . 'host Okay is '
                . (HostContainer::hostVersion() ?? 'not available') . ', the 4.2.1 container is needed');
        }
    }

    protected function tearDown(): void
    {
        HostContainer::restore();
        $this->setRoute(null);
        $triggers = new \ReflectionProperty(ChainExtender::class, 'triggers');
        $triggers->setAccessible(true);
        $triggers->setValue(null, []);
    }

    public function testExtenderAndAdapterResolveFromTheRealContainerWithRealEntities(): void
    {
        $container = HostContainer::install();
        HostContainer::bindModuleServices($container);

        $extender = $container->get(CategoryFeatureSettingsExtender::class);
        $adapter = $container->get(CategoryFeaturePlatformAdapter::class);

        self::assertInstanceOf(CategoryFeatureSettingsExtender::class, $extender);
        self::assertInstanceOf(Okay421CategoryFeatureAdapter::class, $adapter);
    }

    public function testProductsListChainReachesTheAdapterThroughRealEntities(): void
    {
        $container = HostContainer::install();
        HostContainer::bindModuleServices($container);
        /** @var FakeHostDatabase $db */
        $db = $container->get(Database::class);
        self::assertInstanceOf(FakeHostDatabase::class, $db);

        $db->rowsWhen('/`__settings`/', [
            (object) ['param' => 'theme', 'value' => 'artaz'],
            (object) ['param' => 'format_coresync_category_feature_settings_enabled', 'value' => '1'],
            (object) ['param' => 'format_coresync_category_feature_settings_ready', 'value' => '1'],
        ]);
        $projection = [5 => [['feature_id' => 10, 'show_in_filter' => true, 'show_in_preview' => true]]];
        $db->rowsWhen('/category_feature_settings/i', [
            (object) ['snapshot_version' => 1, 'projection' => json_encode($projection)],
        ]);
        // The most specific statement last: later rules take precedence.
        $db->rowsWhen('/`__features`/', [
            (object) ['id' => 10, 'name' => 'Color', 'visible' => 1, 'position' => 1, 'url' => 'color'],
        ]);
        $db->rowsWhen('/`__products_features_values`/', [
            (object) ['product_id' => 1, 'value_id' => 100],
        ]);
        $db->rowsWhen('/FROM\s+`__features_values`/', [
            (object) ['id' => 100, 'feature_id' => 10, 'value' => 'Red'],
        ]);

        $this->setRoute('category');
        $container->get(Design::class)->assign('category', (object) ['id' => 5]);

        $facade = $container->get(ExtenderFacade::class);
        $facade->newChainExtension(
            [ProductsHelper::class, 'getList'],
            [CategoryFeatureSettingsExtender::class, 'attachPreview']
        );

        $products = ExtenderFacade::execute(
            ProductsHelper::class . '::getList',
            [1 => (object) ['id' => 1]],
            [['category_id' => [5]]]
        );

        self::assertSame(
            [['feature_id' => 10, 'name' => 'Color', 'values' => ['Red']]],
            $products[1]->coresync_category_feature_preview
        );
    }

    private function setRoute(?string $name): void
    {
        $property = new \ReflectionProperty(Router::class, 'currentRouteName');
        $property->setAccessible(true);
        $property->setValue(null, $name);
    }
}
