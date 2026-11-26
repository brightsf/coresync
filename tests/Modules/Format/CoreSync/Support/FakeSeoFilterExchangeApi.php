<?php

namespace Tests\Modules\Format\CoreSync\Support;

/**
 * Отказ API с кодом, как Okay\Modules\Format\SeoFilter\Exchange\ExchangeException.
 */
class FakeSeoFilterExchangeException extends \RuntimeException
{
    /** @var string */
    private $reason;

    public function __construct(string $reason, string $message = '')
    {
        parent::__construct($message !== '' ? $message : $reason);
        $this->reason = $reason;
    }

    public function getReason(): string
    {
        return $this->reason;
    }
}

/**
 * In-memory двойник ExchangeApi канонического Format/SeoFilter (seofilter-canon adbdae7,
 * docs/exchange-api.md): те же методы, формы массивов и коды отказа (url_taken, redirect_url_taken,
 * not_found, invalid_data). Реальный API на MySQL проверяет интеграционный тест
 * tools/filter-seo-integration.
 */
class FakeSeoFilterExchangeApi
{
    /** @var int */
    public $apiVersion = 1;
    /** @var bool */
    public $schemaReady = true;
    /** @var array<int, array<string, mixed>> */
    public $landings = [];
    /** @var array<int, array<string, mixed>> */
    public $metas = [];
    /** @var array<int, string> адреса категорий сайта */
    public $categoryUrls = [];
    /** @var list<string> журнал записей: метод:id */
    public $writes = [];
    /** @var array<string, \Throwable> метод => отказ (одноразовый) */
    public $failOn = [];
    /** @var int */
    private $nextId = 1;

    public function apiVersion(): int
    {
        return $this->apiVersion;
    }

    public function schemaReady(): bool
    {
        return $this->schemaReady;
    }

    /** Ручная посадочная сайта (без метки обмена). */
    public function seedManualLanding(string $url, array $override = []): int
    {
        $id = $this->nextId++;
        $this->landings[$id] = array_merge([
            'id' => $id, 'category_id' => 77, 'brand_id' => null, 'url' => $url, 'redirect_from' => [],
            'position' => 5, 'visible' => true, 'robots' => null, 'external_id' => null,
            'disabled_reason' => null, 'visible_products' => null, 'conditions' => [],
            'translations' => [1 => ['name' => 'Manual', 'name_h1' => 'Manual H1', 'meta_title' => '',
                'meta_description' => '', 'meta_keywords' => '', 'annotation' => '', 'description' => '']],
        ], $override);

        return $id;
    }

    /** Ручная мета пересечения. */
    public function seedManualMeta(int $categoryId, string $type, ?int $featureId, ?int $secondId): int
    {
        $id = $this->nextId++;
        $this->metas[$id] = ['id' => $id, 'category_id' => $categoryId, 'scope' => 'all', 'scope_category_ids' => [],
            'type' => $type, 'feature_id' => $featureId, 'second_feature_id' => $secondId, 'enabled' => true,
            'robots' => null, 'external_id' => null, 'disabled_reason' => null, 'position' => 0, 'translations' => []];

        return $id;
    }

    public function findLandingByUrl(string $url): ?array
    {
        foreach ($this->landings as $landing) {
            if ($landing['url'] === $url) {
                return ['id' => $landing['id'], 'external_id' => $landing['external_id'], 'category_id' => $landing['category_id']];
            }
        }

        return null;
    }

    public function findLandingByRedirectUrl(string $url): ?array
    {
        foreach ($this->landings as $landing) {
            if (in_array($url, $landing['redirect_from'], true)) {
                return ['id' => $landing['id'], 'external_id' => $landing['external_id'], 'category_id' => $landing['category_id']];
            }
        }

        return null;
    }

    public function categoryUrlExists(string $url): bool
    {
        return in_array($url, $this->categoryUrls, true);
    }

    public function getLanding(int $id): ?array
    {
        return $this->landings[$id] ?? null;
    }

    public function saveLanding(?int $id, array $data): int
    {
        $this->maybeFail('saveLanding');
        foreach (['category_id', 'brand_id', 'url', 'redirect_from', 'position', 'visible', 'robots', 'external_id',
                     'disabled_reason', 'visible_products', 'conditions', 'translations'] as $key) {
            if (!array_key_exists($key, $data)) {
                throw new FakeSeoFilterExchangeException('invalid_data', 'missing ' . $key);
            }
        }
        if ($id !== null && !isset($this->landings[$id])) {
            throw new FakeSeoFilterExchangeException('not_found');
        }
        if ((int) $data['category_id'] < 1 || ($data['brand_id'] === null && $data['conditions'] === [])) {
            throw new FakeSeoFilterExchangeException('invalid_data');
        }
        foreach ($data['conditions'] as $condition) {
            if ((int) $condition['feature_id'] < 1 || $condition['value_ids'] === []) {
                throw new FakeSeoFilterExchangeException('invalid_data');
            }
        }
        foreach ($this->landings as $other) {
            if ($other['id'] === $id) {
                continue;
            }
            if ($other['url'] === $data['url'] || in_array($data['url'], $other['redirect_from'], true)) {
                throw new FakeSeoFilterExchangeException('url_taken');
            }
            foreach ($data['redirect_from'] as $old) {
                if ($other['url'] === $old || in_array($old, $other['redirect_from'], true)) {
                    throw new FakeSeoFilterExchangeException('redirect_url_taken');
                }
            }
        }
        if ($id === null) {
            $id = $this->nextId++;
            $translations = $data['translations'];
        } else {
            $translations = array_replace($this->landings[$id]['translations'], $data['translations']);
        }
        $this->landings[$id] = array_merge($data, [
            'id' => $id, 'visible' => (bool) $data['visible'], 'translations' => $translations,
        ]);
        $this->writes[] = 'saveLanding:' . $id;

        return $id;
    }

