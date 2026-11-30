<?php

namespace Tests\Modules\Format\CoreSync;

use Okay\Core\Languages;
use Okay\Modules\Format\CoreSync\Core\Apply\ApplyStats;
use Okay\Modules\Format\CoreSync\Core\Apply\FilterSeoApplier;
use Okay\Modules\Format\CoreSync\Core\Apply\FilterSeoRowValidator;
use Okay\Modules\Format\CoreSync\Core\Contract;
use Okay\Modules\Format\CoreSync\Core\FilterSeoCapability;
use PHPUnit\Framework\TestCase;
use Tests\Modules\Format\CoreSync\Support\BuildsApplierEnv;
use Tests\Modules\Format\CoreSync\Support\FakeFilterSeoSiteReader;
use Tests\Modules\Format\CoreSync\Support\FakeSeoFilterExchangeApi;
use Tests\Modules\Format\CoreSync\Support\FakeSeoFilterExchangeException;

require_once __DIR__ . '/Support/BuildsApplierEnv.php';
require_once __DIR__ . '/Support/FakeSeoFilterExchangeApi.php';
require_once __DIR__ . '/Support/FakeFilterSeoSiteReader.php';

/**
 * filter_seo 1.0.0 через настоящий Applier на golden контракта (b2bCRM 5814a34a,
 * fixtures/golden-filter-seo): товары и словари пакета применяются как обычно, затем SEO фильтра
 * переводит номера по карте этого же снимка и пишет в SeoFilter через ExchangeApi (двойник в памяти).
 */
class FilterSeoApplyTest extends TestCase
{
    use BuildsApplierEnv;

    private const MANUAL_SLUG = 'grundfos-poverhnostnye';

