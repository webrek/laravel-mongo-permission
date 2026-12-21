<?php

namespace Webrek\MongoPermission\Tests\Unit;

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Event;
use MongoDB\BSON\ObjectId;
use Orchestra\Testbench\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Webrek\MongoPermission\Events\PermissionAttached;
use Webrek\MongoPermission\Events\PermissionDetached;
use Webrek\MongoPermission\Events\RoleParentChanged;
use Webrek\MongoPermission\Exceptions\GuardDoesNotMatch;
use Webrek\MongoPermission\Exceptions\RoleHierarchyTooDeep;
use Webrek\MongoPermission\Exceptions\TeamDoesNotMatch;
use Webrek\MongoPermission\Models\Permission;
use Webrek\MongoPermission\Models\Role;
use Webrek\MongoPermission\PermissionRegistrar;

/**
 * Runs the real domain method with a deterministic document-store fixture.
 * Mongo integration counterparts verify query semantics against the database.
 * Interleavings here are explicit; they do not depend on process timing.
 */
class RoleAccessBehaviorRegressionTest extends TestCase
{
    private array $events = [];

    protected function defineEnvironment($app): void
    {
        $app['config']->set('cache.default', 'array');
        $app['config']->set('permission', [
            'teams' => true,
            'default_guard' => 'web',
            'models' => ['role' => AccessRoleDocument::class, 'permission' => AccessPermissionDocument::class],
            'cache' => ['key' => 'role-access-behavior', 'store' => 'default'],
        ]);
        $app->instance(PermissionRegistrar::class, (new PermissionRegistrar)->setTeamId('a'));
    }

    protected function setUp(): void
    {
        parent::setUp();
        AccessRoleDocument::resetDocuments();
        AccessPermissionDocument::resetDocuments();
        Event::listen([PermissionAttached::class, PermissionDetached::class, RoleParentChanged::class], function (object $event): void {
            $this->events[] = $event;
        });
    }

    public function test_new_role_resolves_defaults_before_validating_selections(): void
    {
        $permission = AccessPermissionDocument::seed('read', ['name' => 'read', 'guard_name' => 'web', 'team_id' => 'a']);
        $parent = $this->role('parent');
        $role = new AccessRoleDocument(['name' => 'new']);

        $returned = $role->syncAccess([$permission], [$parent]);

        $this->assertSame($role, $returned);
        $this->assertSame('web', $role->guard_name);
        $this->assertSame('a', $role->team_id);
        $this->assertNotNull($role->getKey());
        $this->assertSame(['read'], AccessRoleDocument::$documents[(string) $role->getKey()]['permission_ids']);
        $this->assertSame(['parent'], AccessRoleDocument::$documents[(string) $role->getKey()]['parent_role_ids']);
        $this->assertSame(['parent:attached:parent', 'permission:attached:read:a:web'], $this->eventNames());
    }

    public function test_explicit_new_role_scope_is_not_replaced_by_current_defaults(): void
    {
        $permission = AccessPermissionDocument::seed('api-read', ['name' => 'api-read', 'guard_name' => 'api', 'team_id' => 'b']);
        $parent = $this->role('api-parent', ['guard_name' => 'api', 'team_id' => 'b']);
        $role = new AccessRoleDocument(['name' => 'new', 'guard_name' => 'api', 'team_id' => 'b']);

        $role->syncAccess([$permission], [$parent]);

        $this->assertSame('api', $role->guard_name);
        $this->assertSame('b', $role->team_id);
        $this->assertSame(['parent:attached:api-parent', 'permission:attached:api-read:b:api'], $this->eventNames());
    }

    public static function foreignParentScopes(): array
    {
        return [
            'guard' => [['guard_name' => 'api'], GuardDoesNotMatch::class],
            'team' => [['team_id' => 'b'], TeamDoesNotMatch::class],
        ];
    }

    #[DataProvider('foreignParentScopes')]
    public function test_parent_scope_is_validated_before_any_part_of_an_edit(array $scope, string $exception): void
    {
        $role = $this->role('child');
        $parent = $this->role('foreign', $scope);
        $before = AccessRoleDocument::$documents;
        try {
            $role->syncAccess([], [$parent], ['name' => 'changed']);
            $this->fail('A foreign parent must be rejected.');
        } catch (GuardDoesNotMatch|TeamDoesNotMatch $error) {
            $this->assertInstanceOf($exception, $error);
            $this->assertSame($before, AccessRoleDocument::$documents);
            $this->assertSame([], $this->events);
        }
    }

