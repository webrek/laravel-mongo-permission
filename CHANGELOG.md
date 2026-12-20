# Changelog

All notable changes to `webrek/laravel-mongo-permission` are documented
here. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Added
- `Role::syncAccess()` validates a complete permission/parent selection and saves it with optional name changes in one document write, using the same graph lock as `inheritsFrom()` and compare-and-swap against concurrent grant changes. This API is intended for the coordinated 2.1 release and the next Filament bridge.

### Fixed
- Isolate principal and catalog caches by model, resolved storage and optional trusted tenant scope; retire previous cache entries using format 3.
- Preserve the legacy invalidation API across every principal scope sharing an identifier. See [cache identity upgrade notes](docs/upgrading-cache-identity.md).

## [2.0.0] - 2026-09-19

### Validation
- Run array and Redis suites across PHP 8.2–8.5 and Laravel 12/13 (Laravel 13 requires PHP 8.3+), with dependency auditing on each matrix entry.
- Exercise Redis grant/revoke propagation between independent processes and 160 concurrent cache generation increments.
- Isolate mutation test MongoDB databases by process to prevent shared-data interference; preserve mutation reports as CI artifacts.
- Document upgrade behavior in [the v1.7.0 upgrade guide](docs/upgrading-from-1.7.md).

### Fixed

- Preserve concurrent Redis cache generation increments when a writer resumes after its lock lease expires.
- Restore the previous team context after middleware execution, including downstream exceptions.
- Count only the requested guard in `hasExactRoles`.
- Prune expired grants with compare-and-swap so concurrent assignments survive cleanup.
- Preserve valid zero-valued SQL user identifiers and match fields during imports while rejecting empty matches.
- Include native BSON ObjectId references in reverse user queries and role/permission deletion cleanup.
- Remove a no-op reflection accessibility call deprecated in PHP 8.5.
- Check permission model identity instead of accepting a different same-named permission; retain explicit wildcard grants and invalidate the old name-only cache format.
- Trace inherited and legacy grants in `permission:check`, with current/explicit team scope, global fallback and scoped wildcard diagnostics.
- Restrict Spatie imports to `--source-model` (default `App\Models\User`); preserve per-team assignments, deduplicate repeated edges and reset counters/maps on each invocation.
- Import global catalogs independently of caller team context, restore resolver state afterwards, and make `--force` replace role permissions including empty source roles.
- Preserve concurrent grant writes during migration and invalidate affected user caches.
- Normalize numeric SQL team identifiers to strings during import so team-scoped checks and repeated imports remain consistent.
- Scope role/permission lookup, grant mutations and permission lists by team and guard; prefer team catalogs over global definitions. Reject cross-team and cross-guard hierarchy edges.
- Invalidate revocations across all affected teams and live registrars. Serialize cache generation changes, respect the configured store and TTL, and preserve unrelated application cache on reset.
- Use compare-and-swap for user grants and role permission arrays so concurrent additions do not overwrite each other. Synchronization preserves assignments in other teams and guards.
- Renew expired grants on reassignment and update explicitly supplied expiry dates.
- Validate hierarchy depth for affected descendants and serialize hierarchy API edits.
- Honor `throw_on_missing_permission=false`; include inherited, wildcard and legacy grants in `permission:list-users`.

### Performance
- Cache catalog lookups, batch grant event model reads, and reuse shared ancestor reads during permission evaluation.
- Create reverse user-assignment indexes and prefilter candidates for `permission:list-users`.

### Breaking changes and upgrade requirements
- Cache entries expire after 86400 seconds by default (also the fallback for a published null TTL) so retired generations are bounded. Grant expiration still takes effect immediately within a warm entry.
- Configure a shared Laravel cache store supporting atomic locks for multiple workers (for example file or Redis). Array cache is suitable for isolated tests only.
- Grant mutations update only their assignment arrays and emit package events; save unrelated dirty user attributes separately.
- Assigning a model from another team throws `TeamDoesNotMatch`. Global catalog definitions remain reusable, but strict isolation applies to the team of each grant.


## [1.7.0] - 2026-06-16

### Added
- Laravel 13 support. The package now installs on Laravel 12 and 13 (PHP 8.2+).

### Fixed
- Migrated the `WildcardPermission` data-provider test to the `#[DataProvider]`
  attribute. PHPUnit 12 (pulled in on Laravel 13) no longer supports the
  `@dataProvider` doc-comment annotation.

## [1.6.1] - 2026-06-08

### Fixed
- Removed the property accessors added in 1.6.0 (`$role->permissions`,
  `$user->roles`, `$permission->roles`, …). Under `mongodb/laravel-mongodb` a
  same-named method is resolved as a relation, so accessing them as properties
  threw `LogicException: … must return a relationship instance`. Use the
  methods instead: `$role->permissions()`, `$user->roles()`, `$role->users()`,
  `$permission->roles()`.

## [1.6.0] - 2026-06-08

