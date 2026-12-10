<?php

namespace Okay\Modules\Format\CoreSync\Frontend {
    // The interface is owned by stream 5 and is present on the integration branch.
    if (!interface_exists(CategoryFeaturePlatformAdapter::class)) {
        interface CategoryFeaturePlatformAdapter
        {
            public function catalogFeatures(int $categoryId, array $orderedLocalFeatureIds, array $nativeFeatures): array;
            public function previewValues(array $productIds, array $orderedLocalFeatureIds): array;
        }
    }
}

namespace Tests\Modules\Format\CoreSync {
    use Okay\Core\EntityFactory;
    use Okay\Core\Settings;
    use Okay\Entities\FeaturesEntity;
    use Okay\Entities\FeaturesValuesEntity;
    use Okay\Modules\Format\CoreSync\Frontend\Okay421CategoryFeatureAdapter;
    use PHPUnit\Framework\TestCase;

    final class CategoryFeatureSettingsOkay421Test extends TestCase
    {
        public function testManagedFacetOrderReplacesLegacyFlagsAndIncludesMappedVisibleDefinitions(): void
        {
            $on = (object) ['id' => 7, 'name' => 'Legacy', 'in_filter' => 1, 'url' => 'legacy'];
            $switch = (object) ['id' => 9, 'name' => 'Flow', 'in_filter' => 0, 'position' => 80, 'url' => 'flow'];
            $visible = (object) ['id' => 4, 'name' => 'Size', 'in_filter' => 0, 'position' => 1, 'url' => 'size'];
            $features = $this->createMock(FeaturesEntity::class);
            $features->expects(self::once())->method('find')
                ->with(['id' => [9, 4, 12], 'visible' => 1])->willReturn([$visible, $switch]);
            $values = $this->createMock(FeaturesValuesEntity::class);
            $adapter = new Okay421CategoryFeatureAdapter($this->entityFactory($features, $values));

            $result = $adapter->catalogFeatures(30, [9, 4, 12], [7 => $on]);
            self::assertSame([9, 4], array_keys($result));
            self::assertSame(['flow', 'size'], array_column($result, 'url'));
            self::assertSame([0, 1], array_column($result, 'position'));
            self::assertSame(1, $result[9]->in_filter);
            self::assertSame(0, $switch->in_filter);
            self::assertSame(80, $switch->position);
            self::assertSame([], $adapter->catalogFeatures(30, [], [7 => $on]), 'empty managed policy');
        }

        public function testNativeCalculatedAvailabilitySurvivesEvenAnEmptyManagedPolicy(): void
        {
            $available = (object) ['id' => 20, 'name' => 'Available', 'position' => -1, 'url' => 'available'];
            $unrelated = (object) ['id' => 21, 'name' => 'Legacy facet', 'url' => 'legacy'];
            $settings = $this->createMock(Settings::class);
            $settings->method('get')->with('format__filter_available_feature')->willReturn('20');
            $features = $this->createMock(FeaturesEntity::class);
            $features->expects(self::once())->method('find')->with(['id' => [20], 'visible' => 1])->willReturn([$available]);
            $adapter = new Okay421CategoryFeatureAdapter(
                $this->entityFactory($features, $this->createMock(FeaturesValuesEntity::class)),
                $settings
            );

            $result = $adapter->catalogFeatures(30, [], [21 => $unrelated, 20 => $available]);
            self::assertSame([20], array_keys($result));
            self::assertSame(0, $result[20]->position);
            self::assertSame(-1, $available->position);
            self::assertSame([], $adapter->catalogFeatures(30, [], [21 => $unrelated]));
            self::assertSame([20], array_keys($adapter->catalogFeatures(30, [20], [20 => $available])));
        }

        public function testPreviewReadsCurrentLanguageAndValuesForOnlyTheseProductsInPolicyOrder(): void
        {
            $features = $this->createMock(FeaturesEntity::class);
            $features->expects(self::once())->method('find')->with(['id' => [9, 4], 'visible' => 1])
                ->willReturn([(object) ['id' => 4, 'name' => 'Розмір'], (object) ['id' => 9, 'name' => 'Витрата']]);
            $values = $this->createMock(FeaturesValuesEntity::class);
            $values->expects(self::once())->method('getProductValuesIds')->with([100, 200, 300])->willReturn([
                (object) ['product_id' => 100, 'value_id' => 2],
                (object) ['product_id' => 100, 'value_id' => 3],
                (object) ['product_id' => 100, 'value_id' => 4],
                (object) ['product_id' => 200, 'value_id' => 3],
                (object) ['product_id' => 100, 'value_id' => 2],
            ]);
            $values->expects(self::once())->method('find')->with(['id' => [2, 3, 4], 'feature_id' => [9, 4]])->willReturn([
                (object) ['id' => 3, 'feature_id' => 4, 'value' => 'Малий'],
                (object) ['id' => 4, 'feature_id' => 9, 'value' => '0'],
                (object) ['id' => 2, 'feature_id' => 9, 'value' => '20 л/хв'],
            ]);
            $adapter = new Okay421CategoryFeatureAdapter($this->entityFactory($features, $values));

            self::assertSame([
                100 => [
                    ['feature_id' => 9, 'name' => 'Витрата', 'values' => ['0', '20 л/хв']],
                    ['feature_id' => 4, 'name' => 'Розмір', 'values' => ['Малий']],
                ],
                200 => [['feature_id' => 4, 'name' => 'Розмір', 'values' => ['Малий']]],
            ], $adapter->previewValues([100, 200, 300], [9, 4]));
            self::assertSame([], $adapter->previewValues([100], []));
            self::assertSame([], $adapter->previewValues([], [9]));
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
}
