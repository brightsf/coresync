<?php

namespace Okay\Modules\Format\CoreSync\Core\Apply;

final class FeatureOptionAliases
{
    /** Only collisions are returned, preserving the old path for unrelated options. */
    public static function canonicalRecords(array $options, array $excludedIds = []): array
    {
        usort($options, static function (array $a, array $b): int {
            return strlen($a['external_id']) <=> strlen($b['external_id'])
                ?: strcmp($a['external_id'], $b['external_id']);
        });
        $groups = [];
        foreach ($options as $option) {
            if (in_array($option['external_id'], $excludedIds, true)) { continue; }
            $groups[FeatureValueTranslit::fromValue($option['value'])][] = $option;
        }
        $canonical = [];
        foreach ($groups as $group) {
            if (count($group) < 2) { continue; }
            foreach ($group as $option) {
                $canonical[$option['external_id']] = $group[0];
            }
        }
        return $canonical;
    }
}
