<?php

// Загрузчик сьюта SeoFilter (хост OkayCMS 4.5.2 + канонический модуль поверх) плюс CoreSync и его
// тесты из /cs. Канонический CoreSync выигрывает у копии хоста, если она там есть.
$loader = require '/suite/tools/suite/bootstrap.php';
$loader->addPsr4('Okay\\Modules\\Format\\CoreSync\\', '/cs/module', true);
$loader->addPsr4('Tests\\Modules\\Format\\CoreSync\\', '/cs/tests/Modules/Format/CoreSync', true);

return $loader;
