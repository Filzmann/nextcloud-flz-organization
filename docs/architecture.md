# Architecture

## Runtime boundary

This app is an independent Nextcloud Category-B runtime app under ADR 0001.
Its recorded shared-code choice is **without a shared runtime dependency**:
it depends on Nextcloud public APIs but neither on LocalBase nor on another
workspace app. Consumer apps use only `OCA\FlzOrganization\PublicApi\V1`.

The app owns these canonical AppConfig values under `flz_organization`:

- `organization_definition` for semantic roles, areas, identity groups,
  hierarchy, and teams;
- `authorization_settings` for calendar and vacation peer scopes;
- `calendar_context` for country, subdivision, and organization timezone
  (the timezone field always mirrors the instance timezone from the Nextcloud
  system settings, `config.php` `timezone`, fallback UTC — it is not
  org-local configurable);
- region- and year-bound holiday cache entries.

Fresh install/reinstall is the authorized development transition. No
LocalBase key, table, file, or private service is read and no historical
configuration is migrated. Missing or malformed organization configuration
produces an invalid, empty snapshot and denies authorization. Deactivation
retains native app-owned state but removes the runtime provider; removal and
reinstall intentionally recreate the development configuration. Consumer
apps must treat a missing, disabled, or incompatible provider as a controlled
state and never resolve private classes or use LocalBase as fallback.

## Public V1

The public contract is documented in [public-api-v1.md](public-api-v1.md).
`OrganizationSettingsService`, authorization settings, holiday cache, and the
OpenHolidays adapter are internal. The public API exposes only read-only
snapshots, authorization decisions, and single-identity event objects.

Native Nextcloud administration does not grant an authorization bypass.
App-local temporary admin access remains the responsibility of each consumer
under ADR 0004 and is deliberately not part of this V1 service.

## State and failures

Organization writes validate semantic keys, unique group IDs, references,
and acyclic hierarchy before persisting. The canonical works-council
membership is the identity group `works_council_member`; it exposes only the
group ID and label, never a member list. Authorization evaluates the current
valid definition and settings on every call. Unknown scopes throw a stable
validation error; malformed persistence denies without leaking raw values.

Holiday data uses a bounded HTTPS provider adapter, validates normalized
periods, stores a small AppConfig cache, and distinguishes `current`, `fresh`,
`stale`, and `unavailable`. `unavailable` is never represented as a usable
empty holiday list. The daily job refreshes the current and two following
years. Provider errors retain a dated stale cache where available and are
logged without personal content.

## Privacy and permission providers

No `PersonalDataProvider` is applicable to the initial scope. The app stores
organization group IDs, labels, calendar configuration, and public holiday
cache data, but no user membership, UID, file, report, or other app-owned
personal value. Event objects can transiently carry a UID only after a
consumer or provider creates them; this app registers no listener that
collects or persists such values. The data-owning listener app remains
responsible for its own processing catalog and privacy provider.

The app does publish its configuration processing inventory through the
optional `ProcessingMetadataProvider`. Its canonical source is
`resources/privacy-processing.json`; this static catalog does not contain
subject records or establish a PersonalDataProvider requirement by itself.

The administration surface uses Nextcloud's native administrator check on
every route and keeps the framework's default CSRF check on writes. Its empty
`PermissionProvider` documents that the app grants no user-configurable actor
scope or role mapping; native administrator authentication remains the sole
configuration-access boundary. The read-only authorization service supplies
inputs to consumer apps, which remain responsible for their own server-side
access decisions and permission providers. Privacy and permission-provider
coverage must be reevaluated when the app gains user endpoints, membership
data, personal configuration, or an app-local actor scope.

## Demo content (DC-01)

The admin area of this app owns the central collective demo-content switch
(system-wide, DC-01, corrected 2026-12-19: here, not in flz_data_protection).
`DemoContentToggleService` re-checks on every action via the public
`canToggle(string $uid): bool` (deny by default, fail-closed even on backend
errors — every backend call is guarded against `Throwable` → `false`).
`canToggle($uid)` is true exactly when (a) `$uid` is a member of the native
group `Datenschutzbeauftragte`, OR (b) that group is missing or empty AND
`$uid` is a native Nextcloud admin (`IGroupManager->isAdmin`). Fallback rule
(decision Simon 2026-12-19): as long as no DPO exists (group
`Datenschutzbeauftragte` with at least one member), the admin must not be
locked out; once the DPO group has at least one member, admin alone no longer
suffices. `setActive()` keeps using the session UID and `canToggle()`
server-side on every action. The service switches exclusively via
`IEventDispatcher->dispatchTyped(new DemoContentStateChangedEvent($active))`
from the bundled flz_shared contract; it never writes foreign apps' tables,
AppConfig or files (ADR 0002). The own switch state lives in the app-owned
AppConfig key `demo_content_systemwide_active`; every successful change writes
an audit entry (actor, timestamp, target state) through the native
`LoggerInterface` with structured context — no DB migration. The write endpoint
(`demo_content_admin#setState`, POST, CSRF-protected, only real booleans
accepted) and the read endpoint (`demo_content_admin#state`) are authorized
server-side by `canToggle()` (DPO membership, or admin while the DPO group is
missing/empty); the routes therefore carry no admin requirement. The admin UI
hint and the 403 error text distinguish the two states: with an existing DPO
only DPO members may switch; while the DPO group has no member, only the
Nextcloud admin may switch.

The app's own demo pack (`OrganizationDemoPackService`,
`DemoContentPackInterface`, pack id `flz_organization-demo`) seeds a synthetic
demo organization definition plus the demo accounts `flz-demo-organization-*`
through the shared suite demo-account registry
(`DemoAccountProvisioningService`). It is triggered by the admin UI
(`DemoAdminController` install/cleanup with server-side admin check, CSRF and
`confirmed === true`) and by the occ commands `flz_organization:demo:seed` /
`flz_organization:demo:cleanup`. `DemoContentStateChangedListener` maps the
shared event 1:1 onto the app-owned AppConfig key `demo_content_active`.
install() backs up a previously persisted organization definition under the
own backup key and cleanup() restores it byte-identically (or removes the
definition if none existed); only app-owned data and registry-owned demo
accounts/groups are touched.

## Release and rollback

There is no LocalBase runtime or packaging dependency. A rollback during the
development phase removes this app and restores the previous consumer version;
no production or historical data preservation contract exists. Public App
Store release is not authorized and requires a separate review of the
external runtime dependency model and licenses, including OpenHolidays/ODbL.