### Added
- Inverse relation methods for Spatie/Maklad parity:
  - `Role::users()` — users who hold the role. Matches both the flat (`["id"]`)
    and structured (`[{role_id: "id"}]`) `role_ids` forms.
  - `Permission::roles()` — roles that grant the permission.

  (1.6.0 also shipped property-accessor versions of these; they did not work
  under mongodb and were removed in 1.6.1 — use the methods.)

## [1.5.0] - 2026-06-08

### Changed
- **Dropped support for Laravel 10/11 and PHP 8.1.** Both Laravel 10 and 11 are
  past their security-support window and can no longer be installed cleanly, so
  the package now targets **Laravel 12 / PHP 8.2+**. `composer.json`, the
  requirements table and the CI matrix are aligned accordingly.

### Fixed
- Role and permission **deletion** now also removes references stored in the
  legacy "flat" form (a bare id string) from users, not just the structured
  subdocument form — so deleting a role/permission no longer leaves orphaned
  ids behind on documents written by older tooling.
- **Cache invalidation on role/permission changes.** Editing or deleting a role
  or permission (including a raw model save, e.g. from an admin panel) now
  invalidates the cached role/permission entries via a cache generation bump.
  Previously, because entries are cached with `rememberForever`, such changes
  could leave users with stale permissions indefinitely.

### Added
- `PermissionRegistrar::bumpCacheVersion()` and `cacheVersion()`, and the cache
  key now includes the generation so a single bump invalidates every entry.
- Mutation testing (Infection) wired into CI.

## [1.4.0] - 2026-06-08

### Fixed
- Read assignments stored in the legacy "flat" form (a plain array of id
  strings, e.g. as written by Maklad) in addition to the structured
  subdocument form this package writes. Previously `hasRole()`,
  `hasPermissionTo()`, `roles()` and `permissions()` returned nothing for
  users whose `role_ids` / `permission_ids` were flat string arrays, which
  caused `role:` / `permission:` middleware to return `403` for those users.
  Both forms now coexist, so legacy data keeps working and is upgraded in
  place as roles/permissions are assigned. The fix is applied consistently
  across `HasRoles`, `HasPermissions` and `PermissionRegistrar` via a shared
  `Support\Entry` normaliser.

### Added
- `Support\Entry` helper that normalises a role/permission entry (flat string
  or structured array) to a consistent `{id, team_id, expires_at}` shape.

## [1.3.0] - 2026-05-18

### Added
- `permission:migrate-from-spatie` Artisan command. Reads the five
  canonical `spatie/laravel-permission` tables (`permissions`,
  `roles`, `role_has_permissions`, `model_has_roles`,
  `model_has_permissions`) plus a SQL users table out of a
  configurable connection (`--connection=`) and writes the
  equivalent documents into Mongo. Idempotent — a second run skips
  existing rows by `(name, guard, team)` unless `--force` is set.
  SQL users are matched to Mongo users by `--match-by=email` (or
  any other field). Supports `--dry-run`, `--skip-users`, and
  `--user-model=`. Unmatched SQL users are reported as a warning.

## [1.2.0] - 2026-05-18

### Added
- Role inheritance: `$role->inheritsFrom($parent)`,
  `$role->stopsInheritingFrom($parent)`, `$role->getAncestors()`,
  `$role->getAllPermissionIds()`. Multi-parent support with cycle
  detection (`RoleHierarchyCycle`) and depth bound
  (`RoleHierarchyTooDeep`, default `permission.role_hierarchy_max_depth = 5`).
- `RoleParentChanged` event with `action = 'attached'|'detached'`.
  The cache listener flushes the registrar on parent changes so
  every affected user picks up the change on the next read.
- `permission:list-users` Artisan command — list users with a given
  role or permission (with `--guard`, `--team`, `--user-model`).
  Permission listings include source: direct or via role name.
- `permission:check` Artisan command — explain why a user does or
  does not hold a given permission (direct, role, wildcard) with
  per-grant team and expiry annotations.
- `Webrek\MongoPermission\Testing\MongoPermissionAssertions` test
  helper trait: `assertUserHasRole`, `assertUserDoesNotHaveRole`,
  `assertUserHasAnyRole`, `assertUserHasAllRoles`,
  `assertUserHasPermission`, `assertUserDoesNotHavePermission`,
  `assertUserHasDirectPermission`, `assertRoleHasPermission`,
  `assertRoleDoesNotHavePermission`.
- PHPStan level 5 in CI (analyse job alongside the test matrix),
  with `phpstan.neon` ignoring Eloquent dynamic property access on
  Models and unused trait warnings.

### Changed
- `PermissionRegistrar` now expands a role's permission list through
  its inheritance chain when building cached entries, so transitive
  permissions resolve in `hasPermissionTo`.
- `HasRoles::getPermissionsViaRoles` walks the inheritance chain via
  `Role::getAllPermissionIds`.