    public function test_duplicate_parents_are_stored_as_a_dense_unique_list(): void
    {
        $role = $this->role('child');
        $one = $this->role('one');
        $two = $this->role('two');

        $role->syncAccess([], [$one, $one, $two]);

        $this->assertSame(['one', 'two'], $role->parent_role_ids);
        $this->assertSame(['one', 'two'], AccessRoleDocument::$documents['child']['parent_role_ids']);
        $this->assertSame(['parent:attached:one', 'parent:attached:two'], $this->eventNames());
    }

    public function test_replacement_emits_only_actual_deltas_and_keeps_the_returned_model_clean(): void
    {
        foreach (['old', 'keep', 'new'] as $id) {
            AccessPermissionDocument::seed($id, ['name' => $id, 'guard_name' => 'web', 'team_id' => 'a']);
            $this->role('parent-'.$id);
        }
        $role = $this->role('child', ['permission_ids' => ['old', 'keep'], 'parent_role_ids' => ['parent-old', 'parent-keep']]);
        $registrar = app(PermissionRegistrar::class);
        $version = $registrar->cacheVersion();

        $result = $role->syncAccess(
            [AccessPermissionDocument::stored('keep'), AccessPermissionDocument::stored('new')],
            [AccessRoleDocument::stored('parent-keep'), AccessRoleDocument::stored('parent-new')],
            ['name' => 'renamed'],
        );

        $this->assertSame($role, $result);
        $this->assertSame('renamed', $role->name);
        $this->assertSame(['keep', 'new'], $role->permission_ids);
        $this->assertSame(['parent-keep', 'parent-new'], $role->parent_role_ids);
        $this->assertFalse($role->isDirty(), 'A successful edit must not leave stale original access arrays on the returned model.');
        $this->assertGreaterThan($version, $registrar->cacheVersion(), 'Warm permission readers must observe an access replacement.');
        $this->assertSame([
            'parent:attached:parent-new', 'parent:detached:parent-old',
            'permission:attached:new:a:web', 'permission:detached:old:a:web',
        ], $this->eventNames());
    }

    public function test_name_only_edit_and_identical_repeat_succeed_without_false_access_events(): void
    {
        $role = $this->role('child');
        $role->syncAccess([], [], ['name' => 'renamed']);
        $this->assertSame('renamed', AccessRoleDocument::$documents['child']['name']);
        $role->syncAccess([], [], ['name' => 'renamed']);
        $role->syncAccess([], []);
        $this->assertSame('renamed', $role->name);
        $this->assertFalse($role->isDirty());
        $this->assertSame([], $this->events);
    }

    public static function freshScopeChanges(): array
    {
        return ['guard only' => ['guard_name', 'api'], 'team only' => ['team_id', 'b']];
    }

    #[DataProvider('freshScopeChanges')]
    public function test_edit_rejects_either_component_of_a_changed_persisted_scope(string $field, string $value): void
    {
        $role = $this->role('child');
        AccessRoleDocument::$documents['child'][$field] = $value;
        try {
            $role->syncAccess([], [], ['name' => 'unauthorized-scope-edit']);
            $this->fail('A stale scope must not authorize an update.');
        } catch (\RuntimeException $error) {
            $this->assertStringContainsString('scope changed', $error->getMessage());
            $this->assertSame('child', AccessRoleDocument::$documents['child']['name']);
            $this->assertSame($value, AccessRoleDocument::$documents['child'][$field]);
            $this->assertSame([], $this->events);
        }
    }

    public static function concurrentArrayChanges(): array
    {
        return [
            'existing permissions' => ['permission_ids', false],
            'existing parents' => ['parent_role_ids', false],
            'legacy absent permissions' => ['permission_ids', true],
            'legacy absent parents' => ['parent_role_ids', true],
        ];
    }

