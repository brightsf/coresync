<?php

namespace Okay\Modules\Format\CoreSync\Core;

use Okay\Core\Modules\Modules;
use Okay\Core\ServiceLocator;

/**
 * Готовность сайта к способности filter_seo 1.0.0 (контракт b2bCRM docs/contracts/satellite/filter-seo/v1,
 * раздел 1). Способность есть, только если на сайте:
 *  - есть класс ExchangeApi канонического Format/SeoFilter;
 *  - модуль Format/SeoFilter установлен и включён;
 *  - apiVersion() равна ожидаемой ({@see EXPECTED_API_VERSION});
 *  - schemaReady() вернул true.
 * Номер версии модуля не проверяется: под одним номером живут разные копии.
 *
 * Одна проверка на всё: describe заявляет способность, ManifestValidator пускает ключ манифеста,
 * FilterSeoApplier получает отсюда же сам API. Любой сбой проверки = способности нет.
 *
 * Класс ExchangeApi в CoreSync не упоминается типом: модуля может не быть на сайте, а его сервис
 * регистрируется только у запущенного модуля. Поэтому API берётся лениво через ServiceLocator.
 */
class FilterSeoCapability
{
    const API_CLASS = 'Okay\\Modules\\Format\\SeoFilter\\Exchange\\ExchangeApi';
    const EXPECTED_API_VERSION = 1;
    const MODULE_VENDOR = 'Format';
    const MODULE_NAME = 'SeoFilter';

    /** @var callable():bool */
    private $moduleEnabled;
    /** @var callable():object */
    private $apiResolver;
    /** @var callable(string):bool */
    private $classExists;

    /**
     * @param callable():bool|null $moduleEnabled модуль установлен и включён (по умолчанию Modules::isActiveModule)
     * @param callable():object|null $apiResolver сам ExchangeApi (по умолчанию сервис из ServiceLocator)
     * @param callable(string):bool|null $classExists шов для тестов (по умолчанию class_exists)
     */
    public function __construct(
        ?callable $moduleEnabled = null,
        ?callable $apiResolver = null,
        ?callable $classExists = null
    ) {
        $this->moduleEnabled = $moduleEnabled ?? static function (): bool {
            /** @var Modules $modules */
            $modules = ServiceLocator::getInstance()->getService(Modules::class);

            return (bool) $modules->isActiveModule(self::MODULE_VENDOR, self::MODULE_NAME);
        };
        $this->apiResolver = $apiResolver ?? static function () {
            return ServiceLocator::getInstance()->getService(self::API_CLASS);
        };
        $this->classExists = $classExists ?? static function (string $class): bool {
            return class_exists($class);
        };
    }

    /** Способность заявляется: все четыре условия выполнены. */
    public function declared(): bool
    {
        return $this->api() !== null;
    }

    /**
     * ExchangeApi, если сайт готов, иначе null. Исключения проверки не выходят наружу.
     *
     * @return object|null
     */
    public function api()
    {
        try {
            if (!($this->classExists)(self::API_CLASS)) {
                return null;
            }
            if (!($this->moduleEnabled)()) {
                return null;
            }
            $api = ($this->apiResolver)();
            if (!is_object($api) || !method_exists($api, 'apiVersion') || !method_exists($api, 'schemaReady')) {
                return null;
            }
            if ($api->apiVersion() !== self::EXPECTED_API_VERSION || $api->schemaReady() !== true) {
                return null;
            }

            return $api;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** @return array{version:string} значение capabilities.filter_seo */
    public static function value(): array
    {
        return ['version' => Contract::FILTER_SEO_VERSION];
    }
}
