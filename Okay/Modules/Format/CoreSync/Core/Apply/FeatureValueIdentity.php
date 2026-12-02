<?php
namespace Okay\Modules\Format\CoreSync\Core\Apply;

/** Text identity, independent of lossy native URL transliteration and optional intl. */
final class FeatureValueIdentity
{
    public static function normalize(string $value): string
    {
        return mb_strtolower(trim((string) preg_replace('/[\p{Z}\s]+/u', ' ', $value), ' '), 'UTF-8');
    }

    public static function collisionToken(string $value, ?string $base = null): string
    {
        return substr($base ?? FeatureValueTranslit::fromValue($value), 0, 222)
            . 'h' . substr(hash('sha256', self::normalize($value)), 0, 32);
    }
}
