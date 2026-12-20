# Principal cache identity update

Permission and role caches now include the principal model class, resolved connection/database, collection and optional trusted application scope. Catalog caches use the same storage scope. The `format3` namespace prevents reuse of older entries; old entries expire under their existing TTL and do not require flushing unrelated application data.

`forgetUserCache($id, $team)` remains compatible and invalidates all principal scopes carrying that identifier. This can invalidate more than one entry, but preserves revocation for existing callers. The four-argument `cacheKey()` still resolves the model configured for the guard's auth provider. Use `cacheKeyForUser($user, $team, $kind, $guard)` for custom or multiple principal models.

Applications already using a distinct permission team per tenant keep that isolation. If tenancy is not fully represented by team or resolved storage, set `permission.cache.scope_resolver` to a callable accepting the model and returning an opaque tenant string or integer from trusted server-side context. It is evaluated for each lookup, including persistent workers. Do not derive authorization scope from an unvalidated client header. Separate cache namespaces are still appropriate for separate applications.

Updating application code does not make a raw database modification invalidate caches. Continue using the package grant APIs or the invalidation methods after supported external mutations.

## Atomic role access editing (2.1)

`$role->syncAccess($permissionModels, $parentRoleModels, ['name' => $name])` validates team/guard membership and the full proposed hierarchy before writing. Permissions, parents and the optional name change in one MongoDB document operation. Hierarchy changes share the class/guard graph lock used by `inheritsFrom()` and `stopsInheritingFrom()`, including edits to different roles that might otherwise create a concurrent cycle. Concurrent permission-array writes use compare-and-swap. This is a replacement operation; callers intentionally supply the complete desired lists.

The optional display attributes only accept `name`. Moving a role between guards or teams is not supported by this editor; provision a role in the intended scope and explicitly migrate assignments instead. Custom observers and external side effects are not a database transaction. The method reports persistence failures and does not attempt a compensating rollback that could overwrite concurrent work.
