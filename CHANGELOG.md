# Changelog

All notable changes to `kolydart/laravel` are documented here.
This project follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) loosely; dates are ISO-8601.

## [Unreleased]

### Security

- **Stored XSS in `PgAuditLog` (all three variants).** PowerGrid renders field
  closure return values as raw HTML, but `user_name` and `properties_excerpt`
  passed database content through unescaped. Any user able to edit an audited
  text field — their own profile name suffices — could store markup that then
  executed in the browser of any staff member opening the audit log, in that
  user's session. All such values now go through `e()`. The V2 variant also
  built its excerpt with `rawurldecode(http_build_query(…))`, a pair that
  encodes and immediately decodes, handing back the raw payload; it now uses
  `json_encode` + `Str::limit` + `e()`.
- **`BackendAccess` middleware allowed guests through.** The guard read
  `method_exists(auth()->user(), 'has_backend_access') && !…`, whose left
  operand is false for a guest (`auth()->user()` is null) and for any user model
  that does not implement the method — so the request passed in exactly the
  cases that must be refused. It now denies unless the check exists and returns
  true. **Consumers relying on `backend` to be permissive for unauthenticated
  requests, or on user models without the `BackendAccessible` trait, will now
  receive 403.**
- **Impersonation TTL was never enforced.** `ttl_seconds` was documented as
  expiring impersonation sessions, but `EnforceImpersonationTimeout` had to be
  registered by hand and the documented procedure could not work: publishing it
  copies the file verbatim, so the published class still declares the package
  namespace and the `\App\Http\Middleware\…` entry the docs told you to add
  referred to a nonexistent class. The middleware is now appended to the `web`
  group automatically by `KolydartServiceProvider`; opt out with
  `kolydart.impersonate.auto_register_timeout = false`.
- **Impersonation route middleware fallback omitted `web`.** When
  `kolydart.impersonate.routes` was absent — which happens whenever an app
  published `config/kolydart.php` before that key existed, since
  `mergeConfigFrom()` merges only the top level — the impersonation POST routes
  were registered with `['auth']` alone, i.e. without `VerifyCsrfToken`. The
  fallback is now `['web', 'auth']`.
- **`PermissionsOverrideTableSeeder` could silently re-grant permissions.** It
  upserted on `id`, so an app that already used ids 1001-1003 for its own
  permissions had those rows *retitled* to `backend_access`, `datatables_csv`
  and `pulse_access` while their `permission_role` assignments stayed in place —
  granting every role that held the old permission the new one. It now matches
  on `title` and only claims a canonical id when that id is free.
- `Auditable` now drops `password` from the recorded changes instead of relying
  solely on the consumer model's `$hidden`.
- `MakeControllerTestCommand` and `MakeOrderedPivotMigration` now validate their
  name/table/column arguments. `Str::studly()` leaves `..` segments intact, so
  the former could write a test file outside the project; the latter
  interpolated its options into generated PHP unquoted, so a value containing a
  quote could inject code into the migration that runs next. Both are
  developer-supplied inputs at the same privilege level as the command, so this
  is hardening, not a privilege boundary fix.
- `<x-kolydart::ordered-select>` now filters attribute **names** against an
  identifier pattern. `e()` does not escape spaces or `=`, so a crafted
  attribute key could break out of the attribute position and inject a handler.

### Added

