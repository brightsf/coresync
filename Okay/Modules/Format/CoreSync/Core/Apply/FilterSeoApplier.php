<?php

namespace Okay\Modules\Format\CoreSync\Core\Apply;

use Aura\Sql\ExtendedPdo;
use Okay\Core\Config;
use Okay\Core\ServiceLocator;
use Okay\Modules\Format\CoreSync\Core\Contract;
use Okay\Modules\Format\CoreSync\Core\FilterSeoCapability;
use Psr\Log\LoggerInterface;

/**
 * Применение SEO фильтра (способность filter_seo 1.0.0, истина: b2bCRM
 * docs/contracts/satellite/filter-seo/v1, README разделы 3, 7-9). Зовётся Applier'ом в full V5 после
 * товаров и редиректов, когда карты категорий, брендов, свойств и значений уже обновлены этим снимком.
 *
 * Пишет через ExchangeApi. Точный откат временного перенятия восстанавливает снимок ручной страницы.
 * Своя запись = строка карты CoreSync типа
 * filter_landing / filter_meta; ручные записи модуля не меняются и не удаляются, кроме явного
 * перенятия посадочной (`adopt_existing`). Признак перенятия хранится в карте (image_state = adopted):
 * перенятая страница при исчезновении строки освобождается, а не удаляется.
 * adoption_pending сохраняет происхождение до записи SeoFilter и позволяет завершить повтор.
 *
 * Строка карты хранит в applied_hash отпечаток sha256(хэш строки | переведённые местные номера и
 * решения сайта): совпал = unchanged без записи; несопоставленная ссылка = отпечаток стирается, и
 * следующий обмен повторит попытку.
 *
 * Сведённые свойства: если два разных свойства ядра записи переводятся в одно местное (план сайта
 * свёл A и B в F), условие "A И B" на сайте невыразимо. Запись не применяется так же, как при
 * несопоставленной ссылке: issue unmapped_feature с ref "A+B" (номера ядра по возрастанию).
 * Посадочная сохраняется, мета выключается, отпечатки стираются для повтора.
 *
 * Ошибки не выходят наружу: результат всегда блок stats.filter_seo, применение снимка не падает.
 */
class FilterSeoApplier
{
    const MAP_ADOPTED = 'adopted';
    const MAP_ADOPTION_PENDING = 'adoption_pending';
    const REF_SEOFILTER_UNAVAILABLE = 'seofilter_unavailable';
    const REASON_NOT_FOUND = 'not_found';
    const REASON_SLUG_TAKEN_BY_CATEGORY = 'slug_taken_by_category';
    const REASON_FEATURE_NOT_FILTERABLE = 'feature_not_filterable';
    const REASON_FEATURE_MERGED = 'feature_merged';

    /** @var FilterSeoCapability */
    private $capability;
    /** @var FilterSeoSiteReader */
    private $site;
    /** @var LoggerInterface|null */
    private $logger;
    /** @var FilterSeoFileReader */
    private $fileReader;
    /** @var FilterSeoRowValidator */
    private $validator;

    /** @var object|null ExchangeApi текущего прогона */
    private $api;
    /** @var MapGateway */
    private $map;
    /** @var FilterSeoReport */
    private $report;
    /** @var array<string, int> href_lang => id языка сайта */
    private $languages = [];
    /** @var FilterSeoLandingSnapshot|null */
    private $landingSnapshots;
    /** @var array<string, array{id: int, manual: ?array}> */
    private $tentativeLandings = [];
    private $withProjection = false;
    private $replay = false;

    public function __construct(
        FilterSeoCapability $capability,
        FilterSeoSiteReader $site,
        ?LoggerInterface $logger = null,
        ?FilterSeoFileReader $fileReader = null,
        ?FilterSeoRowValidator $validator = null,
        ?FilterSeoLandingSnapshot $landingSnapshots = null
    ) {
        $this->capability = $capability;
        $this->site = $site;
        $this->logger = $logger;
        $this->fileReader = $fileReader ?? new FilterSeoFileReader();
        $this->validator = $validator ?? new FilterSeoRowValidator();
        $this->landingSnapshots = $landingSnapshots;
    }

