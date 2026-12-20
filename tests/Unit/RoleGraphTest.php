<?php

namespace Webrek\MongoPermission\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Webrek\MongoPermission\Exceptions\RoleHierarchyCycle;
use Webrek\MongoPermission\Exceptions\RoleHierarchyTooDeep;
use Webrek\MongoPermission\Support\RoleGraph;

class RoleGraphTest extends TestCase
{
    public function test_replacing_parents_can_remove_a_cycle(): void
    {
        RoleGraph::validate(['a' => [], 'b' => ['a']], 'a', 1, 'a', 'b');
        $this->addToAssertionCount(1);
    }

    public function test_a_proposed_cycle_is_rejected_before_writing(): void
    {
        $this->expectException(RoleHierarchyCycle::class);
        RoleGraph::validate(['a' => ['b'], 'b' => ['a']], 'a', 5, 'a', 'b');
    }

    public function test_depth_is_checked_for_descendants_of_the_changed_role(): void
    {
        $this->expectException(RoleHierarchyTooDeep::class);
        RoleGraph::validate(['a' => ['b'], 'b' => [], 'child' => ['a']], 'a', 1, 'a', 'b');
    }
}