- **`HasPivotQualifier`**, a trait for custom pivot models without an `id` whose pairs may have several rows with different qualifiers (`role` by default, another column through `qualifierColumn()`). Laravel saves and deletes such a row by its two foreign keys only, which changes or deletes the other rows of the pair too; the trait adds the qualifier, with its original value, to the `WHERE` clause. Add it after updating the package, because it needs the `auditedSyncRoledPivot()` fix below. See `README.md`, "Pivot rows with a qualifier".
- **`AuditLogger::record()`, and audit entries for guide pages and served files.** One call that writes a `view`, `bitstream` or `export` entry for a signed-in user, once per user, subject and day, for controllers that have no model event to hang it on (`Auditable` is unchanged). The package's own routes use it behind two flags, both `false` by default: `kolydart.guide.audit` (`view` of a guide page) and `kolydart.media.audit` (`bitstream` of an original file, not of conversions). The model is `kolydart.audit_log.model`, else `App\Models\AuditLog`, else `App\AuditLog`. Read with an explicit default, so a published config without the new keys keeps working. See `src/docs/audit-log.md`.
- **`form-fields-size` opt-out.** A form with `data-fields-size="off"` is now skipped by `<x-kolydart::form-fields-size />`: no `row mx-3` on the form, no column class on its direct `div.form-group` children. Every other form behaves as before, so existing views need no change. The anonymous view `components/form-fields-size.blade.php` (a CSS `max-width: 60%` rule) is removed: the class component of the same name always took precedence, so it was never rendered.
- **In-app guide** (`kolydart.guide`, off by default). Markdown pages with YAML front matter, read from `docs/guide/` on every request and shown inside the application's layout: index with accent-insensitive search, one page per `<slug>.md`, images served behind the same gate (and hidden with their page), headings with GitHub-style ids so `#fragment` links written against an editor preview work in the application. Extracted from an application's guide, without its application-specific parts. Needs `symfony/yaml`, which the package only suggests; enabling the guide without it fails at boot with a message naming the package. Its UI strings are the first loaded through `loadTranslationsFrom()`, from `src/Resources/translations/{el,en}` (namespace `kolydart::`); the older `src/Resources/Lang/{El,En}/Gw.php` classes are not translation files and stay as they are. See `src/docs/guide.md`.
- **Livewire upload probes answer 400.** `LivewireUploadProbe` maps
  `MissingFileUploadsTraitException` to `BadRequestHttpException`, registered by
  `KolydartServiceProvider` once the exception handler resolves. Only a crafted
  request triggers it (an upload call on a component without
  `WithFileUploads`), yet it surfaced as a 500 and was reported to Sentry. The
  mapped exception answers 400 with a fixed `Bad request.` message and is not
  reported. While `app.debug` is on the mapping stands aside, so a forgotten
  trait on a real file input still shows Livewire's message in development.
  Both class locations are covered, Livewire 2 and Livewire 3/4; without
  Livewire nothing is registered. Opt out with
  `kolydart.livewire.upload_probe_as_bad_request = false`.
- **Private media** — `MediaController`, `MediaAccessContract` and its default
  implementation `MediaAccess`, `MediaUrl`, the `@mediaUrl` Blade directive and
  the `{prefix}.media` / `.media.conversion` routes. The routes sit behind
  `kolydart.media.enabled` (off by default) and are skipped entirely when
  `spatie/laravel-medialibrary` is absent; the directive is registered
  unconditionally, because an unknown Blade directive renders as literal text
  rather than failing, and the documented migration order changes call sites
  before the disk moves. The media library writes to the `public` disk by
  default, under the document root, where a file answers its URL without PHP
  running and no gate is ever consulted; this is the route that serves such a
  collection back with an authorization check in front. Access is a config
  lookup table keyed `Model@collection`, `Model`, `*`, and a model nobody mapped
  is **denied** — a collection added later is private until someone says
  otherwise. The abilities are checked without the owning record, so they are
  class-level permissions; an application with scoped listings expresses that by
  naming its own `MediaAccessContract` in `kolydart.media.access`.
  `public_collections` takes the same key forms, so one model's `image` can stay
  on the web-served disk while the same collection name elsewhere does not — but
  the disk has the last word, and a listed collection whose files have moved
  falls back to the protected route with a logged warning instead of emitting a
  dead `/storage` link. Conversions get their own protected route asking the
  same question as the original, because a 120px preview of an identity document
  is still the document. The route serves **local disks only**: it reads files
  off the filesystem, which `Media::getPath()` can address only for the `local`
  driver. Procedure, and the four ways this goes wrong in practice, in
  [`src/docs/private-media.md`](src/docs/private-media.md).