    /**
     * @param array<string, mixed> $manifest принятый манифест с ключом filter_seo
     * @return array<string, mixed> значение stats.filter_seo
     */
    public function apply(
        array $manifest,
        string $stagingDir,
        MapGateway $map,
        bool $withProjection = false,
        bool $replay = false
    ): array {
        if (!$replay) {
            $this->tentativeLandings = [];
        }
        $this->withProjection = $withProjection;
        $this->replay = $replay;
        $this->report = new FilterSeoReport();
        $this->map = $map;
        $this->site->reset();
        $specs = [];
        foreach ((array) ($manifest['files'] ?? []) as $file) {
            $specs[(string) ($file['name'] ?? '')] = (array) $file;
        }
        $files = [
            FilterSeoReport::FILE_LANDINGS => Contract::FILTER_SEO_LANDINGS_FILE,
            FilterSeoReport::FILE_META     => Contract::FILTER_SEO_META_FILE,
        ];

        $this->api = $this->capability->api();

        $this->languages = [];
        $unavailable = null;
        if ($this->api === null) {
            // SeoFilter выключен или схема не готова после describe: снимок применяется, блок нет.
            $unavailable = self::REF_SEOFILTER_UNAVAILABLE;
        } else {
            try {
                $this->languages = $this->site->languages();
            } catch (\Throwable $e) {
                $unavailable = 'site_languages_unavailable';
                $this->error('CoreSync filter_seo: языки сайта не прочитались: ' . $e->getMessage());
            }
        }
        if ($unavailable !== null) {
            // Ни одна строка не применяется, свои записи не трогаются.
            foreach ($files as $kind => $name) {
                $rows = (int) ($specs[$name]['rows'] ?? 0);
                $this->report->add($kind, 'received', $rows);
                $this->report->add($kind, 'failed', $rows);
                $this->report->issue($kind, null, 'write_failed', $unavailable);
            }
            $this->error('CoreSync filter_seo: блок не применён: ' . $unavailable);

            return $this->report->toArray();
        }

        foreach ($files as $kind => $name) {
            $spec = $specs[$name] ?? [];
            $this->report->add($kind, 'received', (int) ($spec['rows'] ?? 0));
            try {
                $this->applyFile($kind, rtrim($stagingDir, '/') . '/' . $name, $spec);
            } catch (\Throwable $e) {
                $this->report->failOutstandingRows($kind);
                $this->report->issue($kind, null, 'write_failed', null);
                $this->error('CoreSync filter_seo: ' . $kind . ' остановлен: ' . $e->getMessage());
            }
        }
        $this->languages = [];

        return $this->report->toArray();
    }

    public function lastReport(): ?FilterSeoReport
    {
        return $this->report;
    }

    /** Check the complete report before its issue list is truncated for the wire payload. */
    public function hasFailures(): bool
    {
        return $this->report !== null && $this->report->hasFailures();
    }

    /** @param array<string, mixed> $spec */
    private function applyFile(string $kind, string $path, array $spec): void
    {
        $read = $this->fileReader->read($path, $spec);
        if ($read['error'] !== null) {
            $this->report->failOutstandingRows($kind);
            $this->report->issue($kind, null, FilterSeoRowValidator::CODE_INVALID_ROW, $read['error']['ref']);
            $this->warning('CoreSync filter_seo: файл ' . basename($path) . ' не прошёл проверку, свои записи не тронуты');

            return;
        }

        $landings = $kind === FilterSeoReport::FILE_LANDINGS;
        $type = $landings ? Contract::ENTITY_FILTER_LANDING : Contract::ENTITY_FILTER_META;
        $ownedMetaIds = $landings ? [] : $this->exchangeOwnedMetaIds();
        $present = [];
        foreach ($read['rows'] as $row) {
            $present[(string) $row['line']['external_id']] = true;
        }
        if ($landings) {
            // Освобождаем адреса удалённых посадочных прежде, чем их запросит преемник.
            $this->removeAbsent($kind, $type, $present);
        }

        $landingSets = [];
        foreach ($read['rows'] as $row) {
            $externalId = (string) $row['line']['external_id'];
            $landing = null;
            try {
                $outcome = $landings
                    ? $this->applyLanding($row['line'], $row['native'], $landing)
                    : $this->applyMeta($row['line'], $row['native'], $ownedMetaIds);
                if ($landing !== null) {
                    $landingSets[$externalId] = $landing;
                }
            } catch (\Throwable $e) {
                $this->report->issue($kind, $externalId, 'write_failed', $this->reason($e));
                $this->error('CoreSync filter_seo: ' . $kind . ' ' . $externalId . ': ' . $e->getMessage());
                $outcome = 'failed';
            }
            $this->report->add($kind, $outcome);
        }

        if ($landings) {
            $this->reportExactSetAmbiguities($landingSets);
        } else {
            $this->removeAbsent($kind, $type, $present);
        }
    }

