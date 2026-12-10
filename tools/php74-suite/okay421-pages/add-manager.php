<?php
// Creates a throwaway admin account in the throwaway database (host's ManagersEntity hashes the password).
use Okay\Core\EntityFactory;
use Okay\Core\Managers;
use Okay\Core\ServiceLocator;
use Okay\Entities\ManagersEntity;

chdir('/var/www/html');
require '/var/www/html/vendor/autoload.php';
$locator = ServiceLocator::getInstance();
$managers = $locator->getService(EntityFactory::class)->get(ManagersEntity::class);
$allPermissions = implode(',', $locator->getService(Managers::class)->getAllPermissions());
$managers->add(['login' => 'pagecheck', 'fio' => 'Page check', 'email' => 'pagecheck@example.invalid',
    'password' => $argv[1], 'permissions' => $allPermissions, 'lang' => 'ru']);
echo "manager added\n";
