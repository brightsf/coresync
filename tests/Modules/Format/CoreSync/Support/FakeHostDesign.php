<?php

namespace Tests\Modules\Format\CoreSync\Support;

use Okay\Core\Design;

/**
 * Design stand-in for the real host container: the real one creates Smarty compile directories,
 * which a read-only host mount of the suite does not allow. Keeps assigned variables only.
 */
final class FakeHostDesign extends Design
{
    private $vars = [];

    public function __construct()
    {
        // no Smarty, no compile directories
    }

    public function assign($var, $value, $dynamicJs = false)
    {
        $this->vars[$var] = $value;
    }

    public function getVar($name)
    {
        return $this->vars[$name] ?? null;
    }
}
