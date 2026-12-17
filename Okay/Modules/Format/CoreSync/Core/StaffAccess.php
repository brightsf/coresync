<?php

declare(strict_types=1);

namespace Okay\Modules\Format\CoreSync\Core;

use Okay\Core\EntityFactory;
use Okay\Core\Managers;
use Okay\Entities\ManagersEntity;

/**
 * Who may see purchase prices and MRC on the storefront. The session only names a manager; the right
 * is decided from the manager row on every request: the manager must still exist and Managers::access()
 * must grant "products". ManagersEntity::get() reads the permissions field the way the admin does:
 * NULL means every right, an empty string means none.
 */
final class StaffAccess
{
    public const PERMISSION = 'products';

    private $entityFactory;
    private $managers;

    public function __construct(EntityFactory $entityFactory, Managers $managers)
    {
        $this->entityFactory = $entityFactory;
        $this->managers = $managers;
    }

    /** @param mixed $sessionAdmin $_SESSION['admin'], the login stored by the admin sign-in */
    public function allows($sessionAdmin): bool
    {
        // A login only: an integer would be read by the entity as a manager ID.
        if (!is_string($sessionAdmin) || $sessionAdmin === '') {
            return false;
        }
        /** @var ManagersEntity $entity */
        $entity = $this->entityFactory->get(ManagersEntity::class);
        $manager = $entity->get($sessionAdmin);

        return is_object($manager) && ($manager->login ?? null) === $sessionAdmin
            && $this->managers->access(self::PERMISSION, $manager);
    }
}
