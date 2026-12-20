<?php

namespace Webrek\MongoPermission\Tests\Feature;

use Webrek\MongoPermission\Exceptions\RoleHierarchyCycle;
use Webrek\MongoPermission\Models\Permission;
use Webrek\MongoPermission\Models\Role;
use Webrek\MongoPermission\Tests\TestCase;

class AtomicRoleAccessTest extends TestCase
{
    public function test_invalid_hierarchy_does_not_partially_change_permissions_or_name(): void
    {
        $old = Permission::create(['name' => 'old']);
        $new = Permission::create(['name' => 'new']);
        $role = Role::create(['name' => 'role']);
        $child = Role::create(['name' => 'child']);
        $role->givePermissionTo($old);
        $child->inheritsFrom($role);

        try {
            $role->syncAccess([$new], [$child], ['name' => 'changed']);
            $this->fail('The proposed graph contains a cycle.');
        } catch (RoleHierarchyCycle) {
            $fresh = $role->fresh();
            $this->assertSame('role', $fresh->name);
            $this->assertSame([(string) $old->getKey()], $fresh->permission_ids);
            $this->assertSame([], $fresh->parent_role_ids ?? []);
        }
    }

    public function test_new_role_and_both_access_arrays_are_saved_together(): void
    {
        $permission = Permission::create(['name' => 'read']);
        $parent = Role::create(['name' => 'parent']);
        $role = new Role(['name' => 'child', 'guard_name' => 'web', 'team_id' => null]);
        $role->syncAccess([$permission], [$parent]);
        $fresh = $role->fresh();
        $this->assertSame([(string) $permission->getKey()], $fresh->permission_ids);
        $this->assertSame([(string) $parent->getKey()], $fresh->parent_role_ids);
        $fresh->syncAccess([], []);
        $this->assertSame([], $fresh->fresh()->permission_ids);
        $this->assertSame([], $fresh->fresh()->parent_role_ids);
    }
}
