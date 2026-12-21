<?php

namespace Webrek\MongoPermission\Tests\Unit;

use Orchestra\Testbench\TestCase;
use Webrek\MongoPermission\PermissionRegistrar;

class PrincipalCacheIdentityTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        $app['config']->set('cache.default', 'array');
        $app['config']->set('permission.cache.key', 'principal-identity-test');
        $app['config']->set('permission.cache.expiration_time', 300);
        $app['config']->set('permission.teams', true);
        $app['config']->set('permission.strict_team_isolation', true);
    }

    public function test_two_models_with_the_same_id_do_not_share_grants(): void
    {
        $registrar = (new IdentityFixtureRegistrar)->setTeamId('team');
        $first = new IdentityFixturePrincipal(['read']);
        $second = new OtherIdentityFixturePrincipal([]);

        $this->assertSame(['read'], $registrar->resolve($first));
        $this->assertSame([], $registrar->resolve($second));
    }

    public function test_collection_and_database_are_part_of_the_identity(): void
    {
        $registrar = new IdentityFixtureRegistrar;
        $first = new IdentityFixturePrincipal(['read'], 'one', 'users');
        $database = new IdentityFixturePrincipal([], 'two', 'users');
        $collection = new IdentityFixturePrincipal([], 'one', 'customers');

        $this->assertSame(['read'], $registrar->resolve($first));
        $this->assertSame([], $registrar->resolve($database));
        $this->assertSame([], $registrar->resolve($collection));
    }

    public function test_trusted_scope_is_resolved_again_in_a_persistent_registrar(): void
    {
        $tenant = 'a';
        config(['permission.cache.scope_resolver' => function () use (&$tenant) { return $tenant; }]);
        $registrar = new IdentityFixtureRegistrar;
        $principal = new IdentityFixturePrincipal(['read']);
        $this->assertSame(['read'], $registrar->resolve($principal));

        $tenant = 'b';
        $principal->grants = [];
        $this->assertSame([], $registrar->resolve($principal));
    }

    public function test_legacy_invalidation_invalidates_all_principal_scopes(): void
    {
        $registrar = new IdentityFixtureRegistrar;
        $first = new IdentityFixturePrincipal(['read']);
        $second = new OtherIdentityFixturePrincipal(['write']);
        $this->assertSame(['read'], $registrar->resolve($first));
        $this->assertSame(['write'], $registrar->resolve($second));
        $first->grants = $second->grants = [];

        $registrar->forgetUserCache('same-id', null);

        $this->assertSame([], $registrar->resolve($first));
        $this->assertSame([], $registrar->resolve($second));
    }

    public function test_scope_must_be_an_opaque_scalar(): void
    {
        config(['permission.cache.scope_resolver' => fn () => []]);
        $this->expectException(\InvalidArgumentException::class);
        (new IdentityFixtureRegistrar)->resolve(new IdentityFixturePrincipal([]));
    }
}

class IdentityFixtureRegistrar extends PermissionRegistrar
{
    public function resolve(object $user): array { return $this->entriesFor($user, 'permissions', 'web'); }
    protected function loadPermissionEntries(object $user): array { return $user->grants; }
}

class IdentityFixturePrincipal
{
    public function __construct(public array $grants, public string $database = 'one', public string $table = 'users') {}
    public function getKey(): string { return 'same-id'; }
    public function fresh(): static { return $this; }
    public function getTable(): string { return $this->table; }
    public function getConnection(): object
    {
        return new class($this->database) {
            public function __construct(private string $database) {}
            public function getName(): string { return 'mongodb'; }
            public function getDatabaseName(): string { return $this->database; }
        };
    }
}

class OtherIdentityFixturePrincipal extends IdentityFixturePrincipal {}
