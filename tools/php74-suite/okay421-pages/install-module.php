<?php
// Installs the modules named in argv (Format/CoreSync, and what the host's patched ProductAdmin needs) with the host's own Installer, like "Install" in the Okay admin.
use Okay\Core\Modules\Installer;
use Okay\Core\ServiceLocator;

chdir('/var/www/html');
require '/var/www/html/vendor/autoload.php';
$locator = ServiceLocator::getInstance();
foreach (array_slice($argv, 1) as $module) {
    $locator->getService(Installer::class)->install($module);
    echo "installed $module\n";
}

