<?php

namespace Tests\Modules\Format\CoreSync;

use Okay\Core\Languages;
use Okay\Core\OkayContainer\Reference\ServiceReference;
use Okay\Core\Settings;
use Okay\Modules\Format\CoreSync\Core\Apply\FilterSeoRowValidator;
use Okay\Modules\Format\CoreSync\Core\Contract;
use Okay\Modules\Format\CoreSync\Core\Exceptions\ManifestException;
use Okay\Modules\Format\CoreSync\Core\FilterSeoCapability;
use Okay\Modules\Format\CoreSync\Core\ManifestValidator;
use Okay\Modules\Format\CoreSync\Core\ProductContentLanguageCatalog;
use Okay\Modules\Format\CoreSync\Core\SnapshotDownloader;
use PHPUnit\Framework\TestCase;
use Tests\Modules\Format\CoreSync\Support\FakeHttpClient;
use Tests\Modules\Format\CoreSync\Support\FakeSeoFilterExchangeApi;
use Tests\Modules\Format\CoreSync\Support\InMemoryCheckpointStore;

require_once __DIR__ . '/Support/FakeHttpClient.php';
require_once __DIR__ . '/Support/InMemoryCheckpointStore.php';
require_once __DIR__ . '/Support/FakeSeoFilterExchangeApi.php';

/**
 * filter_seo 1.0.0 на границе: заявление способности (describe), допуск ключа манифеста, проверка
 * строк по схемам контракта (golden b2bCRM 5814a34a), устойчивость скачивания и сборка сервисов без
 * Format/SeoFilter.
 */
class FilterSeoContractTest extends TestCase
{
    /** @var FakeSeoFilterExchangeApi */
    private $api;
    /** @var bool */
    private $moduleEnabled = true;
    /** @var bool */
    private $classExists = true;
    /** @var string|null */
    private $staging;

    protected function setUp(): void
    {
        parent::setUp();
        $this->api = new FakeSeoFilterExchangeApi();
    }

    protected function tearDown(): void
    {
        if ($this->staging !== null) {
            array_map('unlink', glob($this->staging . '/*') ?: []);
            @rmdir($this->staging);
        }
        parent::tearDown();
    }

    // ---------------------------------------------------------------- describe

    public function testCapabilityDeclaredWhenAllConditionsHold(): void
    {
        $capabilities = $this->describe($this->capability())['capabilities'];

        $this->assertSame(['version' => '1.0.0'], $capabilities['filter_seo']);
    }

    /** @return array<string, array{0: string}> */
    public function notReadyProvider(): array
    {
        return [
            'нет класса ExchangeApi' => ['class'],
            'модуль выключен или не установлен' => ['module'],
            'другая версия API' => ['api_version'],
            'схема таблиц не готова' => ['schema'],
        ];
    }

    /** @dataProvider notReadyProvider */
    public function testCapabilityAbsentWhenAnyConditionFails(string $broken): void
    {
        switch ($broken) {
            case 'class':
                $this->classExists = false;
                break;
            case 'module':
                $this->moduleEnabled = false;
                break;
            case 'api_version':
                $this->api->apiVersion = 2;
                break;
            default:
                $this->api->schemaReady = false;
        }

        $this->assertArrayNotHasKey('filter_seo', $this->describe($this->capability())['capabilities']);
        $this->assertFalse($this->capability()->declared());
    }

    public function testCapabilityAbsentWhenProbeThrowsOrServiceMissing(): void
    {
        $throwing = new FilterSeoCapability(
            static function (): bool { throw new \RuntimeException('no db'); },
            null,
            static function (): bool { return true; }
        );
        $this->assertFalse($throwing->declared());
        $this->assertArrayNotHasKey('filter_seo', $this->describe(null)['capabilities']);
        $missingService = new FilterSeoCapability(
            static function (): bool { return true; },
            static function () { throw new \Exception('Service not found'); },
            static function (): bool { return true; }
        );
        $this->assertFalse($missingService->declared());
    }

