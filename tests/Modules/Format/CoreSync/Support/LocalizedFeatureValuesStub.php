<?php

declare(strict_types=1);

namespace Tests\Modules\Format\CoreSync\Support;

/** Feature values with per-language labels, as ok_features_values plus its language table. */
final class LocalizedFeatureValuesStub
{
    /** @var array<int, array<string, mixed>> language-neutral rows */
    public $rows = [];
    /** @var array<int, array<int, string>> value id => language id => label */
    public $labels = [];
    /** @var list<array<string, mixed>> */
    public $addCalls = [];
    /** @var list<array{product_id:int, value_id:int}> */
    public $productValues = [];
    /** @var list<array<int, int>> */
    public $countCalls = [];
    /** @var list<array{0:int, 1:array<string, mixed>}> */
    public $updateCalls = [];
    /** @var callable(): int */
    private $language;
    /** @var int */
    private $nextId = 1000;

    public function __construct(callable $language)
    {
        $this->language = $language;
    }

    public function seed(int $id, int $featureId, string $translit, array $labels): void
    {
        $this->rows[$id] = ['id' => $id, 'feature_id' => $featureId, 'translit' => $translit];
        foreach ($labels as $language => $label) {
            $this->labels[$id][$language === 'ru' ? 1 : 2] = $label;
        }
    }

    public function labelsOf(int $id): array
    {
        return ['ru' => $this->labels[$id][1] ?? null, 'uk' => $this->labels[$id][2] ?? null];
    }

    public function add($object)
    {
        $object = (array) $object;
        $this->addCalls[] = $object;
        $id = $this->nextId++;
        $value = $object['value'] ?? null;
        unset($object['value']);
        $this->rows[$id] = ['id' => $id] + $object;
        if ($value !== null) {
            $this->labels[$id][($this->language)()] = (string) $value;
        }

        return $id;
    }

    public function update($id, $object)
    {
        $object = (array) $object;
        if (!isset($this->rows[(int) $id])) {
            return true;
        }
        $this->updateCalls[] = [(int) $id, $object];
        if (array_key_exists('value', $object)) {
            $this->labels[(int) $id][($this->language)()] = (string) $object['value'];
            unset($object['value']);
        }
        $this->rows[(int) $id] = array_merge($this->rows[(int) $id], $object);

        return true;
    }

    public function find(array $filter = [])
    {
        $out = [];
        foreach (array_keys($this->rows) as $id) {
            $row = $this->view($id);
            foreach ($filter as $key => $expected) {
                $actual = $row[$key] ?? null;
                $match = is_array($expected)
                    ? in_array((string) $actual, array_map('strval', $expected), true)
                    : $actual !== null && (string) $actual === (string) $expected;
                if (!$match) {
                    continue 2;
                }
            }
            $out[] = (object) $row;
        }

        return $out;
    }

    public function findOne(array $filter = [])
    {
        return $this->find($filter)[0] ?? false;
    }

    /** As FeaturesValuesEntity::countProductsByValueId: value_id => {count, value_id}, linked values only. */
    public function countProductsByValueId(array $valuesIds): array
    {
        $this->countCalls[] = $valuesIds;
        $out = [];
        foreach ($this->productValues as $link) {
            if (in_array($link['value_id'], array_map('intval', $valuesIds), true)) {
                $id = $link['value_id'];
                $out[$id] = (object) ['count' => (string) ((int) ($out[$id]->count ?? 0) + 1), 'value_id' => (string) $id];
            }
        }

        return $out;
    }

    public function getProductValuesIds(array $productIds): array
    {
        $ids = array_map('intval', $productIds);
        $rows = [];
        foreach ($this->productValues as $link) {
            if (in_array($link['product_id'], $ids, true)) {
                $rows[] = (object) $link;
            }
        }

        return $rows;
    }

    public function deleteProductValue($productsIds, $valuesIds = null, $featuresIds = null)
    {
        $products = array_map('intval', (array) $productsIds);
        $values = $valuesIds === null ? [] : array_map('intval', (array) $valuesIds);
        $features = empty($featuresIds) ? [] : array_map('intval', (array) $featuresIds);
        foreach ($this->productValues as $index => $link) {
            if (($products !== [] && !in_array($link['product_id'], $products, true))
                || ($values !== [] && !in_array($link['value_id'], $values, true))
                || ($features !== [] && !in_array((int) ($this->rows[$link['value_id']]['feature_id'] ?? 0), $features, true))) {
                continue;
            }
            unset($this->productValues[$index]);
        }
        $this->productValues = array_values($this->productValues);

        return true;
    }

    public function addProductValue($productId, $valueId)
    {
        $this->productValues[] = ['product_id' => (int) $productId, 'value_id' => (int) $valueId];

        return true;
    }

    /** Okay falls back to the main-table value when the current language has no translation. */
    private function view(int $id): array
    {
        $labels = $this->labels[$id] ?? [];
        $value = $labels[($this->language)()] ?? (reset($labels) === false ? null : reset($labels));

        return $this->rows[$id] + ['value' => $value];
    }
}
