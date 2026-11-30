<?php

declare(strict_types=1);

namespace Tests\Modules\Format\CoreSync;

use Okay\Core\EntityFactory;
use Okay\Core\Modules\Modules;
use Okay\Modules\Format\CoreSync\Core\Apply\FilterSeoSiteReader;
use Okay\Modules\Format\CoreSync\Core\Exceptions\ManifestException;
use Okay\Modules\Format\CoreSync\Core\ProductContentLanguageCatalog;
use Okay\Modules\Format\SeoFilter\Entities\SeoFilterEntity;
use PHPUnit\Framework\TestCase;

final class FilterSeoSiteReaderConditionsTest extends TestCase
{
    /** @dataProvider seoFilterForms */
    public function testVisibleLandingKeepsFeatureFilterable(array $row, array $legacyFeatures, array $legacyRanges, int $brandId): void
    {
        $reader = $this->reader([(object) (['page_id' => 246] + $row)], $legacyFeatures, $legacyRanges, $brandId);

        $this->expectException(ManifestException::class);
        $this->expectExceptionMessage('category 4, feature 238, landing 246');
        $reader->assertCategoryFeatureTransition($this->policy(true), $this->policy(false));
    }

    public function seoFilterForms(): array
    {
        $value = ['feature_id' => '238', 'feature_value_id' => '901', 'min' => '0.00', 'max' => '0.00'];
        $range = ['feature_id' => '238', 'feature_value_id' => '0', 'min' => '10.00', 'max' => '50.00'];
        return [
            '0.0.1 one value' => [$value, ['installation' => [901 => 'floor']], [], 0],
            '0.0.1 range only' => [$range, [], [238 => ['min' => '10.00', 'max' => '50.00']], 0],
            '0.0.1 brand and value' => [$value, ['installation' => [901 => 'floor']], [], 5],
            '0.0.2 relation objects' => [$value, [(object) $value], [], 0],
            '0.1.0 relation objects' => [$range, [(object) $range], [], 0],
        ];
    }

    /** @dataProvider invalidRows */
    public function testUnreadableRelationHoldsWithTheLandingId(object $row): void
    {
        $reader = $this->reader([$row]);
        $this->expectException(ManifestException::class);
        $this->expectExceptionMessage('landing 246');
        $reader->assertCategoryFeatureTransition($this->policy(true), $this->policy(false));
    }

    public function invalidRows(): array
    {
        return [
            'zero' => [(object) ['page_id' => '246', 'feature_id' => '0']],
            'non-numeric' => [(object) ['page_id' => '246', 'feature_id' => '238x']],
            'missing' => [(object) ['page_id' => '246']],
        ];
    }

    public function testUnchangedPolicyAndUnrelatedFieldAreAllowed(): void
    {
        $reader = $this->reader([(object) ['page_id' => '246', 'feature_id' => '238']]);
        $before = $this->policy(true);
        $reader->assertCategoryFeatureTransition($before, $before);
        self::assertSame([], $reader->reads);

        $after = $before;
        $after[4][1]['show_in_filter'] = false;
        $reader->assertCategoryFeatureTransition($before, $after);
        self::assertSame([[246]], $reader->reads);
    }

    private function reader(array $rows, array $features = [], array $ranges = [], int $brandId = 0): FilterSeoSiteReader
    {
        $landings = new class((object) ['id' => '246', 'brand_id' => $brandId, 'features' => $features, 'ranges' => $ranges]) {
            private $page;

            public function __construct(object $page)
            {
                $this->page = $page;
            }

            public function find(array $filter): array
            {
                TestCase::assertSame(['category_id' => 4, 'visible' => 1], $filter);
                return [$this->page];
            }

            public function bindFeatures(array $pages): array
            {
                return $pages;
            }
        };
        $factory = $this->createMock(EntityFactory::class);
        $factory->method('get')->with(SeoFilterEntity::class)->willReturn($landings);
        $modules = $this->createMock(Modules::class);
        $modules->method('isActiveModule')->with('Format', 'SeoFilter')->willReturn(true);

        $reader = new class($factory, $this->createMock(ProductContentLanguageCatalog::class), null, $modules) extends FilterSeoSiteReader {
            public $rows;
            public $reads = [];

            protected function readLandingConditions(array $pageIds): array
            {
                $this->reads[] = $pageIds;
                return $this->rows;
            }
        };
        $reader->rows = $rows;
        return $reader;
    }

    private function policy(bool $show): array
    {
        return [4 => [
            ['feature_id' => 238, 'show_in_filter' => $show],
            ['feature_id' => 239, 'show_in_filter' => true],
        ]];
    }
}