    // ---------------------------------------------------------------- манифест

    public function testGoldenManifestsValidateWithDeclaredCapability(): void
    {
        foreach (['full', 'empty'] as $variant) {
            $manifest = $this->goldenManifest($variant);
            $this->assertSame($manifest, $this->validator($this->capability())->validate($manifest));
        }
    }

    public function testKeyWithoutCapabilityIsRejected(): void
    {
        $this->moduleEnabled = false;
        $this->assertManifestRejected($this->goldenManifest('full'), $this->capability(), 'способность не заявлена');
        $this->assertManifestRejected($this->goldenManifest('full'), null, 'способность не заявлена');
    }

    public function testManifestWithoutKeyAndFilesValidatesAsBefore(): void
    {
        $manifest = $this->goldenManifest('full');
        unset($manifest['filter_seo']);
        $manifest['files'] = array_slice($manifest['files'], 0, 5);

        $this->assertSame($manifest, $this->validator(null)->validate($manifest));
        $this->assertSame($manifest, $this->validator($this->capability())->validate($manifest));
    }

    public function testKeyOnlyInV5Full(): void
    {
        $priceStock = $this->goldenManifest('full');
        $priceStock['sync_mode'] = Contract::SYNC_MODE_PRICE_STOCK;
        $this->assertManifestRejected($priceStock, $this->capability(), 'V5 full');

        $v4 = $this->goldenManifest('full');
        $v4['schema_version'] = '4.0.0';
        $this->assertManifestRejected($v4, $this->capability(), 'filter_seo');
    }

    public function testKeyValueIsExactlyVersionOneZeroZero(): void
    {
        foreach ([['version' => '1.0.1'], ['version' => '1.0.0', 'extra' => true], []] as $value) {
            $manifest = $this->goldenManifest('full');
            $manifest['filter_seo'] = $value;
            $this->assertManifestRejected($manifest, $this->capability(), 'filter_seo');
        }
        $this->expectException(ManifestException::class);
        $this->validator($this->capability())->parse('{"filter_seo": "1.0.0"}');
    }

    public function testFilesRequireKeyAndKeyRequiresBothFiles(): void
    {
        $withoutKey = $this->goldenManifest('full');
        unset($withoutKey['filter_seo']);
        $this->assertManifestRejected($withoutKey, $this->capability(), 'без ключа');

        $oneFile = $this->goldenManifest('full');
        array_pop($oneFile['files']);
        $this->assertManifestRejected($oneFile, $this->capability(), Contract::FILTER_SEO_META_FILE);

        $withRole = $this->goldenManifest('full');
        $withRole['files'][5]['role'] = 'filter_seo';
        $this->assertManifestRejected($withRole, $this->capability(), 'files[5]');
    }

    // ---------------------------------------------------------------- строки

    public function testGoldenRowsPassValidator(): void
    {
        $validator = new FilterSeoRowValidator();
        foreach ($this->goldenRows(Contract::FILTER_SEO_LANDINGS_FILE) as [$line, $native]) {
            $this->assertNull($validator->landingError($line, $native, ['ru', 'uk']), $line['external_id']);
        }
        foreach ($this->goldenRows(Contract::FILTER_SEO_META_FILE) as [$line, $native]) {
            $this->assertNull($validator->metaError($line, $native, ['ru', 'uk']), $line['external_id']);
        }
    }

