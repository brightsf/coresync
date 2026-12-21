<?php

declare(strict_types=1);

namespace Tests\Modules\Format\CoreSync;

use Okay\Core\EntityFactory;
use Okay\Core\Languages;
use Okay\Core\Settings;
use Okay\Entities\BrandsEntity;
use Okay\Entities\CategoriesEntity;
use Okay\Entities\FeaturesEntity;
use Okay\Entities\FeaturesValuesEntity;
use Okay\Entities\ImagesEntity;
use Okay\Entities\ProductsEntity;
use Okay\Entities\VariantsEntity;
use Okay\Modules\Format\CoreSync\Core\Apply\Applier;
use Okay\Modules\Format\CoreSync\Core\Apply\ApplyStats;
use Okay\Modules\Format\CoreSync\Core\Apply\FilterSeoRowValidator;
use Okay\Modules\Format\CoreSync\Core\Contract;
use Okay\Modules\Format\CoreSync\Core\Exceptions\CoreSyncException;
use Okay\Modules\Format\CoreSync\Core\Exceptions\ManifestException;
use Okay\Modules\Format\CoreSync\Core\NdjsonGzReader;
use Okay\Modules\Format\CoreSync\Core\ProductContentLanguageCatalog;
use Okay\Modules\Format\CoreSync\Core\ProductV3Validator;
use Okay\Modules\Format\CoreSync\Entities\CoreSyncCategoryImagesEntity;
use Okay\Modules\Format\CoreSync\Entities\CoreSyncImagesEntity;
use Okay\Modules\Format\CoreSync\Entities\CoreSyncMapEntity;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Tests\Modules\Format\CoreSync\Support\BrandsEntityStub;
use Tests\Modules\Format\CoreSync\Support\CategoriesEntityStub;
use Tests\Modules\Format\CoreSync\Support\CoreSyncCategoryImagesEntityStub;
use Tests\Modules\Format\CoreSync\Support\CoreSyncImagesEntityStub;
use Tests\Modules\Format\CoreSync\Support\FakeImageDownloader;
use Tests\Modules\Format\CoreSync\Support\FeaturesEntityStub;
use Tests\Modules\Format\CoreSync\Support\ImagesEntityStub;
use Tests\Modules\Format\CoreSync\Support\InMemoryCheckpointStore;
use Tests\Modules\Format\CoreSync\Support\LocalizedFeatureValuesStub;
use Tests\Modules\Format\CoreSync\Support\MapEntityStub;
use Tests\Modules\Format\CoreSync\Support\ProductsEntityStub;
use Tests\Modules\Format\CoreSync\Support\ReadCountingEntity;
use Tests\Modules\Format\CoreSync\Support\RedirectsEntityStub;
use Tests\Modules\Format\CoreSync\Support\VariantsEntityStub;

require_once __DIR__ . '/Support/ApplierStubs.php';
require_once __DIR__ . '/Support/InMemoryCheckpointStore.php';
require_once __DIR__ . '/Support/LocalizedFeatureValuesStub.php';
require_once __DIR__ . '/Support/ReadCountingEntity.php';

/**
 * SYS-25: повтор неизменённого снимка не читает базу по строке. Число чтений не зависит от числа
 * товаров, опций, брендов и фото, при этом данные прочитаны: порча любой строки витрины видна.
 */