    #[DataProvider('concurrentArrayChanges')]
    public function test_retry_uses_the_committed_previous_grants_for_delta_events(string $field, bool $legacy): void
    {
        foreach (['old', 'concurrent', 'new'] as $id) {
            AccessPermissionDocument::seed($id, ['name' => $id, 'guard_name' => 'web', 'team_id' => 'a']);
            $this->role('parent-'.$id);
        }
        $role = $this->role('child', $legacy ? [] : ['permission_ids' => ['old'], 'parent_role_ids' => ['parent-old']]);
        if ($legacy) {
            unset(AccessRoleDocument::$documents['child']['permission_ids'], AccessRoleDocument::$documents['child']['parent_role_ids']);
            $role = AccessRoleDocument::stored('child');
        }
        AccessRoleDocument::$beforeUpdate = static function () use ($field): void {
            AccessRoleDocument::$documents['child'][$field][] = $field === 'permission_ids' ? 'concurrent' : 'parent-concurrent';
        };

        $role->syncAccess([AccessPermissionDocument::stored('new')], [AccessRoleDocument::stored('parent-new')]);

        $this->assertSame(['new'], AccessRoleDocument::$documents['child']['permission_ids']);
        $this->assertSame(['parent-new'], AccessRoleDocument::$documents['child']['parent_role_ids']);
        $expected = ['parent:attached:parent-new', 'permission:attached:new:a:web'];
        if (! $legacy) {
            $expected[] = 'parent:detached:parent-old';
            $expected[] = 'permission:detached:old:a:web';
        }
        $expected[] = $field === 'permission_ids' ? 'permission:detached:concurrent:a:web' : 'parent:detached:parent-concurrent';
        sort($expected);
        $this->assertSame($expected, $this->eventNames(), 'Events must describe the document actually replaced, including the interleaved grant.');
    }

    public function test_repeated_conflicts_fail_without_publishing_success_or_partial_model_state(): void
    {
        $role = $this->role('child');
        AccessRoleDocument::$alwaysConflict = true;
        try {
            $role->syncAccess([], [], ['name' => 'not-persisted']);
            $this->fail('Exhausted storage conflicts must not report a completed edit.');
        } catch (\RuntimeException $error) {
            $this->assertStringContainsString('retry limit', $error->getMessage());
            $this->assertSame('child', AccessRoleDocument::$documents['child']['name']);
            $this->assertSame('child', $role->name);
            $this->assertSame([], $this->events);
        }
    }

    public function test_cancelled_creation_does_not_emit_grant_events(): void
    {
        AccessRoleDocument::$allowSave = false;
        $role = new AccessRoleDocument(['name' => 'cancelled']);
        try {
            $role->syncAccess([], []);
            $this->fail('An observer cancellation must not be reported as a created role.');
        } catch (\RuntimeException $error) {
            $this->assertStringContainsString('could not be created', $error->getMessage());
            $this->assertSame([], AccessRoleDocument::$documents);
            $this->assertSame([], $this->events);
        }
    }

    public function test_default_depth_accepts_five_edges_but_rejects_six(): void
    {
        $this->role('p0');
        for ($i = 1; $i <= 5; $i++) {
            $this->role('p'.$i, ['parent_role_ids' => ['p'.($i - 1)]]);
        }
        $role = $this->role('child');
        $role->syncAccess([], [AccessRoleDocument::stored('p4')]);
        $this->assertSame(['p4'], $role->parent_role_ids);

        try {
            $role->syncAccess([], [AccessRoleDocument::stored('p5')]);
            $this->fail('Six edges exceed the default hierarchy depth.');
        } catch (RoleHierarchyTooDeep) {
            $this->assertSame(['p4'], AccessRoleDocument::$documents['child']['parent_role_ids']);
        }
    }

    private function role(string $id, array $attributes = []): AccessRoleDocument
    {
        return AccessRoleDocument::seed($id, $attributes + ['name' => $id, 'guard_name' => 'web', 'team_id' => 'a', 'permission_ids' => [], 'parent_role_ids' => []]);
    }

    private function eventNames(): array
    {
        $names = array_map(static function (object $event): string {
            if ($event instanceof RoleParentChanged) {
                return 'parent:'.$event->action.':'.$event->parent->getKey();
            }

            return 'permission:'.($event instanceof PermissionAttached ? 'attached' : 'detached').':'.$event->permission->getKey().':'.$event->teamId.':'.$event->guard;
        }, $this->events);
        sort($names);

        return $names;
    }
}

/** Minimal document storage adapter; it contains no permission-domain logic. */
trait AccessDocumentFixture
{
    public static array $documents = [];

