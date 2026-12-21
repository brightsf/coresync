<?php

declare(strict_types=1);

namespace Tests\Modules\Format\CoreSync\Support;

/** Обёртка над стаб-сущностью: считает чтения (одно чтение = один запрос к базе) и умеет их ронять. */
final class ReadCountingEntity
{
    /** @var object */
    private $entity;
    /** @var array<string, int> method => calls */
    public $reads = [];
    /** @var list<array{0:string, 1:mixed}> */
    public $log = [];
    /** @var callable|null получает (method, filter), исключение прерывает чтение */
    public $onRead;

    public function __construct(object $entity)
    {
        $this->entity = $entity;
    }

    public function __call(string $method, array $arguments)
    {
        if (in_array($method, ['find', 'findOne', 'get', 'getProductValuesIds'], true)) {
            $this->reads[$method] = ($this->reads[$method] ?? 0) + 1;
            $this->log[] = [$method, $arguments[0] ?? []];
            if ($this->onRead !== null) {
                ($this->onRead)($method, $arguments[0] ?? []);
            }
        }

        return $this->entity->$method(...$arguments);
    }

    public function total(): int
    {
        return array_sum($this->reads);
    }

    public function reset(): void
    {
        $this->reads = [];
        $this->log = [];
    }
}