final class FastSkipApplyTest extends TestCase
{
    /** @var string */
    private $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/coresync-fast-skip-' . bin2hex(random_bytes(8));
        mkdir($this->dir, 0700);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->dir);
    }

    public function testReplayReadsDoNotGrowWithTheCatalog(): void
    {
        $reads = [];
        foreach ([10, 60] as $size) {
            $env = $this->environment();
            $snapshot = $this->snapshot($size);
            $first = $this->apply($env, $snapshot);
            self::assertSame(2 * $size + 3, $first->upserted); // товары, бренды, категория, две характеристики
            self::assertCount(2 * $size, $env->stub['images']->rows, 'fixture must install every image');

            $before = $this->state($env);
            $env->resetReads();
            $second = $this->apply($env, $snapshot);
            self::assertSame(['skipped' => 2 * $size + 3], array_filter($second->toArray()));
            self::assertSame($before, $this->state($env));
            $reads[$size] = $env->readCounts();
        }
        // Бренд сверяется с витриной по id, это одно чтение на бренд; остальное не растёт вовсе.
        $reads[10]['brands'] -= 10;
        $reads[60]['brands'] -= 60;
        self::assertSame($reads[10], $reads[60]);
        self::assertGreaterThan(0, $reads[60]['values'], 'feature values must be read');
        self::assertGreaterThan(0, $reads[60]['products'], 'mapped products must be read');
        self::assertGreaterThan(0, $reads[60]['images'], 'installed images must be read');
    }

    /** Чтение пачкой обязано видеть содержимое строк, а не только их число. */
    public function testReplayStillSeesDamagedRows(): void
    {
        $snapshot = $this->snapshot(12);

        $env = $this->environment();
        $this->apply($env, $snapshot);
        $env->stub['images']->rows[7]['filename'] = 'foreign.jpg';
        $this->apply($env, $snapshot);
        $states = [];
        foreach ($env->stub['map']->rows as $row) {
            if ($row['entity_type'] === Contract::ENTITY_PRODUCT) {
                $states[$row['image_state']][] = $row['external_id'];
            }
        }
        self::assertSame(['done' => 11, 'pending' => 1], array_map('count', $states));

        $env = $this->environment();
        $this->apply($env, $snapshot);
        $env->stub['products']->rows[5]['url'] = '';
        $this->assertAborts($env, $snapshot, 'v5 mapped product structure target invalid');

        $env = $this->environment();
        $this->apply($env, $snapshot);
        $env->stub['values']->rows[$this->valueId($env, '101:9005')]['feature_id'] = 999;
        $this->assertAborts($env, $snapshot, 'feature v5 mapped option target mismatch');

        $env = $this->environment();
        $this->apply($env, $snapshot);
        unset($env->stub['values']->rows[$this->valueId($env, '101:9005')]);
        $this->assertAborts($env, $snapshot, 'feature v5 mapped option target mismatch');

        $env = $this->environment();
        $this->apply($env, $snapshot);
        $env->stub['brands']->rows[4]['coresync_external_id'] = '305'; // метка чужого бренда
        $stats = new ApplyStats();
        self::assertSame(Contract::STATUS_FAILED, $this->exchange($env, $snapshot, $stats));
        self::assertGreaterThan(0, $stats->conflicts);
    }

    public function testChangedProductAfterSkippedOnesIsApplied(): void
    {
        $env = $this->environment();
        $this->apply($env, $this->snapshot(12));
        $changed = $this->snapshot(12, function (array &$features, array &$products): void {
            $products[9]['data']['feature_values'][0] = ['feature_external_id' => '101', 'option_external_id' => '9003', 'value' => 'Опция 3'];
            $products[9]['data']['variants'][0]['price']['amount'] = '777.00';
        });

        $env->resetReads();
        $stats = $this->apply($env, $changed);
        self::assertSame(1, $stats->updated);
        self::assertSame(1, $stats->featureLinksAdded);
        self::assertSame(1, $stats->featureLinksRemoved);
        $productId = $this->localId($env, Contract::ENTITY_PRODUCT, '1010');
        self::assertSame([$this->valueId($env, '101:9003'), $this->valueId($env, '102:9500')], $this->links($env, $productId));
        self::assertSame('777.00', $env->stub['variants']->rows[$this->localId($env, Contract::ENTITY_VARIANT, '2010')]['price']);

        $again = $this->apply($env, $changed);
        self::assertSame(0, $again->updated);
    }

    /** Переименованная опция пишется в этом же прогоне, следующий товар обязан видеть новое значение. */
    public function testProductAfterValueWriteUsesTheWrittenValue(): void
    {
        $env = $this->environment();
        $this->apply($env, $this->snapshot(12));
        $changed = $this->snapshot(12, function (array &$features, array &$products): void {
            foreach (['Опция 5' => 'Новая 5'] as $from => $to) {
                $option = &$features[0]['data']['option_records'][4];
                self::assertSame($from, $option['value']);
                $option['value'] = $to;
                $option['translations'][0]['value'] = $to;
                $option['translations'][1]['value'] = $to . ' uk';
                unset($option);
            }
            $features[0]['data']['option_records'][] = $this->option('9900', 'Свежая');
            $features[0]['data']['options'] = array_column($features[0]['data']['option_records'], 'value');
            $products[4]['data']['feature_values'][0]['value'] = 'Новая 5';
            $products[6]['data']['feature_values'][0] = ['feature_external_id' => '101', 'option_external_id' => '9900', 'value' => 'Свежая'];
        });

        $stats = $this->apply($env, $changed);
        self::assertSame(3, $stats->updated); // характеристика и два товара
        $renamed = $this->valueId($env, '101:9005');
        self::assertSame(['ru' => 'Новая 5', 'uk' => 'Новая 5 uk'], $env->stub['values']->labelsOf($renamed));
        self::assertContains($renamed, $this->links($env, $this->localId($env, Contract::ENTITY_PRODUCT, '1005')));
        self::assertSame([$this->valueId($env, '102:9500'), $this->valueId($env, '101:9900')],
            $this->links($env, $this->localId($env, Contract::ENTITY_PRODUCT, '1007')));
    }

    /** Список брендов сбрасывается созданием бренда: следующая строка с тем же адресом видит чужую метку. */
    public function testBrandCreatedInThisRunIsVisibleToTheNextBrandLine(): void
    {
        $env = $this->environment();
        $snapshot = $this->snapshot(12, static function (array &$features, array &$products, array &$brands): void {
            $brands[6]['data']['slug'] = $brands[5]['data']['slug'];
        });
        $stats = new ApplyStats();
        $this->exchange($env, $snapshot, $stats);
        self::assertSame(1, $stats->conflicts);
        self::assertCount(11, $env->stub['brands']->rows);
        self::assertSame(1, count(array_keys(array_column($env->stub['brands']->rows, 'url'), 'brand-6', true)));
    }

    /** @dataProvider batchFailures */
    public function testDatabaseFailureInABatchAbortsTheRun(string $entity, callable $when): void
    {
        $env = $this->environment();
        $snapshot = $this->snapshot(12);
        $this->apply($env, $snapshot);
        $hits = 0;
        $env->proxy[$entity]->onRead = static function (string $method, $filter) use ($when, &$hits): void {
            if ($when($method, $filter)) {
                $hits++;
                throw new CoreSyncException('CoreSync apply: БД недоступна при чтении карты');
            }
        };
        $before = $this->state($env);
        try {
            $this->exchange($env, $snapshot, new ApplyStats());
            self::fail('batch failure must abort the run');
        } catch (CoreSyncException $e) {
            self::assertStringContainsString('БД недоступна', $e->getMessage());
        }
        self::assertSame(1, $hits, 'the run stops at the first failed read');
        self::assertSame($before, $this->state($env));
    }

    public function batchFailures(): array
    {
        $ids = static function (string $method, $filter): bool {
            return $method === 'find' && is_array($filter['id'] ?? null) && count($filter['id']) > 1;
        };

        return [
            'map type' => ['map', static function (string $method, $filter): bool {
                return $method === 'find' && $filter === ['entity_type' => Contract::ENTITY_FEATURE_VALUE];
            }],
            'brands' => ['brands', static function (string $method, $filter): bool {
                return $method === 'find' && $filter === [];
            }],
            'values of a feature' => ['values', static function (string $method, $filter): bool {
                return $method === 'find' && array_keys($filter) === ['feature_id'];
            }],
            'images' => ['images', $ids],
        ];
    }

    /** Кеш живёт один apply(): второй вызов того же Applier видит правку, сделанную между прогонами. */
    public function testCacheDoesNotOutliveOneApply(): void
    {
        $env = $this->environment();
        $snapshot = $this->snapshot(12);
        $this->apply($env, $snapshot);
        $this->apply($env, $snapshot);

        foreach ($env->stub['map']->rows as $id => $row) {
            if ($row['entity_type'] === Contract::ENTITY_PRODUCT && $row['external_id'] === '1003') {
                $env->stub['map']->rows[$id]['applied_hash'] = null;
            }
        }
        $stats = $this->apply($env, $snapshot);
        self::assertSame(1, $stats->upserted + $stats->updated);

        unset($env->stub['values']->rows[$this->valueId($env, '101:9001')]);
        $this->assertAborts($env, $snapshot, 'feature v5 mapped option target mismatch');
    }

    // ------------------------------------------------------------------ fixtures

    private function assertAborts(object $env, array $snapshot, string $message): void
    {
        try {
            $this->exchange($env, $snapshot, new ApplyStats());
            self::fail('run must abort: ' . $message);
        } catch (ManifestException $e) {
            self::assertStringContainsString($message, $e->getMessage());
        }
    }

    private function valueId(object $env, string $key): int
    {
        return $this->localId($env, Contract::ENTITY_FEATURE_VALUE, $key);
    }

    private function localId(object $env, string $type, string $externalId): int
    {
        return (int) $env->stub['map']->findOne(['entity_type' => $type, 'external_id' => $externalId])->local_id;
    }

    /** @return array<int, int> */
    private function links(object $env, int $productId): array
    {
        $ids = array_map('intval', array_column($env->stub['values']->getProductValuesIds([$productId]), 'value_id'));
        sort($ids);

        return $ids;
    }

    private function state(object $env): string
    {
        $state = [];
        foreach ($env->stub as $name => $stub) {
            $state[$name] = [$stub->rows, $stub->labels ?? null, $stub->productValues ?? null, $stub->productCategories ?? null];
        }

        return json_encode($state, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    }

    private function option(string $id, string $label): array
    {
        return ['external_id' => $id, 'translations' => [
            ['language' => 'ru', 'value' => $label], ['language' => 'uk', 'value' => $label . ' uk'],
        ], 'value' => $label];
    }

    private function feature(string $id, string $name, array $options): array
    {
        return ['external_id' => $id, 'data' => ['filterable' => true, 'name' => $name, 'option_records' => $options,
            'options' => array_column($options, 'value'),
            'translations' => [['language' => 'ru', 'name' => $name], ['language' => 'uk', 'name' => $name . ' uk']],
            'type' => 'select', 'unit' => null]];
    }

    /** N товаров, у каждого свой бренд, своя опция, общая опция и два фото. */
    private function snapshot(int $size, ?callable $change = null): array
    {
        $options = $brands = $products = [];
        for ($i = 1; $i <= $size; $i++) {
            $options[] = $this->option((string) (9000 + $i), 'Опция ' . $i);
            $brands[] = ['external_id' => (string) (300 + $i),
                'data' => ['is_active' => true, 'name' => 'Бренд ' . $i, 'slug' => 'brand-' . $i]];
            $images = [];
            foreach ([0, 1] as $sort) {
                $url = 'https://cdn.example/' . $i . '-' . $sort . '.jpg';
                $images[] = ['sort' => $sort, 'url' => $url, 'url_hash' => hash('sha256', $url)];
            }
            $products[] = ['external_id' => (string) (1000 + $i), 'data' => [
                'brand_external_id' => (string) (300 + $i),
                'categories' => ['additional' => [], 'primary' => '6460'],
                'description_html' => null, 'documents' => [],
                'feature_values' => [
                    ['feature_external_id' => '101', 'option_external_id' => (string) (9000 + $i), 'value' => 'Опция ' . $i],
                    ['feature_external_id' => '102', 'option_external_id' => '9500', 'value' => 'Общая'],
                ],
                'images' => $images, 'name' => 'Товар ' . $i,
                'seo' => ['description' => null, 'keywords' => null, 'title' => null],
                'slug' => 'tovar-' . $i,
                'translations' => [['description_html' => '', 'language' => 'ru', 'name' => 'Товар ' . $i],
                    ['description_html' => '', 'language' => 'uk', 'name' => 'Товар ' . $i . ' uk']],
                'variants' => [['external_id' => (string) (2000 + $i), 'price' => ['amount' => '100.00', 'currency' => 'UAH'],
                    'sku' => 'S-' . $i, 'stock' => 3]],
                'visible' => true]];
        }
        $features = [$this->feature('101', 'Серия', $options),
            $this->feature('102', 'Материал', [$this->option('9500', 'Общая')])];
        $categories = [['external_id' => '6460', 'data' => ['image' => null, 'is_active' => true,
            'parent_external_id' => null, 'position' => 0, 'source_identity' => ['namespace' => 'okaysat',
            'instance' => 'i18n-fixture', 'entity' => 'category', 'id' => '6460'], 'translations' => [
                ['language' => 'ru', 'name' => 'Насосы', 'slug' => 'nasosy'],
                ['language' => 'uk', 'name' => 'Насоси', 'slug' => 'nasosy']]]]];
        if ($change !== null) {
            $change($features, $products, $brands);
        }
        $files = [];
        foreach (['categories' => $categories, 'brands' => $brands, 'features' => $features,
            'products-0001' => $products, 'redirects' => []] as $name => $rows) {
            $bytes = '';
            foreach ($rows as $row) {
                $row['hash'] = FilterSeoRowValidator::canonicalHash($row['data']);
                $bytes .= json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
            }
            $bytes = (string) gzencode($bytes);
            file_put_contents($this->dir . '/' . $name . '.ndjson.gz', $bytes);
            $files[] = ['name' => $name . '.ndjson.gz', 'sha256' => hash('sha256', $bytes), 'bytes' => strlen($bytes),
                'rows' => count($rows)];
        }

        return ['schema_version' => '5.0.0', 'snapshot_version' => 1, 'channel_code' => 'site-a', 'language' => 'ru',
            'currency' => 'UAH', 'sync_mode' => 'full', 'absent_policy' => 'out_of_stock',
            'product_content_languages' => ['ru', 'uk'], 'files' => $files,
            'counts' => ['categories' => 1, 'brands' => $size, 'features' => 2, 'products' => $size,
                'variants' => $size, 'redirects' => 0]];
    }

    private function apply(object $env, array $snapshot): ApplyStats
    {
        $stats = new ApplyStats();
        $env->log->lines = [];
        self::assertSame(Contract::STATUS_APPLIED, $this->exchange($env, $snapshot, $stats), implode(' | ', $env->log->lines));

        return $stats;
    }

    private function exchange(object $env, array $snapshot, ApplyStats $stats): string
    {
        return $env->applier->apply($snapshot, $this->dir, new InMemoryCheckpointStore(), static function (): bool {
            return false;
        }, $stats);
    }

    private function environment(): object
    {
        $plan = (string) json_encode(['schema' => 1, 'source_instance' => 'i18n-fixture', 'channel_code' => 'site-a',
            'parents' => [], 'options' => [], 'holds' => [], 'preserve_mapped_stock' => false,
            'preserve_mapped_product_structure' => true]);
        file_put_contents($this->dir . '/plan.json', $plan);
        $state = (object) ['lang' => 1];
        $languages = $this->createMock(Languages::class);
        $languages->method('getAllLanguages')->willReturn([
            (object) ['id' => 1, 'href_lang' => 'ru'], (object) ['id' => 2, 'href_lang' => 'uk'],
        ]);
        $languages->method('getLangId')->willReturnCallback(static function () use ($state): int {
            return $state->lang;
        });
        $languages->method('setLangId')->willReturnCallback(static function ($id) use ($state): void {
            $state->lang = (int) $id;
        });
        $products = new ProductsEntityStub();
        $products->languageIdResolver = static function () use ($state): int {
            return $state->lang;
        };
        $stub = ['map' => new MapEntityStub(), 'categories' => new CategoriesEntityStub(), 'brands' => new BrandsEntityStub(),
            'features' => new FeaturesEntityStub(), 'values' => new LocalizedFeatureValuesStub(static function () use ($state): int {
                return $state->lang;
            }), 'products' => $products, 'variants' => new VariantsEntityStub(), 'images' => new ImagesEntityStub(),
            'durable' => new CoreSyncImagesEntityStub(), 'category_images' => new CoreSyncCategoryImagesEntityStub(),
            'redirects' => new RedirectsEntityStub()];
        $proxy = array_map(static function ($entity): ReadCountingEntity {
            return new ReadCountingEntity($entity);
        }, $stub);
        $classes = [CoreSyncMapEntity::class => 'map', CategoriesEntity::class => 'categories', BrandsEntity::class => 'brands',
            FeaturesEntity::class => 'features', FeaturesValuesEntity::class => 'values', ProductsEntity::class => 'products',
            VariantsEntity::class => 'variants', ImagesEntity::class => 'images', CoreSyncImagesEntity::class => 'durable',
            CoreSyncCategoryImagesEntity::class => 'category_images', Applier::REDIRECTS_ENTITY_CLASS => 'redirects'];
        $factory = $this->createMock(EntityFactory::class);
        $factory->method('get')->willReturnCallback(static function (string $class) use ($classes, $proxy) {
            return $proxy[$classes[$class]];
        });
        $settings = $this->createMock(Settings::class);
        $settings->method('get')->willReturnCallback(function (string $key) use ($plan) {
            if ($key === Contract::SETTINGS_KEY) {
                return ['currency_map' => ['UAH' => 7], 'lang_id' => 1, 'source_instance' => 'i18n-fixture',
                    'channel_code' => 'site-a', 'v5_adoption_plan_path' => $this->dir . '/plan.json',
                    'v5_adoption_plan_sha256' => hash('sha256', $plan)];
            }

            return null;
        });
        $log = new class extends AbstractLogger {
            /** @var list<string> */
            public $lines = [];

            public function log($level, $message, array $context = []): void
            {
                $this->lines[] = $level . ': ' . $message;
            }
        };
        $applier = new Applier($factory, $settings, new NdjsonGzReader(), $languages, $log, new FakeImageDownloader(),
            null, null, null, new ProductContentLanguageCatalog($languages), new ProductV3Validator());

        return new class($applier, $stub, $proxy, $log) {
            public $applier;
            public $log;
            public $stub;
            public $proxy;

            public function __construct($applier, array $stub, array $proxy, $log)
            {
                $this->applier = $applier;
                $this->stub = $stub;
                $this->proxy = $proxy;
                $this->log = $log;
            }

            public function resetReads(): void
            {
                foreach ($this->proxy as $entity) {
                    $entity->reset();
                }
            }

            public function readCounts(): array
            {
                return array_map(static function (ReadCountingEntity $entity): int {
                    return $entity->total();
                }, $this->proxy);
            }
        };
    }
}