    public static mixed $beforeUpdate = null;

    public static bool $alwaysConflict = false;

    public static bool $allowSave = true;

    public static int $updateAttempts = 0;

    public function __construct(array $attributes = [])
    {
        $this->attributes = $attributes;
        $this->original = $attributes;
    }

    public static function resetDocuments(): void
    {
        static::$documents = [];
        static::$beforeUpdate = null;
        static::$alwaysConflict = false;
        static::$allowSave = true;
        static::$updateAttempts = 0;
    }

    public static function seed(string $id, array $attributes): static
    {
        static::$documents[$id] = ['_id' => $id] + $attributes;

        return static::stored($id);
    }

    public static function stored(string $id): static
    {
        if (! isset(static::$documents[$id])) {
            throw new ModelNotFoundException;
        }
        $model = new static(static::$documents[$id]);
        $model->exists = true;

        return $model;
    }

    public function getAttribute($key)
    {
        return $this->attributes[$key] ?? null;
    }

    public function getAttributes()
    {
        return $this->attributes;
    }

    public function getKey()
    {
        return $this->attributes['_id'] ?? null;
    }

    public function getKeyName()
    {
        return '_id';
    }

    public function setAttribute($key, $value)
    {
        $this->attributes[$key] = $value;

        return $this;
    }

    public function fill(array $attributes)
    {
        $this->attributes = array_replace($this->attributes, $attributes);

        return $this;
    }

    public function newQuery()
    {
        return new AccessDocumentQuery(static::class);
    }

    public function save(array $options = [])
    {
        if (! static::$allowSave) {
            return false;
        }
        $this->attributes['_id'] ??= new ObjectId;
        static::$documents[(string) $this->getKey()] = $this->attributes;
        $this->original = $this->attributes;
        $this->exists = true;

        return true;
    }
}

class AccessRoleDocument extends Role
{
    use AccessDocumentFixture;
}
class AccessPermissionDocument extends Permission
{
    use AccessDocumentFixture;
}

class AccessDocumentQuery
{
    private array $predicates = [];

    public function __construct(private string $class) {}

    public function whereKey($id): self
    {
        return $this->where('_id', (string) $id);
    }

    public function where(string $field, mixed $operator, mixed $value = null): self
    {
        if (func_num_args() === 2) {
            $value = $operator;
            $operator = '=';
        }
        $this->predicates[] = static function (array $document) use ($field, $operator, $value): bool {
            if ($operator === 'exists') {
                return array_key_exists($field, $document) === $value;
            }
            if ($field === '_id') {
                return (string) ($document[$field] ?? '') === (string) $value;
            }

            return ($document[$field] ?? null) === $value;
        };

        return $this;
    }

    public function whereIn(string $field, array $values): self
    {
        $this->predicates[] = static fn (array $document): bool => in_array((string) ($document[$field] ?? ''), array_map('strval', $values), true);

        return $this;
    }

    public function findOrFail($id): mixed
    {
        return $this->class::stored((string) $id);
    }

    public function get(): Collection
    {
        return new Collection($this->getModels());
    }

    public function getModels(): array
    {
        $result = [];
        foreach ($this->class::$documents as $id => $document) {
            if ($this->matches($document)) {
                $result[] = $this->class::stored((string) $id);
            }
        }

        return $result;
    }

    public function update(array $values): int
    {
        $this->class::$updateAttempts++;
        // Bound a broken retry loop in a mutant without slowing down CI.
        if ($this->class::$updateAttempts > 100) {
            throw new \LogicException('The domain operation did not bound persistent storage conflicts.');
        }
        if ($this->class::$beforeUpdate !== null) {
            $interleave = $this->class::$beforeUpdate;
            $this->class::$beforeUpdate = null;
            $interleave();
        }
        if ($this->class::$alwaysConflict) {
            return 0;
        }
        $changed = 0;
        foreach ($this->class::$documents as $id => $document) {
            if ($this->matches($document) && array_replace($document, $values) !== $document) {
                $this->class::$documents[$id] = array_replace($document, $values);
                $changed++;
            }
        }

        return $changed;
    }

    private function matches(array $document): bool
    {
        foreach ($this->predicates as $predicate) {
            if (! $predicate($document)) {
                return false;
            }
        }

        return true;
    }
}
