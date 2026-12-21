<?php

namespace Webrek\MongoPermission\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Webrek\MongoPermission\Exceptions\RoleHierarchyTooDeep;
use Webrek\MongoPermission\Support\RoleGraph;

class RoleGraphBehaviorRegressionTest extends TestCase
{
    public function test_descendant_depth_is_checked_when_edges_arrive_in_reverse_order(): void
    {
        $this->expectException(RoleHierarchyTooDeep::class);

        RoleGraph::validate([
            'grandchild' => ['child'],
            'child' => ['changed'],
            'changed' => ['parent'],
            'parent' => [],
        ], 'changed', 2, 'changed', 'parent');
    }

    public function test_an_unrelated_legacy_cycle_does_not_block_a_valid_component(): void
    {
        RoleGraph::validate([
            'unrelated-a' => ['unrelated-b'],
            'unrelated-b' => ['unrelated-a'],
            'changed' => ['parent'],
            'parent' => [],
        ], 'changed', 1, 'changed', 'parent');

        $this->addToAssertionCount(1);
    }
}
