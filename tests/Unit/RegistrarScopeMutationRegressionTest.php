<?php

namespace Webrek\MongoPermission\Tests\Unit;

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Orchestra\Testbench\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Webrek\MongoPermission\PermissionRegistrar;

class RegistrarScopeMutationRegressionTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        $app['config']->set('cache.default', 'array');
        $app['config']->set('permission.cache.key', 'registrar-scope-regression');
        $app['config']->set('permission.cache.expiration_time', 300);
        $app['config']->set('permission.teams', true);
        $app['config']->set('permission.strict_team_isolation', true);
        $app['config']->set('auth.defaults.guard', 'web');
        $app['config']->set('auth.guards.web.provider', 'users');
        $app['config']->set('auth.guards.staff.provider', 'staff-users');
        $app['config']->set('auth.providers.users.model', RegistrarScopePrincipal::class);
        $app['config']->set('auth.providers.staff-users.model', RegistrarScopeStaffPrincipal::class);
        $app['config']->set('database.connections.registrar_catalog', [
            'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '',
        ]);
    }

    public function test_legacy_key_uses_the_provider_of_the_requested_guard(): void
    {
        $registrar = new RegistrarScopeFixture;
        $staff = new RegistrarScopeStaffPrincipal;

        $key = $registrar->cacheKeyForUser($staff, 'team', 'permissions', 'staff');

        $this->assertSame($key, $registrar->cacheKey('same-id', 'team', 'permissions', 'staff'));
        $this->assertNotSame($key, $registrar->cacheKeyForUser(new RegistrarScopePrincipal, 'team', 'permissions', 'staff'));

        config(['auth.defaults.guard' => 'staff']);
        $this->assertSame($key, $registrar->cacheKey('same-id', 'team', 'permissions'));
    }

    public function test_legacy_key_tolerates_a_provider_without_an_instantiable_model(): void
    {
        $registrar = new RegistrarScopeFixture;
        config(['auth.providers.staff-users.model' => 'Nonexistent\\PrincipalForRegistrarTest']);
        $missingClass = $registrar->cacheKey('same-id', null, 'permissions', 'staff');
        config(['auth.providers.staff-users.model' => null]);

        $this->assertSame($missingClass, $registrar->cacheKey('same-id', null, 'permissions', 'staff'));
        $this->assertNotSame($missingClass, $registrar->cacheKeyForUser(new RegistrarScopeStaffPrincipal, null, 'permissions', 'staff'));
    }

    public static function storageScopes(): array
    {
        return [
            'connection name' => ['connection', 'tenant-secondary'],
            'database' => ['database', 'secondary'],
            'collection' => ['table', 'customers'],
            'driver' => ['driver', 'mysql'],
            'host' => ['host', 'secondary.invalid'],
            'port' => ['port', 27018],
            'DSN' => ['dsn', 'mongodb://secondary.invalid'],
            'URL' => ['url', 'mongodb://secondary.invalid/app'],
        ];
    }

    #[DataProvider('storageScopes')]
    public function test_storage_identity_is_rechecked_before_reusing_grants(string $field, mixed $value): void
    {
        $registrar = new RegistrarScopeFixture;
        $principal = new RegistrarScopePrincipal(['read']);
        $this->assertSame(['read'], $registrar->getUserPermissionSlugs($principal));

        if (in_array($field, ['connection', 'database', 'table'], true)) {
            $principal->{$field} = $value;
        } else {
            $principal->configuration[$field] = $value;
        }
        $principal->grants = [];

        $this->assertSame([], $registrar->getUserPermissionSlugs($principal));
        $this->assertSame(2, $registrar->loads);
    }

    public function test_a_non_callable_scope_resolver_is_a_configuration_error(): void
    {
        config(['permission.cache.scope_resolver' => 'nonexistent_scope_resolver_for_test']);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('permission.cache.scope_resolver');
        (new RegistrarScopeFixture)->getUserPermissionSlugs(new RegistrarScopePrincipal(['read']));
    }

    public static function equivalentFlags(): array
    {
        return [
            'teams integer true' => ['permission.teams', true, 1],
            'teams string true' => ['permission.teams', true, '1'],
            'teams integer false' => ['permission.teams', false, 0],
            'strict integer true' => ['permission.strict_team_isolation', true, 1],
            'strict string true' => ['permission.strict_team_isolation', true, '1'],
            'strict integer false' => ['permission.strict_team_isolation', false, 0],
        ];
    }

    #[DataProvider('equivalentFlags')]
    public function test_equivalent_boolean_configuration_keeps_the_same_cache_scope(string $flag, bool $boolean, mixed $equivalent): void
    {
        config([$flag => $boolean]);
        $registrar = new RegistrarScopeFixture;
        $principal = new RegistrarScopePrincipal(['read']);
        $key = $registrar->cacheKeyForUser($principal, null, 'permissions');
        $this->assertSame(['read'], $registrar->getUserPermissionSlugs($principal));

        config([$flag => $equivalent]);

        $this->assertSame($key, $registrar->cacheKeyForUser($principal, null, 'permissions'));
        $this->assertSame(['read'], $registrar->getUserPermissionSlugs($principal));
        $this->assertSame(1, $registrar->loads);
    }

    public function test_scope_resolver_receives_the_current_model_and_separates_opaque_tenant_ids(): void
    {
        $seen = [];
        config(['permission.cache.scope_resolver' => function ($model) use (&$seen) {
            $seen[] = $model;

            return $model->tenant;
        }]);
        $registrar = new RegistrarScopeFixture;
        $principal = new RegistrarScopePrincipal(['read']);
        $principal->tenant = '001';
        $this->assertSame(['read'], $registrar->getUserPermissionSlugs($principal));

        $principal->tenant = 1;
        $principal->grants = [];
        $this->assertSame([], $registrar->getUserPermissionSlugs($principal));
        $this->assertSame([$principal, $principal], $seen);
    }

    public function test_legacy_invalidation_reaches_every_scope_of_that_id_but_not_other_users(): void
    {
        $registrar = new RegistrarScopeFixture;
        $first = new RegistrarScopePrincipal(['read']);
        $second = new RegistrarScopeStaffPrincipal(['write']);
        $second->guard_name = 'staff';
        $second->connection = 'secondary';
        $other = new RegistrarScopePrincipal(['unrelated']);
        $other->id = 'other-id';

        $registrar->setTeamId('team-a');
        $this->assertSame(['read'], $registrar->getUserPermissionSlugs($first));
        $this->assertSame(['unrelated'], $registrar->getUserPermissionSlugs($other));
        $registrar->setTeamId('team-b');
        $this->assertSame(['write'], $registrar->getUserPermissionSlugs($second));
        $first->grants = $second->grants = $other->grants = [];

        $registrar->forgetUserCache('same-id', 'team-a');

        $this->assertSame([], $registrar->getUserPermissionSlugs($second));
        $registrar->setTeamId('team-a');
        $this->assertSame([], $registrar->getUserPermissionSlugs($first));
        $this->assertSame(['unrelated'], $registrar->getUserPermissionSlugs($other));
    }

    public function test_losing_generation_metadata_does_not_revive_cached_grants(): void
    {
        $registrar = new RegistrarScopeFixture;
        $principal = new RegistrarScopePrincipal(['read']);
        $this->assertSame(['read'], $registrar->getUserPermissionSlugs($principal));
        $key = $registrar->cacheKeyForUser($principal, null, 'permissions');
        $principal->grants = [];

        $registrar->store()->forget(config('permission.cache.key').'.version');
        usleep(1000); // Move beyond the previous clock tick before recreating metadata.

        $this->assertTrue($registrar->store()->has($key));
        $this->assertSame([], $registrar->getUserPermissionSlugs($principal));
    }

    public function test_new_generations_can_be_incremented_by_an_integer_counter_backend(): void
    {
        // Redis INCR accepts integer counters, not floating point payloads.
        $cache = new Repository(new RegistrarIntegerCounterStore);
        $registrar = new class($cache) extends PermissionRegistrar
        {
            public function __construct(private Repository $cache) {}

            public function store(): \Illuminate\Contracts\Cache\Repository
            {
                return $this->cache;
            }
        };
        $initial = $registrar->cacheVersion();

        $registrar->bumpCacheVersion();

        $this->assertGreaterThan($initial, $registrar->cacheVersion());
    }

    public function test_catalog_namespaces_remain_isolated_when_their_generations_match(): void
    {
        $this->createCatalog();
        RegistrarScopeCatalog::query()->create(['name' => 'read', 'guard_name' => 'web']);
        // Independent cache namespaces can legitimately have the same revision.
        $registrar = new class extends PermissionRegistrar
        {
            public function cacheVersion(): int
            {
                return 1;
            }
        };
        $this->app->instance(PermissionRegistrar::class, $registrar);
        config(['permission.cache.key' => 'application-a']);
        $this->assertSame(['read'], $registrar->catalog(RegistrarScopeCatalog::class, 'web')->pluck('name')->all());
        RegistrarScopeCatalog::query()->update(['name' => 'write']);

        config(['permission.cache.key' => 'application-b']);
        $this->assertSame(['write'], $registrar->catalog(RegistrarScopeCatalog::class, 'web')->pluck('name')->all());
        config(['permission.cache.key' => 'application-a']);
        $this->assertSame(['read'], $registrar->catalog(RegistrarScopeCatalog::class, 'web')->pluck('name')->all());
    }

    public function test_catalog_respects_guard_team_precedence_and_explicit_invalidation(): void
    {
        $this->createCatalog();
        RegistrarScopeCatalog::query()->insert([
            ['name' => 'global', 'guard_name' => 'web', 'team_id' => null],
            ['name' => 'local', 'guard_name' => 'web', 'team_id' => 'team-a'],
            ['name' => 'other-team', 'guard_name' => 'web', 'team_id' => 'team-b'],
            ['name' => 'staff', 'guard_name' => 'staff', 'team_id' => null],
        ]);
        $registrar = (new PermissionRegistrar)->setTeamId('team-a');
        $this->app->instance(PermissionRegistrar::class, $registrar);
        $this->assertSame(['local', 'global'], $registrar->catalog(RegistrarScopeCatalog::class, 'web')->pluck('name')->all());
        $this->assertSame(['staff'], $registrar->catalog(RegistrarScopeCatalog::class, 'staff')->pluck('name')->all());

        RegistrarScopeCatalog::query()->where('name', 'local')->delete();
        $registrar->bumpCacheVersion();

        $this->assertSame(['global'], $registrar->catalog(RegistrarScopeCatalog::class, 'web')->pluck('name')->all());
        $registrar->setTeamId('team-b');
        $this->assertSame(['other-team', 'global'], $registrar->catalog(RegistrarScopeCatalog::class, 'web')->pluck('name')->all());
    }

    private function createCatalog(): void
    {
        DB::connection('registrar_catalog')->getSchemaBuilder()->create('registrar_catalog', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('guard_name');
            $table->string('team_id')->nullable();
        });
    }
}

