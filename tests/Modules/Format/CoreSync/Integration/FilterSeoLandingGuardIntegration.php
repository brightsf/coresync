<?php

declare(strict_types=1);

namespace Tests\Modules\Format\CoreSync\Integration;

use Okay\Core\Config;
use Okay\Core\Database;
use Okay\Core\EntityFactory;
use Okay\Core\Modules\Modules;
use Okay\Modules\Format\CoreSync\Core\Apply\FilterSeoSiteReader;
use Okay\Modules\Format\CoreSync\Core\Exceptions\ManifestException;
use Okay\Modules\Format\CoreSync\Core\ProductContentLanguageCatalog;
use Okay\Modules\Format\SeoFilter\Init\Init as SeoFilterInit;
use PHPUnit\Framework\TestCase;
use Tests\Modules\Format\SeoFilter\Support\OkayDatabase;

final class FilterSeoLandingGuardIntegration extends TestCase
{
    public function testVisibilityGuardReadsInstalledSeoFilterRelations(): void
    {
        OkayDatabase::reset();
        $pdo = OkayDatabase::pdo();
        $config = OkayDatabase::service(Config::class);
        $legacy = $config->version === '4.2.1';
        $manifest = json_decode(file_get_contents('/workspace/Okay/Modules/Format/SeoFilter/Init/module.json'), true);
        $version = $manifest['version'];
        self::assertTrue($legacy ? $version === '0.0.1' : version_compare($version, '0.1.0', '>='));
        fwrite(STDOUT, "Landing guard on Okay {$config->version}, SeoFilter {$version}, MySQL "
            . $pdo->query('SELECT VERSION()')->fetchColumn() . PHP_EOL);

        OkayDatabase::service(Database::class);
        $pdo->exec("INSERT INTO ok_modules (id,vendor,module_name,version,enabled) VALUES (19,'Format','SeoFilter', '$version',1)");
        $init = new SeoFilterInit(19, 'Format', 'SeoFilter');
        if ($version === '0.0.1') {
            $init->install();
        } else {
            $init->update_0_1_0();
        }
        $pdo->exec("INSERT INTO ok_format__seo_pages (id,category_id,brand_id,name,url,visible,annotation,description) VALUES
            (246,4,NULL,'Floor presses','floor-presses',1,'',''),
            (361,4,5,'Range and brand','press-range',1,'',''),
            (247,4,NULL,'Hidden','hidden-presses',0,'',''),
            (605,3,NULL,'Other category','other-category',1,'','')");
        $pdo->exec('INSERT INTO ok_format__seo_pages_features (page_id,feature_id,feature_value_id,min,max)
            VALUES (246,238,901,0,0),(361,529,0,10,50),(247,239,902,0,0),(605,239,902,0,0)');
        $modules = $this->createMock(Modules::class);
        $modules->method('isActiveModule')->with('Format', 'SeoFilter')->willReturn(true);
        $reader = new FilterSeoSiteReader(
            OkayDatabase::service(EntityFactory::class),
            $this->createMock(ProductContentLanguageCatalog::class),
            null,
            $modules,
            $config
        );
        $before = [4 => [
            ['feature_id' => 238, 'show_in_filter' => true],
            ['feature_id' => 529, 'show_in_filter' => true],
            ['feature_id' => 239, 'show_in_filter' => true],
        ]];
        $reader->assertCategoryFeatureTransition($before, $before);
        foreach ([238 => 246, 529 => 361] as $featureId => $pageId) {
            $after = $before;
            foreach ($after[4] as &$rule) {
                if ($rule['feature_id'] === $featureId) {
                    $rule['show_in_filter'] = false;
                }
            }
            unset($rule);
            $this->assertHeld($reader, $before, $after, "category 4, feature $featureId, landing $pageId");
        }
        $after = $before;
        $after[4][2]['show_in_filter'] = false;
        $reader->assertCategoryFeatureTransition($before, $after);
        self::assertSame(4, (int) $pdo->query('SELECT COUNT(*) FROM ok_format__seo_pages_features')->fetchColumn());
        $pdo->exec('UPDATE ok_format__seo_pages_features SET feature_id=0 WHERE page_id=361');
        $this->assertHeld($reader, $before, $after, 'Unreadable SEO condition for landing 361');
        $pdo->exec('DROP TABLE ok_format__seo_pages_features');
        $this->assertHeld($reader, $before, $after, 'Cannot read SEO conditions for landing');
    }

    private function assertHeld(FilterSeoSiteReader $reader, array $before, array $after, string $message): void
    {
        try {
            $reader->assertCategoryFeatureTransition($before, $after);
            self::fail('Expected publication to be held');
        } catch (ManifestException $e) {
            self::assertStringContainsString($message, $e->getMessage());
        }
    }
}
