<?php

return [
    'models' => [
        'role' => Webrek\MongoPermission\Models\Role::class,
        'permission' => Webrek\MongoPermission\Models\Permission::class,
    ],

    'collection_names' => [
        'roles' => 'roles',
        'permissions' => 'permissions',
    ],

    'guard_names' => ['web', 'api'],
    'default_guard' => 'web',

    'teams' => true,

    'team_resolver' => function () {
        return null;
    },

    'strict_team_isolation' => false,

    'enable_wildcard_permission' => true,
    'wildcard_separator' => '.',

    'role_hierarchy_max_depth' => 5,

    'throw_on_missing_permission' => true,
    'handle_unauthorized' => true,

    'cache' => [
        'expiration_time' => 86400,
        'key' => 'mongo-permission',
        'store' => 'default',
        // Optional callable (object $model): string|int|null. Resolve an opaque
        // tenant identifier from trusted application context when storage/team
        // identity alone does not describe the tenant. Evaluated on each lookup.
        'scope_resolver' => null,
    ],
];
