<?php

namespace Okay\Modules\Format\CoreSync\Core\Apply;

/**
 * Читает строки сущности по заранее известному списку id окнами: один запрос на окно вместо запроса
 * на строку. Каждая строка отдаётся один раз, повторное чтение того же id идёт в базу, поэтому
 * запись, сделанная после первого чтения, не может быть заслонена окном.
 */
final class EntityWindowReader
{
    /** @var MapGateway */
    private $map;
    /** @var mixed */
    private $entity;
    /** @var array<int, string> поля, которые хранятся до выдачи (тексты товара в памяти не нужны) */
    private $fields;
    /** @var array<int, array<int, int>> */
    private $windows;
    /** @var array<int, int> id => номер окна */
    private $windowOf = [];
    /** @var array<int, bool> */
    private $loaded = [];
    /** @var array<int, object|false> */
    private $rows = [];

    /**
     * @param mixed $entity Okay Entity или тестовый стаб
     * @param array<int, int> $ids
     * @param array<int, string> $fields
     */
    public function __construct(MapGateway $map, $entity, array $ids, array $fields, int $size = 200)
    {
        $this->map = $map;
        $this->entity = $entity;
        $this->fields = $fields;
        $this->windows = array_chunk(array_values(array_unique($ids)), $size);
        foreach ($this->windows as $number => $window) {
            foreach ($window as $id) {
                $this->windowOf[$id] = $number;
            }
        }
    }

    /** @return object|false строка с запрошенными полями (отсутствующих в базе полей нет) */
    public function take(int $id)
    {
        $number = $this->windowOf[$id] ?? null;
        if (!isset($this->rows[$id]) && $number !== null && !isset($this->loaded[$number])) {
            $this->load($number);
        }
        if (isset($this->rows[$id])) {
            $row = $this->rows[$id];
            unset($this->rows[$id]);

            return $row;
        }
        $rows = $this->map->findEntityRows($this->entity, ['id' => $id]);

        return $rows === [] ? false : $this->project(reset($rows));
    }

    /** Витрина изменилась: ещё не выданные строки перечитываются. */
    public function forget(): void
    {
        $this->rows = [];
        $this->loaded = [];
    }

    private function load(int $number): void
    {
        $found = $this->map->findEntityRowsByIds($this->entity, $this->windows[$number]);
        foreach ($this->windows[$number] as $id) {
            $this->rows[$id] = isset($found[$id]) ? $this->project($found[$id][0]) : false;
        }
        $this->loaded[$number] = true;
    }

    /** @param object $row */
    private function project($row): object
    {
        $projected = new \stdClass();
        foreach ($this->fields as $field) {
            if (property_exists($row, $field)) {
                $projected->$field = $row->$field;
            }
        }

        return $projected;
    }
}