- `kolydart.audit_log.view_ability` — optional Gate ability checked in
  `PgAuditLog::datasource()`. `null` by default (no check), so existing
  installations are unaffected. Set it for defence in depth; the component
  otherwise relies entirely on the route that renders it, and without a `:model`
  parameter it exposes the whole `audit_logs` table.
- `kolydart.impersonate.auto_register_timeout` — opt out of automatic
  registration of `EnforceImpersonationTimeout`.
- `OrderedSelect.enableDragReorder()` — drag already-selected Select2 tags into a
  new order. Opt in per select with the `data-drag-reorder` attribute (added
  automatically by `<x-kolydart::ordered-select>` for multiple selects). Gated
  behind `typeof Sortable`, so it degrades silently when SortableJS is absent.
- SortableJS 1.15.6 bundled at `src/Resources/js/vendor/Sortable.min.js` and
  published to `public/vendor/kolydart/js/Sortable.min.js` under the existing
  `kolydart-ordered-pivot-js` tag — self-contained, no CDN dependency.
- `App\Support\OrderedPivotSync` — single implementation of the ordered-pivot
  smart diff (`diff()` computes it, `apply()` applies it).

- `HasAuditedRelations` trait — parent-side audited pivot operations
  (`auditedAttach`, `auditedDetach`, `auditedSync`, `auditedSyncWithoutDetaching`,
  `auditedToggle`).
- `HasAuditedRelations::auditedSyncWithOrder()` — smart-diff ordered sync;
  reorder-only changes produce zero audit entries.
- `HasAuditedRelations::auditedSyncRoledPivot()` — sync for pivot tables with
  a `(related_id, role)` identity. Role change emits detach + attach;
  same-role reorder is silent.
- `HasAuditedRelations::silentPivotUpdate()` — internal helper that bypasses
  pivot model events via `BelongsToMany::newPivotQuery()`. Needed because
  `getPivotClass()` is `protected` in Laravel 12.
- All audited mutating methods are wrapped in
  `$this->getConnection()->transaction(...)` for atomic pivot + audit writes.

- Laravel 12 support. `require-dev` now spans `^10.0|^11.0|^12.0` for the
  `illuminate/*` components and `laravel/framework`, and the suite is verified
  against Laravel 12 (`v12.x`) and Laravel 11.

### Changed

- **Minimum PHP is now 8.4** (was `>=7.4`). The declared floor had long been
  fiction: `minimum-stability: dev` resolves this package's dependency tree to
  the current Laravel and Symfony releases, and Symfony 8.1 requires PHP 8.4.1 —
  `symfony/console` alone is a parse error on anything older. Meanwhile tooling
  that picks an interpreter from the `require` block was selecting PHP 7.4, on
  which the test suite could not start at all. The floor now states what the
  package is actually built and tested against.
- `HasOrderedPivot::syncWithOrder()` / `getOrderedIds()`,
  `HandlesOrderedPivot::syncWithOrder()` / `getOrderedIds()` and
  `HasAuditedRelations::auditedSyncWithOrder()` now compute their diff through
  `OrderedPivotSync` instead of carrying near-identical copies of it. Behaviour
  is unchanged.
- Test suite now targets PHPUnit `^10.0|^11.0` (was `^9.0`) and uses native
  `#[Test]` attributes instead of the deprecated `/** @test */` doc-comment
  metadata, eliminating PHPUnit deprecation notices on PHPUnit 11.
- `HandlesOrderedPivot::syncWithOrder()` and `HasOrderedPivot::syncWithOrder()`
  now use a smart-diff (attach/detach only changed records, silent reorder
  for unchanged records). The previous detach-all + reattach-all behaviour
  produced phantom events on pivot models with `Auditable`. The method
  signature is unchanged — this is a behaviour-only improvement and is
  backward-compatible for callers.

### Fixed

