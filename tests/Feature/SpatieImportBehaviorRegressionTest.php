<?php

namespace Webrek\MongoPermission\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Webrek\MongoPermission\PermissionRegistrar;
use Webrek\MongoPermission\Tests\Models\TestUser;
use Webrek\MongoPermission\Tests\SqlMigrationTestCase;

class SpatieImportBehaviorRegressionTest extends SqlMigrationTestCase
{
    public function test_polymorphic_id_takes_precedence_and_legacy_id_remains_a_fallback(): void
    {
        $this->seedSampleData();
        $sql = DB::connection('spatie_sql');
        foreach (['model_has_roles', 'model_has_permissions'] as $table) {
            $sql->statement('ALTER TABLE '.$table.' ADD COLUMN user_id INTEGER');
            $sql->table($table)->delete();
        }

        $sql->table('model_has_roles')->insert([
            ['role_id' => 10, 'model_type' => 'App\\Models\\User', 'model_id' => 100, 'user_id' => 101, 'team_id' => null],
            ['role_id' => 11, 'model_type' => 'App\\Models\\User', 'model_id' => null, 'user_id' => 101, 'team_id' => null],
        ]);
        $sql->table('model_has_permissions')->insert([
            ['permission_id' => 2, 'model_type' => 'App\\Models\\User', 'model_id' => 100, 'user_id' => 101, 'team_id' => null],
            ['permission_id' => 1, 'model_type' => 'App\\Models\\User', 'model_id' => null, 'user_id' => 101, 'team_id' => null],
        ]);

        $alice = TestUser::create(['name' => 'Alice', 'email' => 'alice@example.com']);
        $bob = TestUser::create(['name' => 'Bob', 'email' => 'bob@example.com']);
        [$exit] = $this->runMigrate();

        $this->assertSame(0, $exit);
        $this->assertTrue($alice->fresh()->hasRole('editor'));
        $this->assertFalse($alice->fresh()->hasRole('admin'));
        $this->assertTrue($alice->fresh()->hasDirectPermission('delete articles'));
        $this->assertFalse($alice->fresh()->hasDirectPermission('edit articles'));
        $this->assertTrue($bob->fresh()->hasRole('admin'));
        $this->assertFalse($bob->fresh()->hasRole('editor'));
        $this->assertTrue($bob->fresh()->hasDirectPermission('edit articles'));
        $this->assertFalse($bob->fresh()->hasDirectPermission('delete articles'));
    }

    public function test_a_new_role_grant_invalidates_cache_when_direct_permissions_are_unchanged(): void
    {
        $this->seedSampleData();
        $sql = DB::connection('spatie_sql');
        $sql->table('model_has_roles')->where('model_id', 100)->delete();
        $alice = TestUser::create(['name' => 'Alice', 'email' => 'alice@example.com']);
        [$initialExit] = $this->runMigrate();
        $this->assertSame(0, $initialExit);

        $reader = new PermissionRegistrar;
        $this->assertSame(['delete articles'], $reader->getUserPermissionSlugs($alice));
        $key = $reader->cacheKey((string) $alice->id, null, 'permissions');
        $catalogVersion = $reader->cacheVersion();

        $sql->table('model_has_roles')->insert([
            'role_id' => 10, 'model_type' => 'App\\Models\\User',
            'model_id' => 100, 'team_id' => null,
        ]);
        [$exit, $output] = $this->runMigrate();

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('User role assignments:       1', $output);
        $this->assertStringContainsString('User permission assignments: 0', $output);
        $this->assertSame($catalogVersion, $reader->cacheVersion());
        $this->assertNotSame($key, $reader->cacheKey((string) $alice->id, null, 'permissions'));
        $this->assertEqualsCanonicalizing(['delete articles', 'edit articles'], $reader->getUserPermissionSlugs($alice));
    }
}