    /** @param array<string, array{category: int, key: string, slug: string, retained?: true}> $landingSets */
    private function reportExactSetAmbiguities(array $landingSets): void
    {
        $visibleCounts = [];
        $retainedCounts = [];
        foreach ($landingSets as $landing) {
            $category = $landing['category'];
            $key = $landing['key'];
            $visibleCounts[$category][$key] = ($visibleCounts[$category][$key] ?? 0) + 1;
            if (!empty($landing['retained'])) {
                $retainedCounts[$category][$key] = ($retainedCounts[$category][$key] ?? 0) + 1;
            }
        }

        $manualSets = [];
        foreach ($landingSets as $id => $landing) {
            $category = $landing['category'];
            $key = $landing['key'];
            $manualSets[$category] = $manualSets[$category] ?? $this->site->visibleManualLandingSets($category);
            // Keeping a published landing can overlap another row's current, resolved set.
            $exchangeCollision = $visibleCounts[$category][$key] > 1 && isset($retainedCounts[$category][$key]);
            if (isset($manualSets[$category][$key]) || $exchangeCollision) {
                $this->report->issue(FilterSeoReport::FILE_LANDINGS, (string) $id, 'exact_set_ambiguous', $landing['slug']);
            }
        }
    }

    /** @param array<string, true> $present */
    private function removeAbsent(string $kind, string $type, array $present): void
    {
        // Ключ есть, строки нет: запись удалена в ядре.
        foreach ($this->map->allLocalIds($type) as $externalId => $localId) {
            if (isset($present[(string) $externalId])) {
                continue;
            }
            try {
                $this->removeOwn($kind, $type, (string) $externalId, $localId);
            } catch (\Throwable $e) {
                $this->report->issue($kind, (string) $externalId, 'write_failed', $this->reason($e));
                $this->error('CoreSync filter_seo: удаление ' . $kind . ' ' . $externalId . ': ' . $e->getMessage());
            }
        }
    }

    // ---------------------------------------------------------------- посадочные

