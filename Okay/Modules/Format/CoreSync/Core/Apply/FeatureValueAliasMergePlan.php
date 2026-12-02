<?php
namespace Okay\Modules\Format\CoreSync\Core\Apply;

use Okay\Modules\Format\CoreSync\Core\Contract;

/** Existing-row repair only; fixed/split targets were excluded by the source alias resolver. */
final class FeatureValueAliasMergePlan
{
    public static function build(array $aliases, callable $localId, array $allowedLabels = []): array
    {
        $members = [];
        foreach ($aliases as $key => $canonical) { $members[$canonical][] = $key; }
        ksort($members, SORT_STRING);
        $result = [];
        foreach ($members as $keys) {
            usort($keys, static function(string $a,string $b): int {
                $left = explode(':',$a,2)[1]; $right = explode(':',$b,2)[1];
                return strlen($left) <=> strlen($right) ?: strcmp($left,$right);
            });
            $feature = $localId(Contract::ENTITY_FEATURE, explode(':',$keys[0],2)[0]);
            if ($feature === null || $feature < 1) { continue; }
            $ids = [];
            foreach ($keys as $key) {
                $id = $localId(Contract::ENTITY_FEATURE_VALUE,$key);
                if ($id !== null && $id > 0) { $ids[$id] = $id; }
            }
            if (count($ids) < 2) { continue; }
            $keep = array_shift($ids);
            $drops = array_values($ids); sort($drops, SORT_NUMERIC);
            $group = ['feature_id'=>$feature,'keep_id'=>$keep,'drop_ids'=>$drops,'owner_keys'=>$keys];
            $labels = [];
            foreach ($keys as $key) { foreach ($allowedLabels[$key] ?? [] as $label) { $labels[$label] = true; } }
            if ($labels !== []) { $group['allowed_normalized_values'] = array_keys($labels); }
            $result[] = $group;
        }
        return $result;
    }
}
