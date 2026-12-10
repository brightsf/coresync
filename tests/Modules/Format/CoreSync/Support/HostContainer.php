<?php

namespace Tests\Modules\Format\CoreSync\Support;

use Okay\Core\Config;
use Okay\Core\Database;
use Okay\Core\OkayContainer\OkayContainer;
use Okay\Core\ServiceLocator;
use Psr\Log\LoggerInterface;
use Monolog\Handler\NullHandler;
use Monolog\Logger;

/**
 * The real service container of the Okay host (core services.php + parameters.php + the module's
 * Init/services.php), assembled without a database server: only the leaf infrastructure is replaced
 * (logger, Config file, Database, Design). The service graph, EntityFactory and Okay entities are the host's.
 * Mocking entities here is exactly what hid the 1.11.0 defect on Okay 4.2.1.
 */
final class HostContainer
{
    /** Prefix of the PHPUnit skip message that report.php counts as a documented host skip. */
    public const HOST_SKIP = 'CORESYNC-HOST-SKIP: ';

    private static $saved = [];
    private static $iniFile;
    private static $server;
    private static $sessionWasSet;

    public static function hostRoot(): string
    {
        return rtrim((string) (getenv('CORESYNC_OKAY_ROOT') ?: '/host'), '/');
    }

    /** Okay version of the host project, read from its Config class without loading any config file. */
    public static function hostVersion(): ?string
    {
        $file = self::hostRoot() . '/Okay/Core/Config.php';
        if (!is_file($file) || !class_exists(Config::class)) {
            return null;
        }
        $version = (new \ReflectionClass(Config::class))->getDefaultProperties()['version'] ?? null;

        return is_string($version) ? $version : null;
    }

    public static function modulePath(): string
    {
        return dirname(__DIR__, 5) . '/Okay/Modules/Format/CoreSync';
    }

    /**
     * Installs the container as the process-wide singleton (entities reach it through ServiceLocator)
     * and returns it. Call restore() in tearDown.
     */
    public static function install(): OkayContainer
    {
        $root = self::hostRoot();
        // Other tests of the process may have defined the host constants already.
        if (!defined('RESPONSE_HTML')) {
            require_once $root . '/Okay/Core/config/constants.php';
        }
        require_once $root . '/Okay/Core/config/functions.php';
        $services = include $root . '/Okay/Core/config/services.php';
        $parameters = include $root . '/Okay/Core/config/parameters.php';

        // Okay 4.5.x services read the request host while they are created.
        self::$server = $_SERVER;
        self::$sessionWasSet = isset($_SESSION);
        // request_timeout in the future: Okay 4.5.x would otherwise call its marketplace over HTTP.
        $_SESSION = ($_SESSION ?? []) + ['request_timeout_try_cnt' => 99, 'request_timeout' => PHP_INT_MAX];
        $_SERVER += ['HTTP_HOST' => 'localhost', 'SERVER_NAME' => 'localhost', 'REQUEST_URI' => '/', 'REQUEST_SCHEME' => 'http'];

        self::$iniFile = tempnam(sys_get_temp_dir(), 'coresync-host-config');
        file_put_contents(self::$iniFile, "db_driver = mysql\ndb_prefix = ok_\n");
        $services[Config::class] = [
            'class' => Config::class,
            'arguments' => [self::$iniFile, self::$iniFile . '.local'],
        ];
        $services[LoggerInterface::class] = ['class' => Logger::class, 'arguments' => ['coresync-host-test', [new NullHandler()]]];
        $services[Database::class] = ['class' => FakeHostDatabase::class, 'arguments' => []];
        $services[\Okay\Core\Design::class] = ['class' => FakeHostDesign::class, 'arguments' => []];
        // ExtendedPdo is lazy: this dsn is never connected, FakeHostDatabase answers instead.
        $parameters['db'] = ['driver' => 'mysql', 'dsn' => 'sqlite::memory:', 'user' => '', 'password' => '', 'prefix' => 'ok_'];

        self::$saved = [
            'container' => self::staticProperty(OkayContainer::class, 'instance'),
            'locator' => self::staticProperty(ServiceLocator::class, 'instance'),
            'entities' => self::staticProperty(\Okay\Core\EntityFactory::class, 'objects'),
        ];
        self::setStatic(OkayContainer::class, 'instance', null);
        $container = OkayContainer::getInstance($services, $parameters);

        $locator = (new \ReflectionClass(ServiceLocator::class))->newInstanceWithoutConstructor();
        $di = new \ReflectionProperty(ServiceLocator::class, 'DI');
        $di->setAccessible(true);
        $di->setValue($locator, $container);
        self::setStatic(ServiceLocator::class, 'instance', $locator);
        self::setStatic(\Okay\Core\EntityFactory::class, 'objects', []);

        return $container;
    }

    /** Adds the module's own services on top of the host's, like Modules::startModule() does. */
    public static function bindModuleServices(OkayContainer $container): array
    {
        $moduleServices = include self::modulePath() . '/Init/services.php';
        $container->bindServices($moduleServices);

        return $moduleServices;
    }

    public static function restore(): void
    {
        if (self::$saved !== []) {
            self::setStatic(OkayContainer::class, 'instance', self::$saved['container']);
            self::setStatic(ServiceLocator::class, 'instance', self::$saved['locator']);
            self::setStatic(\Okay\Core\EntityFactory::class, 'objects', self::$saved['entities']);
            self::$saved = [];
        }
        if (self::$server !== null) {
            $_SERVER = self::$server;
            if (!self::$sessionWasSet) {
                unset($_SESSION);
            }
            self::$server = null;
        }
        if (self::$iniFile !== null) {
            @unlink(self::$iniFile);
            self::$iniFile = null;
        }
    }

    private static function staticProperty(string $class, string $name)
    {
        $property = new \ReflectionProperty($class, $name);
        $property->setAccessible(true);

        return $property->getValue();
    }

    private static function setStatic(string $class, string $name, $value): void
    {
        $property = new \ReflectionProperty($class, $name);
        $property->setAccessible(true);
        $property->setValue(null, $value);
    }
}