    /**
     * @param array<string, mixed> $line
     * @param mixed $native
     * @param array{category: int, key: string, slug: string, retained?: true}|null $visibleSet
     * @return string счётчик исхода строки
     */
    private function applyLanding(array $line, $native, ?array &$visibleSet): string
    {
        $kind = FilterSeoReport::FILE_LANDINGS;
        $externalId = (string) $line['external_id'];
        $error = $this->validator->landingError($line, $native, array_keys($this->languages));
        if ($error !== null) {
            $this->report->issue($kind, $externalId, $error['code'], $error['ref']);

            return 'skipped';
        }
        $data = $line['data'];
        $slug = $data['slug'];

        $mapRow = $this->map->find(Contract::ENTITY_FILTER_LANDING, $externalId);
        $mapped = $mapRow === null ? null : $this->api->getLanding((int) $mapRow->local_id);
        $pendingAdoption = $mapRow !== null && ($mapRow->image_state ?? null) === self::MAP_ADOPTION_PENDING;
        $mappedExternalId = (string) ($mapped['external_id'] ?? '');
        $own = $mapped !== null && (!$pendingAdoption || $mappedExternalId === $externalId)
            ? (int) $mapRow->local_id
            : null;

        if ($pendingAdoption && $own === null
            && ($mapped === null || $mappedExternalId !== '' || $mapped['url'] !== $slug || !$data['adopt_existing'])) {
            // The reservation is no longer for this manual landing. Re-evaluate normal ownership.
            $this->map->removeChecked($mapRow);
            $mapRow = null;
            $pendingAdoption = false;
        }

        // Перевод номеров ядра: каждая несопоставленная ссылка — свой issue.
        $unmapped = [];
        $categoryId = $this->local(Contract::ENTITY_CATEGORY, $data['category_external_id'], 'unmapped_category', $unmapped);
        $brandId = $data['brand_external_id'] === null
            ? null
            : $this->local(Contract::ENTITY_BRAND, $data['brand_external_id'], 'unmapped_brand', $unmapped);
        $conditions = [];
        foreach ($data['conditions'] as $condition) {
            $feature = $condition['feature_external_id'];
            $featureId = $this->local(Contract::ENTITY_FEATURE, $feature, 'unmapped_feature', $unmapped);
            $valueIds = [];
            foreach ($condition['value_external_ids'] as $value) {
                $valueIds[] = $this->local(Contract::ENTITY_FEATURE_VALUE, $feature . ':' . $value, 'unmapped_value', $unmapped);
            }
            // Несколько номеров ядра могут указывать на одно значение сайта: в ИЛИ оно одно.
            $valueIds = array_values(array_unique($valueIds, SORT_NUMERIC));
            sort($valueIds, SORT_NUMERIC);
            $conditions[] = ['feature_id' => $featureId, 'value_ids' => $valueIds, 'external' => $feature];
        }
        $merged = self::mergedFeatures(array_map(static function (array $condition): array {
            return [$condition['external'], $condition['feature_id']];
        }, $conditions));
        if ($unmapped !== [] || $merged !== []) {
            foreach ($unmapped as $issue) {
                $this->report->issue($kind, $externalId, $issue[0], $issue[1]);
            }
            foreach ($merged as $ref) {
                $this->report->issue($kind, $externalId, 'unmapped_feature', $ref);
            }
            if ($own !== null) {
                $visibleSet = $this->retainLanding($mapRow, $mapped);
            }

            return 'skipped';
        }

        // Адрес: ручная страница побеждает, кроме явного перенятия; страница в истории чужой — тоже занята.
        $adoptId = null;
        $byUrl = $this->api->findLandingByUrl($slug);
        $byRedirect = $this->api->findLandingByRedirectUrl($slug);
        if ($own === null) {
            // Своя страница, потерявшая строку карты после сбоя записи карты: та же метка ядра.
            if ($byUrl !== null && (string) ($byUrl['external_id'] ?? '') === $externalId
                && !$this->ownedByAnother(Contract::ENTITY_FILTER_LANDING, (int) $byUrl['id'], $externalId)) {
                $own = (int) $byUrl['id'];
            }
        }
        $categoryTaken = $this->api->categoryUrlExists($slug);
        foreach ([$byUrl, $byRedirect] as $holder) {
            if ($holder === null || (int) $holder['id'] === $own || (int) $holder['id'] === $adoptId
                || $this->ownedByAnother(Contract::ENTITY_FILTER_LANDING, (int) $holder['id'], $externalId)) {
                continue; // своя, либо другая своя (смену адресов между своими решает API)
            }
            if ($holder === $byUrl && $own === null && $adoptId === null && $data['adopt_existing'] === true
                && !$categoryTaken && ($byRedirect === null || (int) $byRedirect['id'] === (int) $byUrl['id'])) {
                $adoptId = (int) $byUrl['id'];
                continue;
            }
            $this->report->issue($kind, $externalId, 'slug_taken_by_manual', $slug);

            return 'skipped';
        }
        $target = $own ?? $adoptId;

        // Решения сайта: адрес категории, свойство вне фильтра категории.
        $siteReason = null;
        if ($categoryTaken) {
            $siteReason = self::REASON_SLUG_TAKEN_BY_CATEGORY;
            $this->report->issue($kind, $externalId, 'slug_taken_by_category', $slug);
        }
        $notFilterable = false;
        foreach ($conditions as $condition) {
            if (!$this->site->featureFilterable($condition['feature_id'], $categoryId)) {
                $notFilterable = true;
                $this->report->issue($kind, $externalId, 'feature_not_filterable', $condition['external']);
            }
        }
        if ($notFilterable && !$categoryTaken) {
            $tentative = $this->replay ? ($this->tentativeLandings[$externalId] ?? null) : null;
            if ($tentative !== null && $own === $tentative['id']) {
                $this->undoTentativeLanding($externalId, $tentative, $mapRow, $slug);

                return 'skipped';
            }
            if ($own !== null) {
                $saved = (int) ($mapped['id'] ?? 0) === $own ? $mapped : $this->api->getLanding($own);
                if ($saved !== null) {
                    $visibleSet = $this->retainLanding($mapRow, $saved);
                }
            }

            return 'skipped';
        }

        // История адресов: занятый категорией или чужой страницей адрес пропускается.
        $redirects = [];
        foreach ($data['redirect_from'] as $old) {
            $holders = [$this->api->findLandingByUrl($old), $this->api->findLandingByRedirectUrl($old)];
            $taken = $this->api->categoryUrlExists($old);
            foreach ($holders as $holder) {
                if ($holder !== null && (int) $holder['id'] !== $target) {
                    $taken = true;
                }
            }
            if ($taken) {
                $this->report->issue($kind, $externalId, 'redirect_slug_taken', $old);
                continue;
            }
            $redirects[] = $old;
        }

        $write = [
            'category_id'      => $categoryId,
            'brand_id'         => $brandId,
            'url'              => $slug,
            'redirect_from'    => $redirects,
            'position'         => $data['position'],
            'visible'          => $data['enabled'] && $siteReason === null,
            'robots'           => $data['robots'],
            'external_id'      => $externalId,
            'disabled_reason'  => $siteReason ?? $data['disabled_reason'],
            'visible_products' => $data['visible_products'],
            'conditions'       => array_map(static function (array $condition): array {
                return ['feature_id' => $condition['feature_id'], 'value_ids' => $condition['value_ids']];
            }, $conditions),
            'translations'     => $this->translations($data['translations'], [
                'name' => 'name', 'h1' => 'name_h1', 'meta_title' => 'meta_title',
                'meta_description' => 'meta_description', 'meta_keywords' => 'meta_keywords',
                'annotation_html' => 'annotation', 'description_html' => 'description',
            ]),
        ];
        if ($write['visible']) {
            $visibleSet = [
                'category' => $categoryId,
                'key' => FilterSeoSiteReader::landingSetKey(
                    (int) $brandId, array_column($write['conditions'], 'value_ids', 'feature_id')
                ),
                'slug' => $slug,
            ];
        }
        $digest = $this->digest($line['hash'], $write);
        $outcome = $siteReason !== null ? 'disabled' : null;
        if ($own !== null && !$pendingAdoption && $mapRow !== null && (string) $mapRow->applied_hash === $digest) {
            return $outcome ?? 'unchanged';
        }

        if ($adoptId !== null) {
            if ($this->withProjection) {
                $this->tentativeLandings[$externalId] = ['id' => $adoptId, 'manual' => $this->landingSnapshots()->capture($adoptId)];
            }
            // Keep the manual provenance durable before ExchangeApi marks the page as managed.
            $this->recordMap(Contract::ENTITY_FILTER_LANDING, $externalId, $mapRow, $adoptId, '', self::MAP_ADOPTION_PENDING);
            $mapRow = $this->map->find(Contract::ENTITY_FILTER_LANDING, $externalId);
            if ($mapRow === null || (int) $mapRow->local_id !== $adoptId
                || ($mapRow->image_state ?? null) !== self::MAP_ADOPTION_PENDING) {
                throw new \RuntimeException('CoreSync filter_seo: adoption reservation readback mismatch');
            }
            $this->info('CoreSync filter_seo: перенятие ручной посадочной ' . $slug . ' (id ' . $adoptId
                . ') под запись ядра ' . $externalId . ', прежнее содержимое: '
                . json_encode($this->api->getLanding($adoptId), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }
        $localId = (int) $this->api->saveLanding($target, $write);
        if ($this->withProjection && $target === null) {
            $this->tentativeLandings[$externalId] = ['id' => $localId, 'manual' => null];
        }

        if ($adoptId !== null || ($pendingAdoption && $own !== null)) {
            $this->recordMap(Contract::ENTITY_FILTER_LANDING, $externalId, $mapRow, $localId, $digest, self::MAP_ADOPTED);
            $saved = $this->map->find(Contract::ENTITY_FILTER_LANDING, $externalId);
            if ($saved === null || ($saved->image_state ?? null) !== self::MAP_ADOPTED) {
                throw new \RuntimeException('CoreSync filter_seo: adoption finalization readback mismatch');
            }
            $this->report->issue($kind, $externalId, 'adopted', $slug);

            return 'adopted';
        }
        // Признак перенятия принадлежит странице: пересозданная обменом страница его не наследует.
        $this->recordMap(Contract::ENTITY_FILTER_LANDING, $externalId, $mapRow, $localId, $digest,
            $mapRow !== null && $own !== null && (int) $mapRow->local_id === $own ? ($mapRow->image_state ?? null) : null);

        return $outcome ?? ($mapRow !== null && $own !== null && (int) $mapRow->local_id === $own ? 'updated' : 'created');
    }

    /** @param array{id: int, manual: ?array} $tentative */
    private function undoTentativeLanding(string $externalId, array $tentative, ?object $mapRow, string $slug): void
    {
        $id = $tentative['id'];
        $manual = $tentative['manual'];
        $this->landingSnapshots()->undo($id, $externalId, $manual, function () use ($id, $manual, $mapRow): void {
            if ($manual === null) {
                $this->api->deleteLanding($id);
            } else {
                $this->api->releaseLanding($id);
            }
            if ($mapRow !== null) {
                $this->map->removeChecked($mapRow);
            }
        });

        $kind = FilterSeoReport::FILE_LANDINGS;
        $this->report->add($kind, $manual === null ? 'deleted' : 'released');
        if ($manual !== null) {
            $this->report->issue($kind, $externalId, 'released', $slug);
        }
        unset($this->tentativeLandings[$externalId]);
    }

    private function landingSnapshots(): FilterSeoLandingSnapshot
    {
        if ($this->landingSnapshots === null) {
            $services = ServiceLocator::getInstance();
            $this->landingSnapshots = new FilterSeoLandingSnapshot(
                $services->getService(ExtendedPdo::class),
                $services->getService(Config::class)
            );
        }

        return $this->landingSnapshots;
    }

    /**
     * @return array{category: int, key: string, slug: string, retained: true}|null
     */
    private function retainLanding(?object $mapRow, array $saved): ?array
    {
        if ($mapRow !== null) {
            $this->map->recordUpdateChecked($mapRow, (int) $saved['id'], '', $mapRow->image_state ?? null);
        }
        // Ranges cannot be represented by the discrete exact-set key.
        if (empty($saved['visible']) || !empty($saved['ranges'])) {
            return null;
        }

        return [
            'category' => (int) $saved['category_id'],
            'key' => FilterSeoSiteReader::landingSetKey(
                (int) $saved['brand_id'], array_column($saved['conditions'], 'value_ids', 'feature_id')
            ),
            'slug' => (string) $saved['url'],
            'retained' => true,
        ];
    }

    // ---------------------------------------------------------------- мета пересечения

    /**
     * @param array<string, mixed> $line
     * @param mixed $native
     * @param array<int, string> $ownedMetaIds id записей меты с меткой обмена => метка
     * @return string
     */
    private function applyMeta(array $line, $native, array $ownedMetaIds): string
    {
        $kind = FilterSeoReport::FILE_META;
        $externalId = (string) $line['external_id'];
        $error = $this->validator->metaError($line, $native, array_keys($this->languages));
        if ($error !== null) {
            $this->report->issue($kind, $externalId, $error['code'], $error['ref']);

            return 'skipped';
        }
        $data = $line['data'];

        $mapRow = $this->map->find(Contract::ENTITY_FILTER_META, $externalId);
        $own = null;
        if ($mapRow !== null && isset($ownedMetaIds[(int) $mapRow->local_id])) {
            $own = (int) $mapRow->local_id;
        }

        $unmapped = [];
        $categoryId = $data['category_external_id'] === null
            ? 0
            : $this->local(Contract::ENTITY_CATEGORY, $data['category_external_id'], 'unmapped_category', $unmapped);
        $featureId = $data['feature_external_id'] === null
            ? null
            : $this->local(Contract::ENTITY_FEATURE, $data['feature_external_id'], 'unmapped_feature', $unmapped);
        $secondId = $data['second_feature_external_id'] === null
            ? null
            : $this->local(Contract::ENTITY_FEATURE, $data['second_feature_external_id'], 'unmapped_feature', $unmapped);
        // feature_feature с "любым" вторым свойством и мета одного свойства сведения не касаются.
        $merged = $secondId === null ? [] : self::mergedFeatures([
            [$data['feature_external_id'], $featureId],
            [$data['second_feature_external_id'], $secondId],
        ]);
        if ($unmapped !== [] || $merged !== []) {
            foreach ($unmapped as $issue) {
                $this->report->issue($kind, $externalId, $issue[0], $issue[1]);
            }
            foreach ($merged as $ref) {
                $this->report->issue($kind, $externalId, 'unmapped_feature', $ref);
            }
            if ($own === null) {
                return 'skipped';
            }
            $this->api->setMetaEnabled($own, false, $unmapped[0][0] ?? self::REASON_FEATURE_MERGED);
            $this->map->recordUpdateChecked($mapRow, $own, '', null);

            return 'disabled';
        }

        // Тот же ключ у ручной записи модуля: своя пишется, ручная остаётся ниже по приоритету.
        foreach ($this->api->findMetaByKey($categoryId, $data['type'], $featureId, $secondId) as $record) {
            $recordId = (int) $record['id'];
            $label = $record['external_id'] ?? null;
            if ($own === null && $label === $externalId
                && !$this->ownedByAnother(Contract::ENTITY_FILTER_META, $recordId, $externalId)) {
                $own = $recordId; // своя запись без строки карты после сбоя записи карты
                continue;
            }
            if ($recordId !== $own && $label === null) {
                $this->report->issue($kind, $externalId, 'meta_shadows_manual', null);
            }
        }

        // Общая запись: только категории сайта из карты CoreSync (узлы канала) на момент применения.
        $scopeIds = [];
        if ($data['category_external_id'] === null) {
            $scopeIds = array_values(array_unique(array_map('intval', $this->map->allLocalIds(Contract::ENTITY_CATEGORY))));
            sort($scopeIds);
        }
        $write = [
            'category_id'        => $categoryId,
            'scope'              => $data['category_external_id'] === null ? 'listed' : 'all',
            'scope_category_ids' => $scopeIds,
            'type'               => $data['type'],
            'feature_id'         => $featureId,
            'second_feature_id'  => $secondId,
            'enabled'            => $data['enabled'],
            'robots'             => $data['robots'],
            'external_id'        => $externalId,
            'disabled_reason'    => $data['disabled_reason'],
            'position'           => 0,
            'translations'       => $this->translations($data['translations'], [
                'h1' => 'name_h1', 'meta_title' => 'meta_title', 'meta_keywords' => 'meta_keywords',
                'meta_description' => 'meta_description', 'annotation_html' => 'annotation',
                'description_html' => 'description',
            ]),
        ];
        $digest = $this->digest($line['hash'], $write);
        if ($own !== null && $mapRow !== null && (string) $mapRow->applied_hash === $digest) {
            return 'unchanged';
        }
        $localId = (int) $this->api->saveMeta($own, $write);
        $this->recordMap(Contract::ENTITY_FILTER_META, $externalId, $mapRow, $localId, $digest, null);

        return $mapRow !== null && $own !== null && (int) $mapRow->local_id === $own ? 'updated' : 'created';
    }

    // ---------------------------------------------------------------- удаление и освобождение

    private function removeOwn(string $kind, string $type, string $externalId, int $localId): void
    {
        $row = $this->map->find($type, $externalId);
        if ($row === null) {
            return;
        }
        $state = (string) ($row->image_state ?? '');
        if ($type === Contract::ENTITY_FILTER_LANDING
            && in_array($state, [self::MAP_ADOPTED, self::MAP_ADOPTION_PENDING], true)) {
            // Перенятая страница остаётся ручной с прежним адресом и последним содержимым.
            $landing = $this->api->getLanding($localId);
            if ($state === self::MAP_ADOPTION_PENDING && (string) ($landing['external_id'] ?? '') !== $externalId) {
                $this->map->removeChecked($row);

                return;
            }
            $this->tolerateNotFound(function () use ($localId): void {
                $this->api->releaseLanding($localId);
            });
            $this->map->removeChecked($row);
            $this->report->add($kind, 'released');
            $this->report->issue($kind, $externalId, 'released', is_array($landing) ? (string) $landing['url'] : null);

            return;
        }
        $this->tolerateNotFound(function () use ($type, $localId): void {
            if ($type === Contract::ENTITY_FILTER_LANDING) {
                $this->api->deleteLanding($localId);
            } else {
                $this->api->deleteMeta($localId);
            }
        });
        $this->map->removeChecked($row);
        $this->report->add($kind, 'deleted');
    }

    /** Повтор delete/release после частичного сбоя получает not_found: запись уже снята. */
    private function tolerateNotFound(callable $call): void
    {
        try {
            $call();
        } catch (\RuntimeException $e) {
            if ($this->reason($e) !== self::REASON_NOT_FOUND) {
                throw $e;
            }
        }
    }

    // ---------------------------------------------------------------- помощники

    /**
     * @param array<int, array{0:string, 1:string}> $unmapped
     */
    private function local(string $type, string $externalId, string $code, array &$unmapped): int
    {
        $localId = $this->map->localId($type, $externalId);
        if ($localId === null || $localId < 1) {
            $unmapped[] = [$code, $externalId];

            return 0;
        }

        return $localId;
    }

    /**
     * Группы разных свойств ядра, переведённых в одно местное свойство. Несопоставленные (0) не в счёт:
     * о них уже есть свой issue.
     *
     * @param array<int, array{0: string, 1: int}> $features [номер ядра, местный номер]
     * @return array<int, string> ref каждой группы: номера ядра через "+" по возрастанию как чисел
     */
    private static function mergedFeatures(array $features): array
    {
        $groups = [];
        foreach ($features as [$external, $localId]) {
            if ($localId > 0) {
                $groups[$localId][$external] = $external;
            }
        }
        $refs = [];
        foreach ($groups as $externals) {
            if (count($externals) < 2) {
                continue;
            }
            $externals = array_values($externals);
            usort($externals, [FilterSeoRowValidator::class, 'compareIds']);
            $refs[] = implode('+', $externals);
        }

        return $refs;
    }

    /** Другая строка карты того же типа уже держит этот местный номер. */
    private function ownedByAnother(string $type, int $localId, string $externalId): bool
    {
        foreach ($this->map->findByLocalId($type, $localId) as $row) {
            if ((string) $row->external_id !== $externalId) {
                return true;
            }
        }

        return false;
    }

    /** @return array<int, string> id меты => метка обмена */
    private function exchangeOwnedMetaIds(): array
    {
        $owned = [];
        foreach ((array) ($this->api->listExchangeOwned()['metas'] ?? []) as $record) {
            $owned[(int) $record['id']] = (string) $record['external_id'];
        }

        return $owned;
    }

    /**
     * Переводы строки на языки сайта; язык строки, которого нет на сайте, пропускается молча.
     *
     * @param array<int, array<string, string>> $translations
     * @param array<string, string> $fields поле строки => поле SeoFilter
     * @return array<int, array<string, string>>
     */
    private function translations(array $translations, array $fields): array
    {
        $out = [];
        foreach ($translations as $translation) {
            $langId = $this->languages[$translation['language']] ?? null;
            if ($langId === null) {
                continue;
            }
            foreach ($fields as $from => $to) {
                $out[$langId][$to] = $translation[$from];
            }
        }
        ksort($out);

        return $out;
    }

    /** @param array<string, mixed> $write */
    private function digest(string $hash, array $write): string
    {
        return hash('sha256', $hash . '|' . json_encode($write, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /** @param object|null $mapRow */
    private function recordMap(string $type, string $externalId, $mapRow, int $localId, string $digest, ?string $state): void
    {
        if ($mapRow !== null) {
            $this->map->recordUpdateChecked($mapRow, $localId, $digest, $state);
        } else {
            $this->map->recordCreateChecked($type, $externalId, $localId, $digest, $state);
        }
    }

    private function reason(\Throwable $e): ?string
    {
        if (method_exists($e, 'getReason')) {
            $reason = $e->getReason();

            return is_string($reason) ? $reason : null;
        }

        return null;
    }

    private function info(string $message): void
    {
        if ($this->logger !== null) {
            $this->logger->info($message);
        }
    }

    private function warning(string $message): void
    {
        if ($this->logger !== null) {
            $this->logger->warning($message);
        }
    }

    private function error(string $message): void
    {
        if ($this->logger !== null) {
            $this->logger->error($message);
        }
    }
}
