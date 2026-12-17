<?php

namespace Okay\Modules\Format\CoreSync\Init;

use Okay\Core\Design;
use Okay\Core\OkayContainer\Reference\ServiceReference as SR;
use Okay\Modules\Format\CoreSync\Core\StaffBlock;
use Okay\Modules\Format\CoreSync\Plugins\AssignStaffBlock;

return [
    AssignStaffBlock::class => [
        'class' => AssignStaffBlock::class,
        'arguments' => [
            new SR(Design::class),
            new SR(StaffBlock::class),
        ],
    ],
];