    /** @var FakeSeoFilterExchangeApi */
    private $api;
    /** @var FakeFilterSeoSiteReader */
    private $site;
    /** @var array<int, string> */
    private $logged = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->initStaging();
        $this->api = new FakeSeoFilterExchangeApi();
        $this->site = new FakeFilterSeoSiteReader();
    }

    protected function tearDown(): void
    {
        $this->cleanupStaging();
        parent::tearDown();
    }

    // ---------------------------------------------------------------- golden

    public function testGoldenFullFirstApplyMatchesContractReport(): void
    {
        $manual = $this->api->seedManualLanding(self::MANUAL_SLUG);
        $env = $this->env();
        $this->stage('full');

        [$status, $stats] = $this->runApply($env, $this->manifest('full'));

        $this->assertSame(Contract::STATUS_APPLIED, $status);
        $this->assertSame($this->goldenReport('full'), $stats->toArray()['filter_seo']);

        // 41: бренд + свойство, история адреса, включена.
        $l41 = $this->api->landingByExternal('41');
        $this->assertSame('pedrollo-nerzhaveyushchie', $l41['url']);
        $this->assertSame(['nerzhaveyushchie-pedrollo'], $l41['redirect_from']);
        $this->assertTrue($l41['visible']);
        $this->assertSame($env->map->findOne(['entity_type' => 'category', 'external_id' => '6464'])->local_id, $l41['category_id']);
        $this->assertSame([['feature_id' => $this->localId($env, 'feature', '101'),
            'value_ids' => [$this->localId($env, 'feature_value', '101:9011')]]], $l41['conditions']);
        $this->assertSame([1, 2], array_keys($l41['translations']));
        $this->assertSame('Свердловинні насоси Pedrollo з нержавіючої сталі', $l41['translations'][2]['name_h1']);
        // 43: выключена ядром (few_products) — записана выключенной.
        $l43 = $this->api->landingByExternal('43');
        $this->assertFalse($l43['visible']);
        $this->assertSame('few_products', $l43['disabled_reason']);
        // 44: перенята ручная страница — тот же id, метка ядра, признак в карте.
        $this->assertSame('44', $this->api->landings[$manual]['external_id']);
        $this->assertSame(self::MANUAL_SLUG, $this->api->landings[$manual]['url']);
        $this->assertSame(FilterSeoApplier::MAP_ADOPTED,
            $env->map->findOne(['entity_type' => 'filter_landing', 'external_id' => '44'])->image_state);
        // 45: свойство 103 не в пакете и не в карте — не создана.
        $this->assertNull($this->api->landingByExternal('45'));
        $this->assertNull($env->map->findOne(['entity_type' => 'filter_landing', 'external_id' => '45']) ?: null);
        // мета 7-11 созданы.
        foreach (['7', '8', '9', '10', '11'] as $id) {
            $this->assertNotNull($this->api->metaByExternal($id), 'мета ' . $id);
        }
        $this->assertFalse($this->api->metaByExternal('11')['enabled']);
    }

    /**
     * Общая мета (category_external_id null): category_id 0, scope listed, охват ровно категории сайта
     * из карты CoreSync. Kill-проба: scope=all у общей меты -> красный.
     */
    public function testChannelWideMetaCoversOnlyMappedCategories(): void
    {
        $env = $this->env();
        $this->stage('full');
        $this->runApply($env, $this->manifest('full'));

        $meta = $this->api->metaByExternal('8');
        $expected = [];
        foreach (['6460', '6464', '6469'] as $category) {
            $expected[] = $this->localId($env, 'category', $category);
        }
        sort($expected);
        $this->assertSame(0, $meta['category_id']);
        $this->assertSame('listed', $meta['scope']);
        $this->assertSame($expected, $meta['scope_category_ids']);
        $this->assertNotContains(999, $meta['scope_category_ids']);
        $node = $this->api->metaByExternal('7');
        $this->assertSame('all', $node['scope']);
        $this->assertSame($this->localId($env, 'category', '6464'), $node['category_id']);
        $pair = $this->api->metaByExternal('10');
        $this->assertSame([$this->localId($env, 'feature', '101'), $this->localId($env, 'feature', '102')],
            [$pair['feature_id'], $pair['second_feature_id']]);
    }

    /** SEO фильтра идёт после словарей: узел, созданный этим же снимком, уже в карте. */
    public function testLandingUsesCategoryMappedBySameSnapshot(): void
    {
        $env = $this->env();
        $this->removeMap($env, 'category', '6464');
        $this->stage('full');
        $category = ['external_id' => '6464', 'hash' => str_repeat('b', 64), 'data' => [
            'parent_external_id' => null, 'position' => 0, 'is_active' => true,
            'source_identity' => ['namespace' => 'okaysat', 'instance' => 'i18n-fixture', 'entity' => 'category', 'id' => '6464'],
            'translations' => [
                ['language' => 'ru', 'name' => 'Скважинные насосы', 'slug' => 'skvazhinnye-nasosy'],
                ['language' => 'uk', 'name' => 'Свердловинні насоси', 'slug' => 'skvazhinnye-nasosy'],
            ],
            'image' => null,
        ]];
        $this->gz('categories.ndjson.gz', [json_encode($category, JSON_UNESCAPED_UNICODE)]);
        $manifest = $this->manifest('full');
        array_unshift($manifest['files'], ['name' => 'categories.ndjson.gz', 'sha256' => str_repeat('0', 64), 'bytes' => 1, 'rows' => 1]);

        [$status, $stats] = $this->runApply($env, $manifest);

        $this->assertSame(Contract::STATUS_APPLIED, $status);
        $created = $this->localId($env, 'category', '6464');
        $this->assertSame($created, $this->api->landingByExternal('41')['category_id']);
        $this->assertSame(4, $stats->toArray()['filter_seo']['landings']['created']);
    }

    /** Категория, появившаяся в карте позже, меняет охват общей меты при том же хэше строки. */
    public function testChannelWideMetaScopeFollowsMapOnNextApply(): void
    {
        $env = $this->env();
        $this->stage('full');
        $this->runApply($env, $this->manifest('full'));
        $env->map->add(['entity_type' => 'category', 'external_id' => '7777', 'local_id' => 999, 'applied_hash' => 'x', 'image_state' => null]);

        [, $stats] = $this->runApply($env, $this->manifest('full'));

        $this->assertContains(999, $this->api->metaByExternal('8')['scope_category_ids']);
        $this->assertSame(1, $stats->toArray()['filter_seo']['meta']['updated']);
        $this->assertSame(4, $stats->toArray()['filter_seo']['meta']['unchanged']);
    }

    public function testRepeatedSnapshotChangesNothing(): void
    {
        $this->api->seedManualLanding(self::MANUAL_SLUG);
        $env = $this->env();
        $this->stage('full');
        $this->runApply($env, $this->manifest('full'));
        $writes = $this->api->writes;
        $landings = $this->api->landings;

        [, $stats] = $this->runApply($env, $this->manifest('full'));

        $block = $stats->toArray()['filter_seo'];
        $this->assertSame($writes, $this->api->writes, 'повтор ничего не пишет');
        $this->assertSame($landings, $this->api->landings);
        $this->assertSame(4, $block['landings']['unchanged'], '41-44');
        $this->assertSame(1, $block['landings']['skipped'], '45 повторяет попытку');
        $this->assertSame(5, $block['meta']['unchanged']);
    }

    /**
     * Пустые файлы: свои удалены, перенятая освобождена и осталась ручной с адресом и содержимым.
     * Kill-проба: удалять перенятую вместо освобождения -> красный.
     */
    public function testGoldenEmptyDeletesOwnAndReleasesAdopted(): void
    {
        $manual = $this->api->seedManualLanding(self::MANUAL_SLUG);
        $env = $this->env();
        $this->stage('full');
        $this->runApply($env, $this->manifest('full'));
        $adoptedContent = $this->api->landings[$manual];
        $this->stage('empty');

        [$status, $stats] = $this->runApply($env, $this->manifest('empty'));

        $this->assertSame(Contract::STATUS_APPLIED, $status);
        $this->assertSame($this->goldenReport('empty'), $stats->toArray()['filter_seo']);
        $this->assertSame([$manual], array_keys($this->api->landings), 'остались только ручные');
        $this->assertNull($this->api->landings[$manual]['external_id']);
        $this->assertSame(array_merge($adoptedContent, ['external_id' => null]), $this->api->landings[$manual]);
        $this->assertSame([], $this->api->metas);
        $this->assertSame([], $env->map->find(['entity_type' => 'filter_landing']));
        $this->assertSame([], $env->map->find(['entity_type' => 'filter_meta']));
    }

    public function testFirstSnapshotTransfersAnOrdinaryPredecessorAddressToItsSuccessor(): void
    {
        $manual = $this->api->seedManualLanding(self::MANUAL_SLUG);
        $env = $this->env();
        $this->stage('full');
        $this->runApply($env, $this->manifest('full'));
        $predecessor = $this->api->landingByExternal('41');
        $lines = $this->lines('full', Contract::FILTER_SEO_LANDINGS_FILE);
        $successor = json_decode($lines[1], true);
        $successor['data']['redirect_from'] = array_merge(
            $predecessor['redirect_from'],
            [$predecessor['url'], self::MANUAL_SLUG]
        );
        sort($successor['data']['redirect_from'], SORT_STRING);
        $successor['hash'] = FilterSeoRowValidator::canonicalHash($successor['data']);
        $manifest = $this->replaceFile('full', Contract::FILTER_SEO_LANDINGS_FILE, [
            json_encode($successor, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            $lines[2],
            $lines[4],
        ]);

        [, $stats] = $this->runApply($env, $manifest);

        $block = $stats->toArray()['filter_seo'];
        $this->assertSame(1, $block['landings']['deleted']);
        $this->assertSame(1, $block['landings']['released']);
        $this->assertNull($this->api->landingByExternal('41'));
        $this->assertNull($this->api->landings[$manual]['external_id']);
        $this->assertSame(array_merge($predecessor['redirect_from'], [$predecessor['url']]),
            $this->api->landingByExternal('42')['redirect_from']);
        $this->assertContains([
            'file' => 'landings', 'external_id' => '42', 'code' => 'redirect_slug_taken', 'ref' => self::MANUAL_SLUG,
        ], $block['issues']);

        $writes = $this->api->writes;
        $this->runApply($env, $manifest);
        $this->assertSame($writes, $this->api->writes);
    }

    /** @dataProvider malformedEmptyGzipFiles */
    public function testMalformedEmptyFileCannotDeleteLandings(string $bytes): void
    {
        $env = $this->env();
        $this->stage('full');
        $this->runApply($env, $this->manifest('full'));
        $landings = $this->api->landings;
        $this->stage('empty');
        $manifest = $this->replaceFileBytes('empty', Contract::FILTER_SEO_LANDINGS_FILE, $bytes, 0);

        [, $stats] = $this->runApply($env, $manifest);

        $block = $stats->toArray()['filter_seo'];
        $this->assertSame($landings, $this->api->landings);
        $this->assertSame(0, $block['landings']['deleted']);
        $this->assertContains([
            'file' => 'landings', 'external_id' => null, 'code' => 'invalid_row', 'ref' => null,
        ], $block['issues']);
        $this->assertSame(5, $block['meta']['deleted']);
    }

    public function malformedEmptyGzipFiles(): array
    {
        $empty = gzencode('');
        return [
            'plain text' => ["\n"],
            'missing trailer' => [substr($empty, 0, -8)],
            'invalid crc' => [substr_replace($empty, "\x01", -8, 1)],
            'garbage after a member' => [$empty . 'garbage'],
        ];
    }

    public function testValidConcatenatedEmptyGzipMembersCanDeleteLandings(): void
    {
        $env = $this->env();
        $this->stage('full');
        $this->runApply($env, $this->manifest('full'));
        $this->stage('empty');
        $manifest = $this->replaceFileBytes(
            'empty', Contract::FILTER_SEO_LANDINGS_FILE, gzencode('') . gzencode("\n"), 0
        );

        [, $stats] = $this->runApply($env, $manifest);

        $this->assertSame([], $this->api->landings);
        $this->assertSame(4, $stats->toArray()['filter_seo']['landings']['deleted']);
    }

    public function testManualLandingIsUntouchedWhenAdoptionReservationCannotBeWritten(): void
    {
        $manual = $this->api->seedManualLanding(self::MANUAL_SLUG);
        $original = $this->api->getLanding($manual);
        $env = $this->env();
        $manifest = $this->stageOnlyAdoption();
        $env->map->throwOnPhase = 'add';

        [, $stats] = $this->runApply($env, $manifest);

        $this->assertSame(1, $stats->toArray()['filter_seo']['landings']['failed']);
        $this->assertSame($original, $this->api->getLanding($manual));
        $this->assertNull($env->map->findOne(['entity_type' => 'filter_landing', 'external_id' => '44']) ?: null);
    }

    public function testAdoptionFinalizationFailureIsRetriedAndRemovalReleasesTheManualLanding(): void
    {
        $manual = $this->api->seedManualLanding(self::MANUAL_SLUG);
        $env = $this->env();
        $manifest = $this->stageOnlyAdoption();
        $env->map->throwOnPhase = 'update';

        [, $failed] = $this->runApply($env, $manifest);

        $this->assertSame(1, $failed->toArray()['filter_seo']['landings']['failed']);
        $this->assertSame('44', $this->api->getLanding($manual)['external_id']);
        $this->assertNotEmpty($env->map->findOne(['entity_type' => 'filter_landing', 'external_id' => '44'])->image_state);
        [, $retried] = $this->runApply($env, $manifest);
        $this->assertSame(1, $retried->toArray()['filter_seo']['landings']['adopted']);
        $this->assertSame('adopted', $retried->toArray()['filter_seo']['issues'][0]['code']);

        $this->stage('empty');
        [, $removed] = $this->runApply($env, $this->manifest('empty'));
        $this->assertSame(1, $removed->toArray()['filter_seo']['landings']['released']);
        $this->assertSame(0, $removed->toArray()['filter_seo']['landings']['deleted']);
        $this->assertSame(self::MANUAL_SLUG, $this->api->getLanding($manual)['url']);
        $this->assertNull($this->api->getLanding($manual)['external_id']);
    }

    public function testRemovalBeforeFinalizationRetryStillReleasesTheManualLanding(): void
    {
        $manual = $this->api->seedManualLanding(self::MANUAL_SLUG);
        $env = $this->env();
        $manifest = $this->stageOnlyAdoption();
        $env->map->throwOnPhase = 'update';

        [, $failed] = $this->runApply($env, $manifest);
        $this->assertSame(1, $failed->toArray()['filter_seo']['landings']['failed']);
        $adoptedContent = $this->api->getLanding($manual);
        $this->assertSame('44', $adoptedContent['external_id']);

        $this->stage('empty');
        [, $removed] = $this->runApply($env, $this->manifest('empty'));

        $this->assertSame(1, $removed->toArray()['filter_seo']['landings']['released']);
        $this->assertSame(0, $removed->toArray()['filter_seo']['landings']['deleted']);
        $this->assertSame(array_merge($adoptedContent, ['external_id' => null]), $this->api->getLanding($manual));
    }

    public function testAbandonedAdoptionReservationDoesNotModifyTheStillManualLanding(): void
    {
        $manual = $this->api->seedManualLanding(self::MANUAL_SLUG);
        $original = $this->api->getLanding($manual);
        $env = $this->env();
        $manifest = $this->stageOnlyAdoption();
        $this->api->failOn['saveLanding'] = new FakeSeoFilterExchangeException('injected');

        [, $failed] = $this->runApply($env, $manifest);
        $this->assertSame(1, $failed->toArray()['filter_seo']['landings']['failed']);
        $this->assertNotEmpty($env->map->findOne(['entity_type' => 'filter_landing', 'external_id' => '44']));
        $this->stage('empty');
        [, $removed] = $this->runApply($env, $this->manifest('empty'));

        $this->assertSame($original, $this->api->getLanding($manual));
        $this->assertNotContains('releaseLanding:' . $manual, $this->api->writes);
        $this->assertSame(0, $removed->toArray()['filter_seo']['landings']['released']);
        $this->assertNull($env->map->findOne(['entity_type' => 'filter_landing', 'external_id' => '44']) ?: null);
    }

    private function stageOnlyAdoption(): array
    {
        $this->stage('full');
        $lines = $this->lines('full', Contract::FILTER_SEO_LANDINGS_FILE);

        return $this->replaceFile('full', Contract::FILTER_SEO_LANDINGS_FILE, [$lines[3]]);
    }

    /** Флаг adopt_existing без факта перенятия (ручной страницы не было): удаление обычное. */
    public function testAdoptFlagWithoutAdoptionDeletesNormally(): void
    {
        $env = $this->env();
        $this->stage('full');
        [, $stats] = $this->runApply($env, $this->manifest('full'));
        $this->assertSame(4, $stats->toArray()['filter_seo']['landings']['created'], '44 создана обменом');
        $this->stage('empty');

        [, $stats] = $this->runApply($env, $this->manifest('empty'));

        $block = $stats->toArray()['filter_seo'];
        $this->assertSame(4, $block['landings']['deleted']);
        $this->assertSame(0, $block['landings']['released']);
        $this->assertSame([], $this->api->landings);
    }

    /** Ключа filter_seo нет: свои записи не трогаются, блока в отчёте нет. */
    public function testManifestWithoutKeyLeavesOwnRecordsAlone(): void
    {
        $env = $this->env();
        $this->stage('full');
        $this->runApply($env, $this->manifest('full'));
        $landings = $this->api->landings;
        $metas = $this->api->metas;
        $writes = $this->api->writes;

        [$status, $stats] = $this->runApply($env, $this->manifestWithoutKey());

        $this->assertSame(Contract::STATUS_APPLIED, $status);
        $this->assertArrayNotHasKey('filter_seo', $stats->toArray());
        $this->assertSame($landings, $this->api->landings);
        $this->assertSame($metas, $this->api->metas);
        $this->assertSame($writes, $this->api->writes);
    }

    /** Без способности (нет FilterSeoApplier) V5 без ключа применяется как раньше. */
    public function testWithoutCapabilitySnapshotAppliesAsBefore(): void
    {
        $env = $this->env(false);
        $this->stage('full');

        [$status, $stats] = $this->runApply($env, $this->manifestWithoutKey());

        $this->assertSame(Contract::STATUS_APPLIED, $status);
        $this->assertArrayNotHasKey('filter_seo', $stats->toArray());
        $this->assertSame([], $this->api->writes);
    }

    // ---------------------------------------------------------------- ошибки файла и строки

    /** Дубль external_id: файл целиком failed, остальной снимок и второй файл применены. */
    public function testDuplicateExternalIdFailsFileNotSnapshot(): void
    {
        $env = $this->env();
        $this->stage('full');
        $lines = $this->lines('full', Contract::FILTER_SEO_LANDINGS_FILE);
        $manifest = $this->replaceFile('full', Contract::FILTER_SEO_LANDINGS_FILE, [$lines[0], $lines[1], $lines[1], $lines[2]]);

        [$status, $stats] = $this->runApply($env, $manifest);

        $block = $stats->toArray()['filter_seo'];
        $this->assertSame(Contract::STATUS_APPLIED, $status);
        $this->assertSame(4, $block['landings']['received']);
        $this->assertSame(4, $block['landings']['failed']);
        $this->assertSame(0, $block['landings']['created']);
        $this->assertSame([['file' => 'landings', 'external_id' => null, 'code' => 'invalid_row', 'ref' => '42']],
            array_values(array_filter($block['issues'], static function (array $i): bool { return $i['file'] === 'landings'; })));
        $this->assertSame([], $this->api->landings);
        $this->assertSame(5, $block['meta']['created']);
    }

    /** Нарушенный порядок external_id = ошибка файла; свои записи этого типа не удаляются. */
    public function testOrderViolationFailsFileAndKeepsOwnRecords(): void
    {
        $env = $this->env();
        $this->stage('full');
        $this->runApply($env, $this->manifest('full'));
        $before = $this->api->landings;
        $lines = $this->lines('full', Contract::FILTER_SEO_LANDINGS_FILE);
        $manifest = $this->replaceFile('full', Contract::FILTER_SEO_LANDINGS_FILE, [$lines[1], $lines[0]]);

        [, $stats] = $this->runApply($env, $manifest);

        $block = $stats->toArray()['filter_seo'];
        $this->assertSame(2, $block['landings']['failed']);
        $this->assertSame(0, $block['landings']['deleted']);
        $this->assertSame('41', $block['issues'][0]['ref']);
        $this->assertSame($before, $this->api->landings);
    }

    /** sha256 файла не совпал: только этот файл failed = rows, снимок применён. */
    public function testShaMismatchFailsOnlyThatFile(): void
    {
        $env = $this->env();
        $this->stage('full');
        $manifest = $this->manifest('full');
        foreach ($manifest['files'] as &$file) {
            if ($file['name'] === Contract::FILTER_SEO_META_FILE) {
                $file['sha256'] = str_repeat('0', 64);
            }
        }
        unset($file);

        [$status, $stats] = $this->runApply($env, $manifest);

        $block = $stats->toArray()['filter_seo'];
        $this->assertSame(Contract::STATUS_APPLIED, $status);
        $this->assertSame(['received' => 5, 'created' => 0, 'updated' => 0, 'unchanged' => 0, 'disabled' => 0,
            'skipped' => 0, 'failed' => 5, 'deleted' => 0], $block['meta']);
        $this->assertSame(4, $block['landings']['created'], '41-44, ручной страницы нет');
    }

    /** Ошибка строки (неверный hash, нет языка сайта): skipped, своя запись остаётся как была. */
    public function testRowErrorsSkipRowAndKeepOwnRecord(): void
    {
        $env = $this->env();
        $this->stage('full');
        $this->runApply($env, $this->manifest('full'));
        $before = $this->api->landingByExternal('41');
        $lines = $this->lines('full', Contract::FILTER_SEO_LANDINGS_FILE);
        $broken = json_decode($lines[0], true);
        $broken['data']['position'] = 99; // hash больше не сходится
        $lines[0] = json_encode($broken, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $manifest = $this->replaceFile('full', Contract::FILTER_SEO_LANDINGS_FILE, $lines);
        $this->site->languages = ['ru' => 1, 'uk' => 2, 'en' => 3]; // язык сайта без перевода в строках

        [$status, $stats] = $this->runApply($env, $manifest);

        $block = $stats->toArray()['filter_seo'];
        $this->assertSame(Contract::STATUS_APPLIED, $status);
        $this->assertSame(5, $block['landings']['skipped']);
        $this->assertSame(0, $block['landings']['deleted'], 'строки в файле есть: не удаление');
        $this->assertSame($before, $this->api->landingByExternal('41'));
        $this->assertSame(['invalid_row'], array_values(array_unique(array_column($block['issues'], 'code'))));
    }

    /** Лишний язык строки, которого нет на сайте, пропускается молча. */
    public function testRowLanguageMissingOnSiteIsIgnored(): void
    {
        $this->site->languages = ['ru' => 1];
        $env = $this->env();
        $this->stage('full');

        [, $stats] = $this->runApply($env, $this->manifest('full'));

        $this->assertSame(4, $stats->toArray()['filter_seo']['landings']['created']);
        $this->assertSame([1], array_keys($this->api->landingByExternal('41')['translations']));
    }

    // ---------------------------------------------------------------- сопоставление и конфликты

    /** Своя запись с потерянной ссылкой сохраняется, хэш стирается для повтора. */
    public function testUnmappedReferenceKeepsOwnLandingAndRetries(): void
    {
        $env = $this->env();
        $this->stage('full');
        $this->runApply($env, $this->manifest('full'));
        $before = $this->api->landingByExternal('41');
        $this->removeMap($env, 'feature_value', '101:9011');

        [, $stats] = $this->runApply($env, $this->manifest('full'));

        $block = $stats->toArray()['filter_seo'];
        $after = $this->api->landingByExternal('41');
        $this->assertSame(0, $block['landings']['disabled']);
        $this->assertSame(2, $block['landings']['skipped'], '41 и 45');
        $this->assertSame($before, $after);
        $this->assertContains(['file' => 'landings', 'external_id' => '41', 'code' => 'unmapped_value', 'ref' => '101:9011'], $block['issues']);
        $this->assertSame('', (string) $env->map->findOne(['entity_type' => 'filter_landing', 'external_id' => '41'])->applied_hash);

        $env->map->add(['entity_type' => 'feature_value', 'external_id' => '101:9011',
            'local_id' => $before['conditions'][0]['value_ids'][0], 'applied_hash' => 'x', 'image_state' => null]);
        [, $stats] = $this->runApply($env, $this->manifest('full'));
        $this->assertSame(1, $stats->toArray()['filter_seo']['landings']['updated']);
        $this->assertTrue($this->api->landingByExternal('41')['visible']);
    }

    public function testOptionAliasesResolveToOneLocalValueInAnOrCondition(): void
    {
        $env = $this->env();
        $valueId = $this->localId($env, 'feature_value', '101:9011');
        $this->removeMap($env, 'feature_value', '101:9012');
        $env->map->add(['entity_type' => 'feature_value', 'external_id' => '101:9012',
            'local_id' => $valueId, 'applied_hash' => 'alias', 'image_state' => null]);
        $this->stage('full');
        $lines = $this->lines('full', Contract::FILTER_SEO_LANDINGS_FILE);
        $row = json_decode($lines[0], true);
        $row['data']['conditions'][0]['value_external_ids'] = ['9011', '9012'];
        $row['hash'] = FilterSeoRowValidator::canonicalHash($row['data']);
        $lines[0] = json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $manifest = $this->replaceFile('full', Contract::FILTER_SEO_LANDINGS_FILE, $lines);

        [, $first] = $this->runApply($env, $manifest);

        $this->assertSame(0, $first->toArray()['filter_seo']['landings']['failed']);
        $this->assertSame([$valueId], $this->api->landingByExternal('41')['conditions'][0]['value_ids']);
        $writes = $this->api->writes;
        $this->runApply($env, $manifest);
        $this->assertSame($writes, $this->api->writes);
    }

    /**
     * План сайта свёл свойства ядра 101 и 102 в одно местное: "101 И 102" невыразимо. Новые посадочная
     * 43 и мета feature_feature 10 не создаются, ref = номера ядра по возрастанию; посадочная и мета
     * одного свойства не задеты. Kill-проба: применять запись при сведении -> красный.
     */
    public function testMergedFeaturesSkipNewRecordsAndKeepSingleFeatureOnes(): void
    {
        $env = $this->env();
        $merged = $this->localId($env, 'feature', '101');
        $this->remap($env, 'feature', '102', $merged);
        $this->stage('full');

        [, $stats] = $this->runApply($env, $this->manifest('full'));

        $block = $stats->toArray()['filter_seo'];
        $this->assertNull($this->api->landingByExternal('43'));
        $this->assertNull($this->api->metaByExternal('10'));
        $this->assertContains(['file' => 'landings', 'external_id' => '43', 'code' => 'unmapped_feature', 'ref' => '101+102'], $block['issues']);
        $this->assertContains(['file' => 'meta', 'external_id' => '10', 'code' => 'unmapped_feature', 'ref' => '101+102'], $block['issues']);
        $this->assertEmpty($env->map->findOne(['entity_type' => 'filter_landing', 'external_id' => '43']), 'хэш не запомнен');
        $this->assertEmpty($env->map->findOne(['entity_type' => 'filter_meta', 'external_id' => '10']));
        $this->assertSame(2, $block['landings']['skipped'], '43 и 45');
        $this->assertSame(3, $block['landings']['created']);
        $this->assertSame(1, $block['meta']['skipped']);
        $this->assertSame(4, $block['meta']['created']);
        $this->assertSame($merged, $this->api->landingByExternal('42')['conditions'][0]['feature_id'], 'одно свойство не задето');
        $this->assertSame($merged, $this->api->metaByExternal('7')['feature_id']);
        $this->assertSame($merged, $this->api->metaByExternal('11')['feature_id']);
        $this->assertNotNull($this->api->metaByExternal('9'), 'brand_feature не задета');
    }

    /**
     * Сведение после применения сохраняет посадочную и выключает мета. Оба отпечатка
     * стираются для повтора после исправления плана.
     */
    public function testMergedFeaturesKeepAppliedLandingAndRecoverOnPlanChange(): void
    {
        $env = $this->env();
        $this->stage('full');
        $manifest = $this->manifestWithEdits([
            Contract::FILTER_SEO_LANDINGS_FILE => ['43' => static function (array $data): array {
                $data['enabled'] = true;
                $data['disabled_reason'] = null;
                return $data;
            }],
        ]);
        $this->runApply($env, $manifest);
        $landing = $this->api->landingByExternal('43');
        $this->assertTrue($landing['visible']);
        $meta = $this->api->metaByExternal('10');
        $feature102 = $this->localId($env, 'feature', '102');
        $value9021 = $this->localId($env, 'feature_value', '102:9021');
        $this->remap($env, 'feature', '102', $this->localId($env, 'feature', '101'));
        $this->remap($env, 'feature_value', '102:9021', $this->localId($env, 'feature_value', '101:9012'));

        [, $stats] = $this->runApply($env, $manifest);

        $block = $stats->toArray()['filter_seo'];
        $after = $this->api->landingByExternal('43');
        $this->assertSame(0, $block['landings']['disabled']);
        $this->assertSame(2, $block['landings']['skipped'], '43 и 45');
        $this->assertSame(1, $block['meta']['disabled']);
        $this->assertSame($landing, $after);
        $metaAfter = $this->api->metaByExternal('10');
        $this->assertFalse($metaAfter['enabled']);
        $this->assertSame('feature_merged', $metaAfter['disabled_reason']);
        $this->assertSame([$meta['feature_id'], $meta['second_feature_id']], [$metaAfter['feature_id'], $metaAfter['second_feature_id']]);
        $this->assertContains(['file' => 'landings', 'external_id' => '43', 'code' => 'unmapped_feature', 'ref' => '101+102'], $block['issues']);
        $this->assertContains(['file' => 'meta', 'external_id' => '10', 'code' => 'unmapped_feature', 'ref' => '101+102'], $block['issues']);
        $this->assertSame('', (string) $env->map->findOne(['entity_type' => 'filter_landing', 'external_id' => '43'])->applied_hash);
        $this->assertSame('', (string) $env->map->findOne(['entity_type' => 'filter_meta', 'external_id' => '10'])->applied_hash);

        $writes = count($this->api->writes);
        [, $repeat] = $this->runApply($env, $manifest);
        $this->assertSame(2, $repeat->toArray()['filter_seo']['landings']['skipped']);
        $this->assertSame(1, $repeat->toArray()['filter_seo']['meta']['disabled']);
        $saves = array_slice($this->api->writes, $writes);
        $this->assertNotContains('saveLanding:' . $landing['id'], $saves);
        $this->assertNotContains('saveMeta:' . $meta['id'], $saves);
        $this->assertSame($landing['conditions'], $this->api->landingByExternal('43')['conditions']);

        $this->remap($env, 'feature', '102', $feature102);
        $this->remap($env, 'feature_value', '102:9021', $value9021);
        [, $recovered] = $this->runApply($env, $manifest);
        $this->assertGreaterThanOrEqual(1, $recovered->toArray()['filter_seo']['landings']['updated']);
        $this->assertSame($landing, $this->api->landingByExternal('43'));
        $this->assertTrue($this->api->metaByExternal('10')['enabled']);
    }

    /**
     * ref = все номера ядра группы по возрастанию как чисел, не по порядку полей строки и не как строк:
     * мета 102+99 и посадочная из трёх свойств в одно. Kill-проба: ref без сортировки -> красный.
     */
    public function testMergedFeatureRefListsWholeGroupInNumericOrder(): void
    {
        $env = $this->env();
        $merged = $this->localId($env, 'feature', '101');
        $this->remap($env, 'feature', '102', $merged);
        $this->remap($env, 'feature', '99', $merged);
        $this->remap($env, 'feature_value', '99:9991', $this->localId($env, 'feature_value', '101:9011'));
        $this->stage('full');
        $manifest = $this->manifestWithEdits([
            Contract::FILTER_SEO_LANDINGS_FILE => ['43' => static function (array $data): array {
                array_unshift($data['conditions'], ['feature_external_id' => '99', 'value_external_ids' => ['9991']]);

                return $data;
            }],
            Contract::FILTER_SEO_META_FILE => ['10' => static function (array $data): array {
                $data['feature_external_id'] = '102';
                $data['second_feature_external_id'] = '99';

                return $data;
            }],
        ]);

        [, $stats] = $this->runApply($env, $manifest);

        $issues = $stats->toArray()['filter_seo']['issues'];
        $this->assertContains(['file' => 'landings', 'external_id' => '43', 'code' => 'unmapped_feature', 'ref' => '99+101+102'], $issues);
        $this->assertContains(['file' => 'meta', 'external_id' => '10', 'code' => 'unmapped_feature', 'ref' => '99+102'], $issues);
        $this->assertSame(0, $stats->toArray()['filter_seo']['meta']['failed']);
    }

    public function testFeatureNotFilterableKeepsOwnLandingAndRetries(): void
    {
        $env = $this->env();
        $this->stage('full');
        $this->runApply($env, $this->manifest('full'));
        $before = $this->api->landingByExternal('42');
        $feature = $this->localId($env, 'feature', '102');
        $this->site->notFilterable[$feature] = true;
        $manifest = $this->manifestWithEdits([
            Contract::FILTER_SEO_LANDINGS_FILE => ['42' => static function (array $data): array {
                $data['slug'] = 'updated-landing';
                $data['translations'][0]['name'] = 'Новое название';
                $data['conditions'][0]['value_external_ids'] = ['9022'];
                return $data;
            }],
        ]);

        [, $stats] = $this->runApply($env, $manifest);

        $block = $stats->toArray()['filter_seo'];
        $this->assertSame(0, $block['landings']['disabled']);
        $this->assertSame(3, $block['landings']['skipped'], '42, 43 и 45');
        $this->assertSame($before, $this->api->landingByExternal('42'));
        $this->assertSame('', (string) $env->map->findOne(['entity_type' => 'filter_landing', 'external_id' => '42'])->applied_hash);
        $this->assertContains(['file' => 'landings', 'external_id' => '42', 'code' => 'feature_not_filterable', 'ref' => '102'], $block['issues']);

        unset($this->site->notFilterable[$feature]);
        [, $retry] = $this->runApply($env, $manifest);
        $this->assertSame(2, $retry->toArray()['filter_seo']['landings']['updated']);
        $this->assertSame('updated-landing', $this->api->landingByExternal('42')['url']);
    }

    public function testFeatureNotFilterableSkipsNewLandingAndManualAdoption(): void
    {
        $manual = $this->api->seedManualLanding(self::MANUAL_SLUG);
        $before = $this->api->getLanding($manual);
        $env = $this->env();
        $this->site->notFilterable[$this->localId($env, 'feature', '102')] = true;
        $this->stage('full');
        $manifest = $this->manifestWithEdits([
            Contract::FILTER_SEO_LANDINGS_FILE => ['44' => static function (array $data): array {
                $data['conditions'] = [['feature_external_id' => '102', 'value_external_ids' => ['9021']]];
                return $data;
            }],
        ]);

        [, $stats] = $this->runApply($env, $manifest);

        $block = $stats->toArray()['filter_seo'];
        $this->assertSame(4, $block['landings']['skipped'], '42–45');
        $this->assertSame(0, $block['landings']['adopted']);
        $this->assertNull($this->api->landingByExternal('42'));
        $this->assertSame($before, $this->api->getLanding($manual));
        $this->assertEmpty($env->map->findOne(['entity_type' => 'filter_landing', 'external_id' => '44']));
        $this->assertContains(['file' => 'landings', 'external_id' => '44', 'code' => 'feature_not_filterable', 'ref' => '102'], $block['issues']);
    }

    public function testExactSetAmbiguityUsesTheRetainedLandingSet(): void
    {
        $env = $this->env();
        $this->stage('full');
        $this->runApply($env, $this->manifest('full'));
        $saved = $this->api->landingByExternal('41');
        $this->remap($env, 'feature_value', '101:9012', $saved['conditions'][0]['value_ids'][0]);
        $this->removeMap($env, 'feature_value', '101:9011');
        $manifest = $this->manifestWithEdits([
            Contract::FILTER_SEO_LANDINGS_FILE => [
                '41' => static function (array $data): array {
                    $data['slug'] = 'unused-new-slug';
                    $data['brand_external_id'] = null;
                    return $data;
                },
                '42' => static function (array $data): array {
                    $data['brand_external_id'] = '6';
                    $data['category_external_id'] = '6464';
                    $data['conditions'] = [['feature_external_id' => '101', 'value_external_ids' => ['9012']]];
                    return $data;
                },
            ],
        ]);
        [, $stats] = $this->runApply($env, $manifest);
        $issues = $stats->toArray()['filter_seo']['issues'];
        $this->assertSame($saved, $this->api->landingByExternal('41'));
        $this->assertContains(['file' => 'landings', 'external_id' => '41', 'code' => 'exact_set_ambiguous', 'ref' => $saved['url']], $issues);
        $this->assertContains(['file' => 'landings', 'external_id' => '42', 'code' => 'exact_set_ambiguous', 'ref' => 'nasosy-75-100-mm'], $issues);
    }

    public function testSlugTakenByCategoryWritesLandingDisabled(): void
    {
        $this->api->categoryUrls = ['nasosy-75-100-mm'];
        $env = $this->env();
        $this->stage('full');

        [, $stats] = $this->runApply($env, $this->manifest('full'));

        $block = $stats->toArray()['filter_seo'];
        $l42 = $this->api->landingByExternal('42');
        $this->assertFalse($l42['visible']);
        $this->assertSame('slug_taken_by_category', $l42['disabled_reason']);
        $this->assertSame(1, $block['landings']['disabled']);
        $this->assertContains(['file' => 'landings', 'external_id' => '42', 'code' => 'slug_taken_by_category', 'ref' => 'nasosy-75-100-mm'], $block['issues']);
    }

    public function testManualLandingWinsWithoutAdoptFlag(): void
    {
        $manual = $this->api->seedManualLanding('nasosy-75-100-mm');
        $env = $this->env();
        $this->stage('full');

        [, $stats] = $this->runApply($env, $this->manifest('full'));

        $block = $stats->toArray()['filter_seo'];
        $this->assertNull($this->api->landings[$manual]['external_id'], 'ручная не тронута');
        $this->assertSame(77, $this->api->landings[$manual]['category_id']);
        $this->assertNull($this->api->landingByExternal('42'));
        $this->assertSame(2, $block['landings']['skipped'], '42 и 45');
        $this->assertContains(['file' => 'landings', 'external_id' => '42', 'code' => 'slug_taken_by_manual', 'ref' => 'nasosy-75-100-mm'], $block['issues']);
    }

    public function testManualExactSetAmbiguityIsReportedForCreatedAndUnchangedLanding(): void
    {
        $env = $this->env();
        $category = $this->localId($env, 'category', '6464');
        $brand = $this->localId($env, 'brand', '6');
        $feature = $this->localId($env, 'feature', '101');
        $value = $this->localId($env, 'feature_value', '101:9011');
        $this->site->manualLandingSets[$category] = [
            $brand . '|' . $feature . ':' . $value => true,
        ];
        $this->stage('full');
        $manifest = $this->manifest('full');
        $issue = ['file' => 'landings', 'external_id' => '41', 'code' => 'exact_set_ambiguous',
            'ref' => 'pedrollo-nerzhaveyushchie'];

        [, $first] = $this->runApply($env, $manifest);
        $this->assertContains($issue, $first->toArray()['filter_seo']['issues']);
        $writes = $this->api->writes;

        [, $repeat] = $this->runApply($env, $manifest);
        $this->assertContains($issue, $repeat->toArray()['filter_seo']['issues']);
        $this->assertSame($writes, $this->api->writes);
    }

    /** Адрес истории занят ручной страницей (в том числе освобождённой): 301 не будет, адрес пропущен. */
    public function testRedirectSlugTakenIsSkipped(): void
    {
        $this->api->seedManualLanding('nerzhaveyushchie-pedrollo');
        $env = $this->env();
        $this->stage('full');

        [, $stats] = $this->runApply($env, $this->manifest('full'));

        $this->assertSame([], $this->api->landingByExternal('41')['redirect_from']);
        $this->assertTrue($this->api->landingByExternal('41')['visible']);
        $this->assertContains(['file' => 'landings', 'external_id' => '41', 'code' => 'redirect_slug_taken', 'ref' => 'nerzhaveyushchie-pedrollo'],
            $stats->toArray()['filter_seo']['issues']);
    }

    public function testMetaShadowingManualIsWrittenAndReported(): void
    {
        $env = $this->env();
        $this->stage('full');
        $this->runApply($env, $this->manifest('full'));
        $own = $this->api->metaByExternal('7');
        $manual = $this->api->seedManualMeta($own['category_id'], 'feature', $own['feature_id'], null);
        $this->clearHashes($env, 'filter_meta');

        [, $stats] = $this->runApply($env, $this->manifest('full'));

        $this->assertArrayHasKey($manual, $this->api->metas, 'ручная не удалена');
        $this->assertContains(['file' => 'meta', 'external_id' => '7', 'code' => 'meta_shadows_manual', 'ref' => null],
            $stats->toArray()['filter_seo']['issues']);
        $this->assertSame(5, $stats->toArray()['filter_seo']['meta']['updated']);
    }

    /** Отказ записи API: строка failed с write_failed, статус прогона прежний. */
    public function testWriteFailureDoesNotFailSnapshot(): void
    {
        $this->api->failOn['saveMeta'] = new FakeSeoFilterExchangeException('write_failed');
        $env = $this->env();
        $this->stage('full');

        [$status, $stats] = $this->runApply($env, $this->manifest('full'));

        $block = $stats->toArray()['filter_seo'];
        $this->assertSame(Contract::STATUS_APPLIED, $status);
        $this->assertSame(1, $block['meta']['failed']);
        $this->assertSame(4, $block['meta']['created']);
        $this->assertContains(['file' => 'meta', 'external_id' => '7', 'code' => 'write_failed', 'ref' => 'write_failed'], $block['issues']);
    }

    /**
     * Решение p11: SeoFilter выключен или schemaReady() = false после describe. Снимок не отвергается,
     * ни одна строка не применяется, свои записи не тронуты, failed = rows каждого файла, по одному
     * write_failed на файл с ref seofilter_unavailable.
     */
    public function testUnavailableSeoFilterFailsBlockButNotSnapshot(): void
    {
        $env = $this->env();
        $this->stage('full');
        $this->runApply($env, $this->manifest('full'));
        $landings = $this->api->landings;
        $metas = $this->api->metas;
        $writes = $this->api->writes;
        $this->api->schemaReady = false;

        [$status, $stats] = $this->runApply($env, $this->manifest('full'));

        $block = $stats->toArray()['filter_seo'];
        $this->assertSame(Contract::STATUS_APPLIED, $status);
        $this->assertSame(['received' => 5, 'created' => 0, 'updated' => 0, 'unchanged' => 0, 'adopted' => 0,
            'disabled' => 0, 'skipped' => 0, 'failed' => 5, 'deleted' => 0, 'released' => 0], $block['landings']);
        $this->assertSame(5, $block['meta']['failed']);
        $this->assertSame([
            ['file' => 'landings', 'external_id' => null, 'code' => 'write_failed', 'ref' => 'seofilter_unavailable'],
            ['file' => 'meta', 'external_id' => null, 'code' => 'write_failed', 'ref' => 'seofilter_unavailable'],
        ], $block['issues']);
        $this->assertSame($landings, $this->api->landings);
        $this->assertSame($metas, $this->api->metas);
        $this->assertSame($writes, $this->api->writes);

        // Пустые файлы при недоступном модуле тоже не удаляют свои записи.
        $this->stage('empty');
        [, $stats] = $this->runApply($env, $this->manifest('empty'));
        $this->assertSame(0, $stats->toArray()['filter_seo']['landings']['deleted']);
        $this->assertSame($landings, $this->api->landings);
    }

    /** Любое исключение внутри блока (сайт не отдал языки) ловится: блок failed, прогон applied. */
    public function testUnexpectedErrorInsideBlockIsContained(): void
    {
        $this->site->languagesError = new \RuntimeException('boom');
        $env = $this->env();
        $this->stage('full');

        [$status, $stats] = $this->runApply($env, $this->manifest('full'));

        $block = $stats->toArray()['filter_seo'];
        $this->assertSame(Contract::STATUS_APPLIED, $status);
        $this->assertSame(5, $block['landings']['failed']);
        $this->assertSame(5, $block['meta']['failed']);
        $this->assertSame([], $this->api->writes);
    }

    public function testMetadataPreflightFailureAccountsForAllReceivedRows(): void
    {
        $this->api->failOn['listExchangeOwned'] = new \RuntimeException('cannot list managed metadata');
        $env = $this->env();
        $this->stage('full');

        [$status, $stats] = $this->runApply($env, $this->manifest('full'));

        $block = $stats->toArray()['filter_seo'];
        $this->assertSame(Contract::STATUS_APPLIED, $status);
        $this->assertSame(5, $block['meta']['received']);
        $this->assertSame(5, $block['meta']['failed']);
        $this->assertSame([], $this->api->metas);
        $this->assertSame(4, $block['landings']['created']);
    }

    /** Не больше 50 issues, полный счёт в issues_total; справочные adopted первыми. */
    public function testIssuesAreCappedWithReferenceCodesFirst(): void
    {
        $this->api->seedManualLanding(self::MANUAL_SLUG);
        $env = $this->env();
        $this->stage('full');
        $lines = $this->lines('full', Contract::FILTER_SEO_LANDINGS_FILE);
        $template = json_decode($lines[4], true); // 45: две несопоставленные ссылки
        $extra = [];
        for ($i = 0; $i < 30; $i++) {
            $template['external_id'] = (string) (1 + $i);
            $template['data']['slug'] = 'extra-' . $i;
            $template['hash'] = FilterSeoRowValidator::canonicalHash($template['data']);
            $extra[] = json_encode($template, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        $manifest = $this->replaceFile('full', Contract::FILTER_SEO_LANDINGS_FILE, array_merge($extra, array_slice($lines, 0, 4)));

        [, $stats] = $this->runApply($env, $manifest);

        $block = $stats->toArray()['filter_seo'];
        $this->assertSame(61, $block['issues_total']);
        $this->assertCount(50, $block['issues']);
        $this->assertSame('adopted', $block['issues'][0]['code']);
    }

    // ---------------------------------------------------------------- помощники

    private function env(bool $withFilterSeo = true): object
    {
        $current = 1;
        $languages = $this->createMock(Languages::class);
        $languages->method('getAllLanguages')->willReturn([
            (object) ['id' => 1, 'href_lang' => 'ru'],
            (object) ['id' => 2, 'href_lang' => 'uk'],
        ]);
        $languages->method('getLangId')->willReturnCallback(static function () use (&$current): int {
            return $current;
        });
        $languages->method('setLangId')->willReturnCallback(static function ($id) use (&$current): void {
            $current = (int) $id;
        });
        $env = $this->buildEnv(['UAH' => 7], $languages);
        $this->seedDictionaryMap($env);
        if ($withFilterSeo) {
            $api = $this->api;
            $capability = new FilterSeoCapability(
                static function (): bool { return true; },
                static function () use ($api) { return $api; },
                static function (string $class): bool { return true; }
            );
            $logger = $this->createMock(\Psr\Log\LoggerInterface::class);
            $logged = &$this->logged;
            $logger->method('info')->willReturnCallback(static function (string $m) use (&$logged): void { $logged[] = $m; });
            $property = new \ReflectionProperty($env->applier, 'filterSeoApplier');
            $property->setAccessible(true);
            $property->setValue($env->applier, new FilterSeoApplier($capability, $this->site, $logger));
        }

        return $env;
    }

    private function stage(string $variant): void
    {
        $source = __DIR__ . '/fixtures/golden-filter-seo/' . $variant;
        foreach (scandir($source) ?: [] as $name) {
            if (in_array($name, Contract::FILTER_SEO_FILES, true)) {
                copy($source . '/' . $name, $this->stagingDir . '/' . $name);
            }
        }
    }

    /**
     * Манифест golden с файлами SEO фильтра. Словари и товары golden CoreSync применить не может
     * (у категорий source_identity null и неполные переводы, CategoryV2Validator их отвергает), поэтому
     * карта словарей засевается напрямую — как после их применения этим же снимком.
     *
     * @return array<string, mixed>
     */
    private function manifest(string $variant): array
    {
        $manifest = json_decode((string) file_get_contents(__DIR__ . '/fixtures/golden-filter-seo/' . $variant . '/manifest.json'), true);
        $manifest['files'] = array_values(array_filter($manifest['files'], static function (array $file): bool {
            return in_array($file['name'], Contract::FILTER_SEO_FILES, true);
        }));

        return $manifest;
    }

    /** Карта словарей пакета: узлы 6460/6464/6469, бренды 6/7, свойства 101/102 и их значения. */
    private function seedDictionaryMap(object $env): void
    {
        $rows = [
            ['category', '6460', 11], ['category', '6464', 12], ['category', '6469', 13],
            ['brand', '6', 21], ['brand', '7', 22],
            ['feature', '101', 31], ['feature', '102', 32],
            ['feature_value', '101:9011', 41], ['feature_value', '101:9012', 42],
            ['feature_value', '102:9021', 43], ['feature_value', '102:9022', 44],
        ];
        foreach ($rows as [$type, $externalId, $localId]) {
            $env->map->add(['entity_type' => $type, 'external_id' => $externalId, 'local_id' => $localId,
                'applied_hash' => 'seeded', 'image_state' => null]);
        }
    }

    /** @return array<string, mixed> */
    private function manifestWithoutKey(): array
    {
        $manifest = $this->manifest('full');
        unset($manifest['filter_seo']);
        $manifest['files'] = [];

        return $manifest;
    }

    /** @return array<string, mixed> */
    private function goldenReport(string $variant): array
    {
        return json_decode((string) file_get_contents(__DIR__ . '/fixtures/golden-filter-seo/' . $variant . '/apply-report.json'), true)['filter_seo'];
    }

    /** @return array<int, string> */
    private function lines(string $variant, string $name): array
    {
        $raw = (string) gzdecode((string) file_get_contents(__DIR__ . '/fixtures/golden-filter-seo/' . $variant . '/' . $name));

        return array_values(array_filter(explode("\n", $raw), 'strlen'));
    }

    /**
     * @param array<int, string> $lines
     * @return array<string, mixed>
     */
    private function replaceFile(string $variant, string $name, array $lines): array
    {
        $gz = (string) gzencode(implode("\n", $lines) . "\n");

        return $this->replaceFileBytes($variant, $name, $gz, count($lines));
    }

    private function replaceFileBytes(string $variant, string $name, string $gz, int $rows): array
    {
        file_put_contents($this->stagingDir . '/' . $name, $gz);
        $manifest = $this->manifest($variant);
        foreach ($manifest['files'] as &$file) {
            if ($file['name'] === $name) {
                $file['sha256'] = hash('sha256', $gz);
                $file['bytes'] = strlen($gz);
                $file['rows'] = $rows;
            }
        }
        unset($file);

        return $manifest;
    }

    /**
     * Файлы SEO фильтра golden с правкой отдельных строк (hash пересчитывается), манифест с их sha256.
     *
     * @param array<string, array<string, callable(array<string, mixed>):array<string, mixed>>> $edits
     * @return array<string, mixed>
     */
    private function manifestWithEdits(array $edits): array
    {
        $manifest = $this->manifest('full');
        foreach ($edits as $name => $rows) {
            $lines = $this->lines('full', $name);
            foreach ($lines as $i => $line) {
                $row = json_decode($line, true);
                if (isset($rows[$row['external_id']])) {
                    $row['data'] = $rows[$row['external_id']]($row['data']);
                    $row['hash'] = FilterSeoRowValidator::canonicalHash($row['data']);
                    $lines[$i] = json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                }
            }
            $gz = (string) gzencode(implode("\n", $lines) . "\n");
            file_put_contents($this->stagingDir . '/' . $name, $gz);
            foreach ($manifest['files'] as &$file) {
                if ($file['name'] === $name) {
                    $file['sha256'] = hash('sha256', $gz);
                    $file['bytes'] = strlen($gz);
                }
            }
            unset($file);
        }

        return $manifest;
    }

    private function remap(object $env, string $type, string $externalId, int $localId): void
    {
        $this->removeMap($env, $type, $externalId);
        $env->map->add(['entity_type' => $type, 'external_id' => $externalId, 'local_id' => $localId,
            'applied_hash' => 'remapped', 'image_state' => null]);
    }

    private function localId(object $env, string $type, string $externalId): int
    {
        $row = $env->map->findOne(['entity_type' => $type, 'external_id' => $externalId]);
        $this->assertNotEmpty($row, $type . ' ' . $externalId . ' в карте');

        return (int) $row->local_id;
    }

    private function removeMap(object $env, string $type, string $externalId): void
    {
        foreach ($env->map->rows as $id => $row) {
            if ($row['entity_type'] === $type && (string) $row['external_id'] === $externalId) {
                unset($env->map->rows[$id]);
            }
        }
    }

    private function clearHashes(object $env, string $type): void
    {
        foreach ($env->map->rows as $id => $row) {
            if ($row['entity_type'] === $type) {
                $env->map->rows[$id]['applied_hash'] = 'stale';
            }
        }
    }
}
