<?php

namespace Webrek\MongoPermission\Support;

use Webrek\MongoPermission\Exceptions\RoleHierarchyCycle;
use Webrek\MongoPermission\Exceptions\RoleHierarchyTooDeep;

final class RoleGraph
{
    /** @param array<string, array<string>> $edges */
    public static function validate(array $edges, string $changed, int $maxDepth, string $name, string $parentName): void
    {
        $affected = [$changed => true];
        do {
            $expanded = false;
            foreach ($edges as $id => $parents) {
                if (! isset($affected[$id]) && array_intersect($parents, array_keys($affected))) {
                    $affected[$id] = true;
                    $expanded = true;
                }
            }
        } while ($expanded);

        $depths = [];
        $visiting = [];
        $walk = function (string $id) use (&$walk, &$visiting, &$depths, $edges, $name, $parentName): int {
            if (isset($visiting[$id])) {
                throw RoleHierarchyCycle::detected($name, $parentName);
            }
            if (isset($depths[$id])) {
                return $depths[$id];
            }
            $visiting[$id] = true;
            $depth = 0;
            foreach ($edges[$id] ?? [] as $parent) {
                $depth = max($depth, 1 + $walk($parent));
            }
            unset($visiting[$id]);

            return $depths[$id] = $depth;
        };
        foreach (array_keys($affected) as $id) {
            if ($walk((string) $id) > $maxDepth) {
                throw RoleHierarchyTooDeep::exceeded($name, $maxDepth);
            }
        }
    }
}
