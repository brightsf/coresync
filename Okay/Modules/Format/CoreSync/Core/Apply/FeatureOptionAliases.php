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
            $groups[FeatureValueIdentity::normalize($option['value'])][] = $option;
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
    /** Source order, never input order, decides the native-token winner. */
    public static function tokens(array $options, array $excludedIds = [], array $occupied = [], array $preferred = []): array
    {
        usort($options, static function(array $a,array $b):int {
            return strlen($a['external_id']) <=> strlen($b['external_id']) ?: strcmp($a['external_id'],$b['external_id']);
        });
        $identities=[];$tokens=[];
        foreach($options as $option) {
            if(in_array($option['external_id'],$excludedIds,true)) { continue; }
            $identity=FeatureValueIdentity::normalize($option['value']);
            if(!isset($identities[$identity])) {
                // Array keys and values may hold numeric tokens as ints; a token is always a string.
                $token=(string)($preferred[$identity]??FeatureValueTranslit::fromValue($option['value']));
                if (isset($preferred[$identity],$occupied[$token]) && $occupied[$token]!==$identity) {
                    throw new \Okay\Modules\Format\CoreSync\Core\Exceptions\ManifestException('protected feature value token is ambiguous');
                }
                if(isset($occupied[$token]) && $occupied[$token]!==$identity) {
                    $token=FeatureValueIdentity::collisionToken($option['value'],$token);
                }
                if (isset($occupied[$token]) && $occupied[$token] !== $identity) {
                    throw new \Okay\Modules\Format\CoreSync\Core\Exceptions\ManifestException('feature option normalized hash collision');
                }
                $identities[$identity]=$token;$occupied[$token]=$identity;
            }
            $tokens[$option['external_id']]=(string)$identities[$identity];
        }
        return $tokens;
    }

}
