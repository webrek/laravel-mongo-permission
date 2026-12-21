<?php

namespace Webrek\MongoPermission\Tests\Feature;

use Illuminate\Support\Facades\Event;
use MongoDB\BSON\ObjectId;
use MongoDB\Laravel\Eloquent\Builder;
use PHPUnit\Framework\Attributes\DataProvider;
use Webrek\MongoPermission\Events\PermissionAttached;
use Webrek\MongoPermission\Events\PermissionDetached;
use Webrek\MongoPermission\Events\RoleParentChanged;
use Webrek\MongoPermission\Models\Permission;
use Webrek\MongoPermission\Models\Role;
use Webrek\MongoPermission\PermissionRegistrar;
use Webrek\MongoPermission\Tests\TestCase;

class RoleAccessStorageRegressionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        app(PermissionRegistrar::class)->setTeamId('a');
        InterleavedAccessRole::$afterSnapshot = null;
    }

    protected function tearDown(): void
    {
        InterleavedAccessRole::$afterSnapshot = null;
        parent::tearDown();
    }

    public function test_atomic_replacement_emits_only_actual_deltas_and_updates_returned_state(): void
    {
        $old = Permission::create(['name' => 'old']);
        $keep = Permission::create(['name' => 'keep']);
        $new = Permission::create(['name' => 'new']);
        $oldParent = Role::create(['name' => 'old-parent']);
        $keepParent = Role::create(['name' => 'keep-parent']);
        $newParent = Role::create(['name' => 'new-parent']);
        $role = Role::create([
            'name' => 'child',
            'permission_ids' => [(string) $old->getKey(), (string) $keep->getKey()],
            'parent_role_ids' => [(string) $oldParent->getKey(), (string) $keepParent->getKey()],
        ]);
        Event::fake([PermissionAttached::class, PermissionDetached::class, RoleParentChanged::class]);
        $version = app(PermissionRegistrar::class)->cacheVersion();

        $role->syncAccess([$keep, $new], [$keepParent, $newParent], ['name' => 'renamed']);

        $this->assertSame('renamed', $role->fresh()->name);
        $this->assertSame([(string) $keep->getKey(), (string) $new->getKey()], $role->fresh()->permission_ids);
        $this->assertSame([(string) $keepParent->getKey(), (string) $newParent->getKey()], $role->fresh()->parent_role_ids);
        $this->assertFalse($role->isDirty());
        $this->assertGreaterThan($version, app(PermissionRegistrar::class)->cacheVersion());
        Event::assertDispatchedTimes(PermissionAttached::class, 1);
        Event::assertDispatchedTimes(PermissionDetached::class, 1);
        Event::assertDispatchedTimes(RoleParentChanged::class, 2);
        Event::assertDispatched(PermissionAttached::class, fn ($event) => (string) $event->permission->getKey() === (string) $new->getKey() && $event->teamId === 'a' && $event->guard === 'web');
        Event::assertDispatched(PermissionDetached::class, fn ($event) => (string) $event->permission->getKey() === (string) $old->getKey());
        Event::assertDispatched(RoleParentChanged::class, fn ($event) => (string) $event->parent->getKey() === (string) $newParent->getKey() && $event->action === 'attached');
        Event::assertDispatched(RoleParentChanged::class, fn ($event) => (string) $event->parent->getKey() === (string) $oldParent->getKey() && $event->action === 'detached');

        Event::fake([PermissionAttached::class, PermissionDetached::class, RoleParentChanged::class]);
        $role->syncAccess([$keep, $new], [$keepParent, $newParent], ['name' => 'renamed']);
        Event::assertNothingDispatched();
    }

    public function test_duplicate_parents_are_persisted_as_a_dense_list(): void
    {
        $one = Role::create(['name' => 'one']);
        $two = Role::create(['name' => 'two']);
        $role = Role::create(['name' => 'child']);

        $role->syncAccess([], [$one, $one, $two]);

        $this->assertSame([(string) $one->getKey(), (string) $two->getKey()], $role->fresh()->parent_role_ids);
        $this->assertSame($role->fresh()->parent_role_ids, $role->parent_role_ids);
    }

    public static function concurrentFields(): array
    {
        return [
            'permission array' => ['permission_ids', false],
            'parent array' => ['parent_role_ids', false],
            'absent permission array' => ['permission_ids', true],
            'absent parent array' => ['parent_role_ids', true],
        ];
    }

    #[DataProvider('concurrentFields')]
    public function test_interleaved_storage_change_is_reloaded_before_emitting_the_detachment(string $field, bool $legacy): void
    {
        $permission = Permission::create(['name' => 'concurrent-permission']);
        $parent = Role::create(['name' => 'concurrent-parent']);
        $role = InterleavedAccessRole::create(['name' => 'child', 'permission_ids' => [], 'parent_role_ids' => []]);
        if ($legacy) {
            $role->getConnection()->getMongoDB()->selectCollection($role->getTable())->updateOne(
                ['_id' => new ObjectId((string) $role->getKey())],
                ['$unset' => ['permission_ids' => '', 'parent_role_ids' => '']],
            );
            $role = $role->fresh();
            $this->assertArrayNotHasKey($field, $role->getAttributes());
        }
        $concurrentId = (string) ($field === 'permission_ids' ? $permission->getKey() : $parent->getKey());
        InterleavedAccessRole::$afterSnapshot = static function () use ($role, $field, $concurrentId): void {
            Role::query()->whereKey($role->getKey())->update([$field => [$concurrentId]]);
        };
        Event::fake([PermissionAttached::class, PermissionDetached::class, RoleParentChanged::class]);

        $role->syncAccess([], [], ['name' => 'renamed']);

        $this->assertSame([], $role->fresh()->permission_ids);
        $this->assertSame([], $role->fresh()->parent_role_ids);
        $this->assertSame('renamed', $role->fresh()->name);
        if ($field === 'permission_ids') {
            Event::assertDispatchedTimes(PermissionDetached::class, 1);
            Event::assertDispatched(PermissionDetached::class, fn ($event) => (string) $event->permission->getKey() === $concurrentId);
            Event::assertNotDispatched(RoleParentChanged::class);
        } else {
            Event::assertDispatchedTimes(RoleParentChanged::class, 1);
            Event::assertDispatched(RoleParentChanged::class, fn ($event) => (string) $event->parent->getKey() === $concurrentId && $event->action === 'detached');
            Event::assertNotDispatched(PermissionDetached::class);
        }
        Event::assertNotDispatched(PermissionAttached::class);
    }
}

/** Real Mongo builder with an explicit competing write after the fresh read. */
class InterleavedAccessRole extends Role
{
    public static mixed $afterSnapshot = null;

    public function newEloquentBuilder($query)
    {
        return new class($query) extends Builder
        {
            public function findOrFail($id, $columns = ['*'])
            {
                $result = parent::findOrFail($id, $columns);
                if (InterleavedAccessRole::$afterSnapshot !== null) {
                    $interleave = InterleavedAccessRole::$afterSnapshot;
                    InterleavedAccessRole::$afterSnapshot = null;
                    $interleave();
                }

                return $result;
            }
        };
    }
}