    public function deleteLanding(int $id): void
    {
        $this->maybeFail('deleteLanding');
        $this->requireLanding($id);
        unset($this->landings[$id]);
        $this->writes[] = 'deleteLanding:' . $id;
    }

    public function releaseLanding(int $id): void
    {
        $this->maybeFail('releaseLanding');
        $this->requireLanding($id);
        $this->landings[$id]['external_id'] = null;
        $this->writes[] = 'releaseLanding:' . $id;
    }

    public function setLandingVisibility(int $id, bool $visible, ?string $reason): void
    {
        $this->requireLanding($id);
        $this->landings[$id]['visible'] = $visible;
        $this->landings[$id]['disabled_reason'] = $reason;
        $this->writes[] = 'setLandingVisibility:' . $id;
    }

    public function saveMeta(?int $id, array $data): int
    {
        $this->maybeFail('saveMeta');
        if ($id !== null && !isset($this->metas[$id])) {
            throw new FakeSeoFilterExchangeException('not_found');
        }
        if (($data['category_id'] > 0 && $data['scope'] !== 'all')
            || ($data['scope'] === 'all' && $data['scope_category_ids'] !== [])) {
            throw new FakeSeoFilterExchangeException('invalid_data');
        }
        if ($id === null) {
            $id = $this->nextId++;
        }
        $this->metas[$id] = array_merge($data, ['id' => $id]);
        $this->writes[] = 'saveMeta:' . $id;

        return $id;
    }

    public function deleteMeta(int $id): void
    {
        $this->maybeFail('deleteMeta');
        if (!isset($this->metas[$id])) {
            throw new FakeSeoFilterExchangeException('not_found');
        }
        unset($this->metas[$id]);
        $this->writes[] = 'deleteMeta:' . $id;
    }

    public function setMetaEnabled(int $id, bool $enabled, ?string $reason): void
    {
        if (!isset($this->metas[$id])) {
            throw new FakeSeoFilterExchangeException('not_found');
        }
        $this->metas[$id]['enabled'] = $enabled;
        $this->metas[$id]['disabled_reason'] = $reason;
        $this->writes[] = 'setMetaEnabled:' . $id;
    }

    public function findMetaByKey(int $categoryId, string $type, ?int $featureId, ?int $secondFeatureId): array
    {
        $out = [];
        foreach ($this->metas as $meta) {
            if ($meta['category_id'] !== $categoryId || $meta['type'] !== $type) {
                continue;
            }
            $direct = $meta['feature_id'] === $featureId && $meta['second_feature_id'] === $secondFeatureId;
            $swapped = $type === 'feature_feature'
                && $meta['feature_id'] === $secondFeatureId && $meta['second_feature_id'] === $featureId;
            if ($direct || $swapped) {
                $out[] = ['id' => $meta['id'], 'external_id' => $meta['external_id']];
            }
        }

        return $out;
    }

    public function listExchangeOwned(): array
    {
        $this->maybeFail('listExchangeOwned');
        $out = ['landings' => [], 'metas' => []];
        foreach (['landings' => $this->landings, 'metas' => $this->metas] as $key => $records) {
            foreach ($records as $record) {
                if ($record['external_id'] !== null) {
                    $out[$key][] = ['id' => $record['id'], 'external_id' => (string) $record['external_id']];
                }
            }
        }

        return $out;
    }

    /** @return array<string, mixed>|null посадочная с этой меткой обмена */
    public function landingByExternal(string $externalId): ?array
    {
        foreach ($this->landings as $landing) {
            if ($landing['external_id'] === $externalId) {
                return $landing;
            }
        }

        return null;
    }

    /** @return array<string, mixed>|null */
    public function metaByExternal(string $externalId): ?array
    {
        foreach ($this->metas as $meta) {
            if ($meta['external_id'] === $externalId) {
                return $meta;
            }
        }

        return null;
    }

    private function requireLanding(int $id): void
    {
        if (!isset($this->landings[$id])) {
            throw new FakeSeoFilterExchangeException('not_found');
        }
    }

    private function maybeFail(string $method): void
    {
        if (isset($this->failOn[$method])) {
            $error = $this->failOn[$method];
            unset($this->failOn[$method]);
            throw $error;
        }
    }
}