- `HasAuditedRelations::auditedSyncRoledPivot()` lost removals and reorders when one call removed rows of different roles. Each removal added its `wherePivot()` to the same relation object, so after the first one the rows of any other role were neither deleted nor reordered, while the audit log recorded their removal. Every removal now uses a new relation object. **Custom pivot models without an `id` and without `HasPivotQualifier`:** removals that were silently skipped now run, and Laravel 13 (seen in 13.24 and 13.44.1) deletes every row of the pair, including a role that was meant to stay. Laravel 10.50.2 and 11.45.0 delete with direct SQL and keep the other roles; Laravel 12 was not tested. Add the trait to these models in the same release.
- `V3\PgAuditLog` called `route_exists()`, a helper the package never defines,
  producing a fatal error on any audit row whose subject is a `Media` record
  with a resolvable model. Now uses `Route::has()`, as the V6 variant does.
- `V2\PgAuditLog` imported `gateweb\common\Presenter`, an application class the
  package does not declare as a dependency, and called `route()` for the Media
  branch without a `Route::has()` guard. Both are removed.
- `EnforceImpersonationTimeout` no longer assumes a route named `login` exists;
  it falls back to `/`. Relevant now that it runs on the whole `web` group.
- `erd:generate` sets an explicit `0664` on the file it writes, so a run from a
  deploy script as root does not leave it unwritable by the web user.
- `getOrderedIds()` (both traits) threw `ambiguous column name` whenever the
  pivot table carried its own `id` column — the norm for pivots created with
  `make:ordered-pivot-migration` — because the key and the order column were
  selected unqualified across the join. Both are now table-qualified.
- Drag-to-reorder no longer binds a second SortableJS instance when
  `OrderedSelect.init()` runs twice over the same select (explicit call plus
  `autoInit()`, or a Livewire/Turbo re-render), which fired `onEnd` twice per
  drop.

### Deprecated

- `HandlesOrderedPivot::syncWithOrder()` and `HasOrderedPivot::syncWithOrder()`
  as entry points for **audited** workflows only. They carry no `@deprecated`
  tag, because they remain the canonical path for unaudited models. New audited
  code should call `HasAuditedRelations::auditedSyncWithOrder()` on the parent
  model instead.

### Migration notes for consumers

Check these before upgrading — the security fixes above change runtime behaviour
in ways that can surface as new 403s or as differently seeded permissions.

1. **`backend` middleware now denies guests.** If any route group uses `backend`
   without `auth` in front of it, unauthenticated requests that previously
   passed will now get 403 instead of reaching the controller (and, in most
   apps, instead of being redirected to login). Put `auth` ahead of `backend`.
2. **User models without `has_backend_access()` are now denied.** The method
   comes from the `BackendAccessible` trait. If your `User` model does not use
   it, every `backend` route returns 403. Add the trait.
3. **The impersonation TTL now actually expires sessions.** Sessions older than
   `ttl_seconds` (default 3600) are logged out on their next request. If you had
   followed the old documentation and added
   `\App\Http\Middleware\EnforceImpersonationTimeout::class` to your kernel,
   remove it — that class never existed, and the package now registers its own.
4. **`PermissionsOverrideTableSeeder` no longer overwrites by id.** Re-running it
   will not repair rows that a previous run retitled. If ids 1001-1003 in your
   `permissions` table hold titles you did not intend, audit `permission_role`
   for roles that gained `backend_access`, `datatables_csv` or `pulse_access`
   through them.
5. **Audit `properties` no longer contain `password`.** Existing rows are
   untouched; consider purging historical entries that captured a password
   change on a model whose `$hidden` omitted the column.
6. **Role pivots synced with `auditedSyncRoledPivot()`.** If the relation uses a
   custom pivot model whose table has no `id`, and a pair may have several
   roles, add `HasPivotQualifier` to the model together with this update.

If you previously relied on pivot-side `Auditable` to record relation
events, see the **Audited Relations → Migration guide** section in
[`README.md`](README.md#audited-relations). The short version: add
`HasAuditedRelations` to the parent, switch raw `sync()` / `attach()` /
`detach()` calls to their `audited*` equivalents, and remove
`use Auditable;` from the pivot models.
