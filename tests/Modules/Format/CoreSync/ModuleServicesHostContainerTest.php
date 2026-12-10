<?php

namespace Tests\Modules\Format\CoreSync;

use Okay\Core\OkayContainer\Reference\ParameterReference;
use Okay\Core\OkayContainer\Reference\ServiceReference;
use PHPUnit\Framework\TestCase;
use Tests\Modules\Format\CoreSync\Support\HostContainer;

/**
 * Every service of Init/services.php against the real container of the host the suite runs on
 * (core services.php + the module's own): each ServiceReference must be registered and each
 * service must actually be created. Runs on 4.2.1 and 4.5.x hosts alike.
 */
final class ModuleServicesHostContainerTest extends TestCase
{
    protected function tearDown(): void
    {
        HostContainer::restore();
    }

    public function testEveryModuleServiceReferenceIsRegisteredInTheHostContainer(): void
    {
        $this->requireHost();
        $container = HostContainer::install();
        $moduleServices = HostContainer::bindModuleServices($container);

        $unresolved = [];
        foreach ($moduleServices as $id => $definition) {
            foreach ($definition['arguments'] ?? [] as $argument) {
                if ($argument instanceof ServiceReference && !$container->has($argument->getName())) {
                    $unresolved[] = $id . ' <- ' . $argument->getName();
                }
                if ($argument instanceof ParameterReference && !$container->hasParameter($argument->getName())) {
                    $unresolved[] = $id . ' <- parameter ' . $argument->getName();
                }
            }
        }

        self::assertSame([], $unresolved, 'Service not found in host ' . HostContainer::hostVersion());
        self::assertNotEmpty($moduleServices);
    }

    public function testEveryModuleServiceIsActuallyCreatedByTheHostContainer(): void
    {
        $this->requireHost();
        $container = HostContainer::install();
        $ids = array_keys(HostContainer::bindModuleServices($container));
        HostContainer::restore();

        $failed = [];
        foreach ($ids as $id) {
            // A fresh container per service: a failed creation leaves a lock that would blame its dependants.
            try {
                $fresh = HostContainer::install();
                HostContainer::bindModuleServices($fresh);
                self::assertIsObject($fresh->get($id));
            } catch (\Throwable $e) {
                $failed[] = $id . ': ' . get_class($e) . ': ' . $e->getMessage();
            } finally {
                HostContainer::restore();
            }
        }

        self::assertSame([], $failed, 'Services of host ' . HostContainer::hostVersion());
    }

    private function requireHost(): void
    {
        if (HostContainer::hostVersion() === null) {
            $this->markTestSkipped(HostContainer::HOST_SKIP . 'no Okay host sources available');
        }
    }
}