    /** @return array<string, array{0: callable, 1: string}> */
    public function landingViolationProvider(): array
    {
        return [
            'слишком длинный адрес' => [static function (array &$d): void { $d['slug'] = str_repeat('a', 121); }, 'invalid_row'],
            'адрес с точкой' => [static function (array &$d): void { $d['slug'] = 'a.b'; }, 'invalid_row'],
            'номер не строкой' => [static function (array &$d): void { $d['category_external_id'] = 6464; }, 'invalid_row'],
            'номер с нулём' => [static function (array &$d): void { $d['brand_external_id'] = '06'; }, 'invalid_row'],
            'без бренда и условий' => [static function (array &$d): void { $d['brand_external_id'] = null; $d['conditions'] = []; }, 'invalid_row'],
            'четыре свойства' => [static function (array &$d): void {
                $d['conditions'] = [['feature_external_id' => '1', 'value_external_ids' => ['1']], ['feature_external_id' => '2', 'value_external_ids' => ['1']],
                    ['feature_external_id' => '3', 'value_external_ids' => ['1']], ['feature_external_id' => '4', 'value_external_ids' => ['1']]];
            }, 'invalid_row'],
            'свойства не по возрастанию' => [static function (array &$d): void {
                $d['conditions'] = [['feature_external_id' => '102', 'value_external_ids' => ['1']], ['feature_external_id' => '101', 'value_external_ids' => ['1']]];
            }, 'invalid_row'],
            'значения не по возрастанию' => [static function (array &$d): void {
                $d['conditions'][0]['value_external_ids'] = ['9012', '9011'];
            }, 'invalid_row'],
            'лишнее поле' => [static function (array &$d): void { $d['priority'] = 1; }, 'invalid_row'],
            'включена с причиной' => [static function (array &$d): void { $d['disabled_reason'] = 'manual'; }, 'invalid_row'],
            'выключена без причины' => [static function (array &$d): void { $d['enabled'] = false; }, 'invalid_row'],
            'robots вне списка' => [static function (array &$d): void { $d['robots'] = 'index,nofollow'; }, 'invalid_row'],
            'история не по алфавиту' => [static function (array &$d): void { $d['redirect_from'] = ['b-old', 'a-old']; }, 'invalid_row'],
            'пустое имя' => [static function (array &$d): void { $d['translations'][0]['name'] = ''; }, 'invalid_row'],
            'два перевода одного языка' => [static function (array &$d): void { $d['translations'][1]['language'] = 'ru'; }, 'invalid_row'],
            'HTML больше 61440 байт, но меньше 61440 символов' => [static function (array &$d): void {
                $d['translations'][0]['description_html'] = str_repeat('ж', 31000);
            }, 'text_too_long'],
            'HTML больше 61440 символов' => [static function (array &$d): void {
                $d['translations'][1]['annotation_html'] = str_repeat('a', 70000);
                $d['slug'] = 'A'; // и схема нарушена: длина проверяется раньше
            }, 'text_too_long'],
        ];
    }

    /** @dataProvider landingViolationProvider */
    public function testLandingViolationsAreRowErrors(callable $mutate, string $code): void
    {
        [$line, ] = $this->goldenRows(Contract::FILTER_SEO_LANDINGS_FILE)[0];
        $mutate($line['data']);
        $line['hash'] = FilterSeoRowValidator::canonicalHash($line['data']);

        $error = (new FilterSeoRowValidator())->landingError($line, $this->native($line), ['ru', 'uk']);

        $this->assertNotNull($error);
        $this->assertSame($code, $error['code']);
        if ($code === 'text_too_long') {
            $this->assertContains($error['ref'], ['annotation_html', 'description_html']);
        }
    }