class RegistrarScopeFixture extends PermissionRegistrar
{
    public int $loads = 0;

    protected function loadPermissionEntries(object $user): array
    {
        $this->loads++;

        return array_map(fn ($name) => ['id' => $name, 'name' => $name, 'expires_at' => null], $user->grants);
    }
}

class RegistrarScopePrincipal
{
    public string $id = 'same-id';

    public string $guard_name = 'web';

    public string $connection = 'primary';

    public string $database = 'app';

    public string $table = 'users';

    public string|int|null $tenant = null;

    public array $configuration = ['driver' => 'mongodb', 'host' => 'primary.invalid', 'port' => 27017, 'dsn' => null, 'url' => null];

    public function __construct(public array $grants = []) {}

    public function getKey(): string
    {
        return $this->id;
    }

    public function getTable(): string
    {
        return $this->table;
    }

    public function fresh(): static
    {
        return $this;
    }

    public function getConnection(): object
    {
        return new class($this->connection, $this->database, $this->configuration)
        {
            public function __construct(private string $name, private string $database, private array $configuration) {}

            public function getName(): string
            {
                return $this->name;
            }

            public function getDatabaseName(): string
            {
                return $this->database;
            }

            public function getConfig(string $key): mixed
            {
                return $this->configuration[$key] ?? null;
            }
        };
    }
}

class RegistrarScopeStaffPrincipal extends RegistrarScopePrincipal {}

class RegistrarScopeCatalog extends Model
{
    protected $connection = 'registrar_catalog';

    protected $table = 'registrar_catalog';

    protected $guarded = [];

    public $timestamps = false;
}

class RegistrarIntegerCounterStore extends ArrayStore
{
    public function increment($key, $value = 1)
    {
        if (! is_int($this->get($key))) {
            throw new \UnexpectedValueException('An incrementable cache generation must be an integer.');
        }

        return parent::increment($key, $value);
    }
}
