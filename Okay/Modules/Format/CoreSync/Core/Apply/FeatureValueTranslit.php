<?php

namespace Okay\Modules\Format\CoreSync\Core\Apply;

use Okay\Core\Translit;

/** Stable dictionary URL token for Okay's 255-byte translit columns and filter grammar. */
final class FeatureValueTranslit
{
    public static function fromValue(string $value): string
    {
        $translit = Translit::translitAlpha($value);
        if ($translit !== '' && strlen($translit) <= 255) {
            return $translit;
        }

        return substr($translit, 0, 222) . 'h' . substr(hash('sha256', $value), 0, 32);
    }
}
