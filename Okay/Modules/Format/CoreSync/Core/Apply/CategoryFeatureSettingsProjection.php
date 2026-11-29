<?php

declare(strict_types=1);

namespace Okay\Modules\Format\CoreSync\Core\Apply;

use Okay\Modules\Format\CoreSync\Core\Contract;
use Okay\Modules\Format\CoreSync\Core\Exceptions\ManifestException;
use Okay\Modules\Format\CoreSync\Core\Exceptions\NdjsonReadException;
use Okay\Modules\Format\CoreSync\Core\NdjsonGzReader;

final class CategoryFeatureSettingsProjection
{
    private $reader;

    public function __construct(NdjsonGzReader $reader)
    {
        $this->reader = $reader;
    }

    /**
     * Build the complete local projection after the snapshot dictionary maps have been applied.
     * null keeps the current generation, [] replaces it with no managed categories.
     *
     * @param callable(string,string):?int $localId
     * @return array<int, array>|null
     */
    public function prepare(array $manifest, string $directory, callable $localId): ?array
    {
        if (!isset($manifest[Contract::MANIFEST_CATEGORY_FEATURE_SETTINGS_KEY])) {
            return null;
        }
        $files = array_column($manifest['files'], null, 'name');
        $name = Contract::CATEGORY_FEATURE_SETTINGS_FILE;
        if (!isset($files['categories.ndjson.gz'], $files['features.ndjson.gz'])) {
            throw new ManifestException('Category feature settings require the snapshot category and feature dictionaries');
        }
        $file = $files[$name] ?? [];
        $path = $directory . '/' . $name;
        clearstatcache(true, $path);
        if (!is_file($path) || filesize($path) !== ($file['bytes'] ?? null)
            || hash_file('sha256', $path) !== ($file['sha256'] ?? null)) {
            throw new ManifestException('Category feature settings file missing or checksum mismatch');
        }

        try {
            $categories = $this->dictionary($directory . '/categories.ndjson.gz');
            $features = $this->dictionary($directory . '/features.ndjson.gz', true);
            $external = [];
            $local = [];
            $read = $this->reader->each($path, function (array $line, int $number, string $raw) use (
                &$external, &$local, $categories, $features, $localId
            ): void {
                $id = $line['external_id'];
                if (!$this->isExternalId($id) || !isset($categories[$id]) || isset($external[$id])) {
                    throw new ManifestException('Invalid or repeated category in settings at line ' . $number);
                }
                $external[$id] = true;
                $category = $localId(Contract::ENTITY_CATEGORY, $id);
                if ($category === null || $category <= 0) {
                    throw new ManifestException('Category feature settings mapping missing for category ' . $id);
                }
                $policy = $this->policy($line, $raw, $features, $localId);
                if (isset($local[$category]) && $local[$category] !== $policy) {
                    throw new ManifestException('Conflicting category feature settings for local category ' . $category);
                }
                $local[$category] = $policy;
            });
            if ($read['broken'] !== 0 || $read['valid'] !== ($file['rows'] ?? null)) {
                throw new ManifestException('Category feature settings row count or shape mismatch');
            }

            foreach ($categories as $id => $_) {
                if (isset($external[$id])) {
                    continue;
                }
                $category = $localId(Contract::ENTITY_CATEGORY, (string) $id);
                if ($category !== null && isset($local[$category])) {
                    throw new ManifestException('Managed and unmanaged nodes share local category ' . $category);
                }
            }
            ksort($local, SORT_NUMERIC);

            return $local;
        } catch (NdjsonReadException $e) {
            throw new ManifestException('Category feature settings: ' . $e->getMessage(), 0, $e);
        }
    }

    private function dictionary(string $path, bool $listFeatures = false): array
    {
        $ids = [];
        $read = $this->reader->each($path, static function (array $line) use (&$ids, $listFeatures): void {
            $id = $line['external_id'];
            if (!is_string($id) || $id === '' || isset($ids[$id])) {
                throw new ManifestException('Invalid or repeated dictionary ID for category feature settings');
            }
            $ids[$id] = !$listFeatures || ($line['data']['type'] ?? null) === 'list';
        });
        if ($read['broken'] !== 0) {
            throw new ManifestException('Broken dictionary for category feature settings');
        }

        return $ids;
    }

    private function policy(array $line, string $raw, array $dictionary, callable $localId): array
    {
        $document = json_decode($raw);
        if (count($line) !== 3 || !is_object($document->data ?? null) || count($line['data']) !== 1
            || !is_array($document->data->features ?? null)) {
            throw new ManifestException('Invalid category feature settings envelope');
        }
        $seen = [];
        $rows = [];
        $order = [];
        foreach ($line['data']['features'] as $i => $rule) {
            if (!is_object($document->data->features[$i]) || count($rule) !== 4
                || !$this->isExternalId($rule['feature_external_id'] ?? null)
                || !is_int($rule['position'] ?? null) || $rule['position'] < 0
                || !is_bool($rule['show_in_filter'] ?? null) || !is_bool($rule['show_in_preview'] ?? null)) {
                throw new ManifestException('Invalid category feature settings rule');
            }
            $id = $rule['feature_external_id'];
            if (empty($dictionary[$id]) || isset($seen[$id])) {
                throw new ManifestException('Invalid or repeated feature in category settings: ' . $id);
            }
            $seen[$id] = true;
            $feature = $localId(Contract::ENTITY_FEATURE, $id);
            if ($feature === null || $feature <= 0) {
                throw new ManifestException('Category feature settings mapping missing for feature ' . $id);
            }
            $mapping = [
                'feature_id' => $feature,
                'position' => $rule['position'],
                'show_in_filter' => $rule['show_in_filter'],
                'show_in_preview' => $rule['show_in_preview'],
            ];
            if (isset($rows[$feature]) && $rows[$feature] !== $mapping) {
                throw new ManifestException('Conflicting aliases in category feature settings for feature ' . $feature);
            }
            $rows[$feature] = $mapping;
            if (!isset($order[$feature]) || FilterSeoRowValidator::compareIds($id, $order[$feature]) < 0) {
                $order[$feature] = $id;
            }
        }
        $digest = FilterSeoRowValidator::canonicalHash($line['data']);
        if ($line['hash'] !== $digest) {
            throw new ManifestException('Category feature settings row hash mismatch');
        }
        uksort($rows, static function (int $a, int $b) use ($rows, $order): int {
            return ($rows[$a]['position'] <=> $rows[$b]['position'])
                ?: FilterSeoRowValidator::compareIds($order[$a], $order[$b]);
        });

        return array_values($rows);
    }

    private function isExternalId($id): bool
    {
        return is_string($id) && preg_match('/\A[1-9][0-9]*\z/', $id) === 1;
    }
}