### Removed
- Dead-code `is_array()` guards on string-typed middleware
  parameters (flagged by PHPStan).

## [1.1.0] - 2026-05-18

### Added
- `HasRoles::assignRoleUntil($role, $expiresAt)` — grant a role
  with an expiry timestamp.
- `HasPermissions::givePermissionToUntil($permission, $expiresAt)` —
  grant a permission with an expiry timestamp.
- `permission:prune-expired` Artisan command to garbage-collect
  expired grant subdocs from user documents, with `--dry-run` and
  `--user-model=` options.
- `Webrek\MongoPermission\Support\Expiry` helper centralizing
  expiry normalization between `DateTimeInterface`, BSON
  `UTCDateTime` and unix timestamps.
- Composer keywords (`laravel`, `mongodb`, `permissions`, `roles`,
  `rbac`, `acl`, `authorization`, `multi-tenant`, `wildcard`) and
  `support.issues` / `support.source` URLs for Packagist surfacing.
- CHANGELOG.md following Keep-a-Changelog.
- README section comparing this package with
  `spatie/laravel-permission`.
- README section "Expiring grants" documenting the new API and the
  prune command.

### Changed
- `PermissionRegistrar` slug cache now stores grant entries with
  their expiry attached and re-filters expired entries on every
  read. Slug arrays returned by `getUserPermissionSlugs` and
  `getUserRoleSlugs` are unchanged in shape.
- A role assignment's expiry propagates to every permission reached
  through that role: when the assignment expires, those permissions
  stop counting in `hasPermissionTo` and `getAllPermissions`.

## [1.0.0] - 2026-05-18

### Added
- Initial production release.
- `Role` and `Permission` Eloquent models backed by MongoDB.
- `HasRoles` and `HasPermissions` traits for user models with the
  full Spatie-style API: `assignRole`, `removeRole`, `syncRoles`,
  `givePermissionTo`, `revokePermissionTo`, `syncPermissions`,
  `hasRole`, `hasAnyRole`, `hasAllRoles`, `hasExactRoles`,
  `hasPermissionTo`, `hasDirectPermission`, `hasAnyPermission`,
  `hasAllPermissions`, `getAllPermissions`.
- Multi-guard support with `GuardDoesNotMatch` enforcement.
- Multi-tenant teams via `team_id` flowing through every read and
  write; configurable team resolver; strict isolation flag.
- Wildcard permissions with `.` separator (configurable), greedy
  trailing `*` and exact interior `*` matching.
- Eight lifecycle events: `RoleCreated`, `RoleDeleted`,
  `PermissionCreated`, `PermissionDeleted`, `RoleAttached`,
  `RoleDetached`, `PermissionAttached`, `PermissionDetached`.
- Request-scoped in-memory cache plus Laravel Cache layer keyed by
  `(user_id, team_id)` and `(guard, team_id)` catalog keys, with
  event-driven invalidation.
- Four route middlewares: `role`, `permission`, `role_or_permission`,
  `team-context`.
- Ten Blade directives: `@role`, `@elserole`, `@hasrole`,
  `@hasanyrole`, `@hasallroles`, `@unlessrole`, `@permission`,
  `@haspermission`, `@hasanypermission`, plus native `@can` via
  `Gate::before`.
- Five Artisan commands: `permission:create-indexes`,
  `permission:create-role`, `permission:create-permission`,
  `permission:show`, `permission:cache-reset`.
- Cascade deletion of `Role` and `Permission` removes the embedded
  references in user documents.
- GitHub Actions CI matrix across PHP 8.1, 8.2, 8.3 and Laravel 10,
  11, 12 against MongoDB 7, with `actions/checkout@v5`.
- 106 tests covering models, traits, events, cache, multi-guard,
  teams, strict isolation, wildcards, middlewares, Blade, Gate and
  commands.

[Unreleased]: https://github.com/webrek/laravel-mongo-permission/compare/v1.7.0...HEAD
[1.7.0]: https://github.com/webrek/laravel-mongo-permission/compare/v1.6.1...v1.7.0
[1.6.1]: https://github.com/webrek/laravel-mongo-permission/compare/v1.6.0...v1.6.1
[1.6.0]: https://github.com/webrek/laravel-mongo-permission/compare/v1.5.0...v1.6.0
[1.5.0]: https://github.com/webrek/laravel-mongo-permission/compare/v1.4.0...v1.5.0
[1.4.0]: https://github.com/webrek/laravel-mongo-permission/compare/v1.3.0...v1.4.0
[1.3.0]: https://github.com/webrek/laravel-mongo-permission/compare/v1.2.0...v1.3.0
[1.2.0]: https://github.com/webrek/laravel-mongo-permission/compare/v1.1.0...v1.2.0
[1.1.0]: https://github.com/webrek/laravel-mongo-permission/compare/v1.0.0...v1.1.0
[1.0.0]: https://github.com/webrek/laravel-mongo-permission/releases/tag/v1.0.0