    public function testHashLanguagesAndContainerShape(): void
    {
        $validator = new FilterSeoRowValidator();
        [$line, $native] = $this->goldenRows(Contract::FILTER_SEO_LANDINGS_FILE)[0];

        $tampered = $line;
        $tampered['data']['position'] = 11;
        $this->assertSame('invalid_row', $validator->landingError($tampered, $this->native($tampered), ['ru'])['code'], 'hash');
        $this->assertSame('invalid_row', $validator->landingError($line, $native, ['ru', 'uk', 'en'])['code'], 'язык сайта без перевода');
        $this->assertNull($validator->landingError($line, $native, ['ru']), 'язык строки без сайта пропускается');

        $objectConditions = str_replace('"conditions":[{', '"conditions":{"0":{', (string) json_encode($line, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $objectConditions = str_replace('"value_external_ids":["9011"]}]', '"value_external_ids":["9011"]}}', $objectConditions);
        $this->assertSame('invalid_row', $validator->landingError(json_decode($objectConditions, true), json_decode($objectConditions), ['ru'])['code'],
            'JSON-объект вместо списка условий');
    }

    /** @return array<string, array{0: callable}> */
    public function metaViolationProvider(): array
    {
        return [
            'алиас t-ind' => [static function (array &$d): void { $d['translations'][0]['h1'] = '{$f_alias_101}'; }],
            'незакрытая переменная' => [static function (array &$d): void { $d['translations'][0]['meta_title'] = '{$category'; }],
            'brand со свойством' => [static function (array &$d): void { $d['type'] = 'brand'; }],
            'второе свойство без первого' => [static function (array &$d): void {
                $d['type'] = 'feature_feature'; $d['feature_external_id'] = null; $d['second_feature_external_id'] = '102';
            }],
            'пара из одного свойства' => [static function (array &$d): void {
                $d['type'] = 'feature_feature'; $d['second_feature_external_id'] = '101';
            }],
            'второе у feature' => [static function (array &$d): void { $d['second_feature_external_id'] = '102'; }],
            'тип вне списка' => [static function (array &$d): void { $d['type'] = 'value'; }],
            'поле посадочной' => [static function (array &$d): void { $d['slug'] = 'x'; }],
        ];
    }

    /** @dataProvider metaViolationProvider */
    public function testMetaViolationsAreRowErrors(callable $mutate): void
    {
        [$line, ] = $this->goldenRows(Contract::FILTER_SEO_META_FILE)[0];
        $mutate($line['data']);
        $line['hash'] = FilterSeoRowValidator::canonicalHash($line['data']);

        $this->assertSame('invalid_row', (new FilterSeoRowValidator())->metaError($line, $this->native($line), ['ru', 'uk'])['code']);
    }

    public function testAllowedMetaVariablesPass(): void
    {
        [$line, ] = $this->goldenRows(Contract::FILTER_SEO_META_FILE)[0];
        $line['data']['translations'][0]['description_html'] = '{$category}{$category_h1}{$sitename}{$brand}'
            . '{$feature_name}{$feature_val}{$feature_name_2}{$feature_val_2} {не переменная} {';
        $line['hash'] = FilterSeoRowValidator::canonicalHash($line['data']);

        $this->assertNull((new FilterSeoRowValidator())->metaError($line, $this->native($line), ['ru', 'uk']));
    }

    // ---------------------------------------------------------------- скачивание и сервисы

    /** Файл SEO фильтра не сошёлся по sha256: скачивание не падает, блок ответит сам; прочие файлы падают как раньше. */
    public function testDownloaderToleratesOnlyFilterSeoMismatch(): void
    {
        $this->staging = sys_get_temp_dir() . '/coresync_fseo_' . uniqid('', true);
        $specs = [
            ['name' => 'products-0001.ndjson.gz', 'sha256' => hash('sha256', 'P'), 'bytes' => 1, 'rows' => 1],
            ['name' => Contract::FILTER_SEO_LANDINGS_FILE, 'sha256' => hash('sha256', 'GOOD'), 'bytes' => 4, 'rows' => 0],
        ];
        $http = new FakeHttpClient(['products-0001.ndjson.gz' => 'P', Contract::FILTER_SEO_LANDINGS_FILE => 'EVIL']);
        $checkpoints = new InMemoryCheckpointStore();

        $status = (new SnapshotDownloader($http, null))->download('https://core.example', 'c', 't', $specs,
            $this->staging, $checkpoints, static function (): bool { return false; });

        $this->assertSame(Contract::STATUS_DOWNLOADED, $status);
        $this->assertSame(Contract::FILE_VERIFIED, $checkpoints->getStatus('products-0001.ndjson.gz'));
        $this->assertSame(Contract::FILE_FAILED, $checkpoints->getStatus(Contract::FILTER_SEO_LANDINGS_FILE));
    }

    /** Контейнер CoreSync не ссылается ни на один класс SeoFilter: модуль собирается без него. */
    public function testServicesDoNotReferenceSeoFilterClasses(): void
    {
        $module = require dirname(__DIR__, 4) . '/Okay/Modules/Format/CoreSync/Init/services.php';
        $this->assertArrayHasKey(FilterSeoCapability::class, $module);
        foreach ($module as $id => $entry) {
            $this->assertStringNotContainsString('Format\\SeoFilter', (string) $id);
            foreach ((array) ($entry['arguments'] ?? []) as $argument) {
                if ($argument instanceof ServiceReference) {
                    $this->assertStringNotContainsString('Format\\SeoFilter', (string) $argument->getName(), (string) $id);
                }
            }
        }
        $describer = new \ReflectionMethod(\Okay\Modules\Format\CoreSync\Core\Describer::class, '__construct');
        $this->assertSame(FilterSeoCapability::class, (string) $describer->getParameters()[4]->getType()->getName());
    }

    // ---------------------------------------------------------------- помощники

    private function capability(): FilterSeoCapability
    {
        return new FilterSeoCapability(
            function (): bool { return $this->moduleEnabled; },
            function () { return $this->api; },
            function (string $class): bool { return $this->classExists && $class === FilterSeoCapability::API_CLASS; }
        );
    }

    /** @return array<string, mixed> */
    private function describe(?FilterSeoCapability $capability): array
    {
        $settings = $this->createMock(Settings::class);
        $settings->method('get')->willReturnCallback(static function (string $key) {
            return $key === Contract::SETTINGS_KEY ? ['storefront_base_url' => 'https://shop.example'] : null;
        });
        $languages = $this->createMock(Languages::class);
        $languages->method('getAllLanguages')->willReturn([(object) ['href_lang' => 'ru', 'id' => 1]]);
        $describer = new class($settings, new ManifestValidator(), new ProductContentLanguageCatalog($languages), $capability) extends \Okay\Modules\Format\CoreSync\Core\Describer {
            public function __construct($settings, $validator, $catalog, $capability)
            {
                parent::__construct($settings, $validator, $catalog, null, $capability);
            }

            protected function routePath(string $routeName, string $slugToken): string
            {
                return '/' . $routeName . '/' . $slugToken;
            }
        };

        return $describer->describe();
    }

    private function validator(?FilterSeoCapability $capability): ManifestValidator
    {
        return new ManifestValidator(null, $capability);
    }

    /** @param array<string, mixed> $manifest */
    private function assertManifestRejected(array $manifest, ?FilterSeoCapability $capability, string $needle): void
    {
        try {
            $this->validator($capability)->validate($manifest);
            $this->fail('манифест должен быть отвергнут: ' . $needle);
        } catch (ManifestException $e) {
            $this->assertStringContainsString($needle, $e->getMessage());
        }
    }

    /** @return array<string, mixed> */
    private function goldenManifest(string $variant): array
    {
        return json_decode((string) file_get_contents(__DIR__ . '/fixtures/golden-filter-seo/' . $variant . '/manifest.json'), true);
    }

    /** @return array<int, array{0: array<string, mixed>, 1: mixed}> */
    private function goldenRows(string $name): array
    {
        $raw = (string) gzdecode((string) file_get_contents(__DIR__ . '/fixtures/golden-filter-seo/full/' . $name));
        $rows = [];
        foreach (array_filter(explode("\n", $raw), 'strlen') as $json) {
            $rows[] = [json_decode($json, true), json_decode($json)];
        }

        return $rows;
    }

    /** @param array<string, mixed> $line @return mixed */
    private function native(array $line)
    {
        return json_decode((string) json_encode($line, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
}
