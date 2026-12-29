# Public API V1

Provider app ID: `flz_organization`  
Namespace: `OCA\FlzOrganization\PublicApi\V1`  
Contract version: `1.0`

Consumers first check native app activation, then `class_exists(Contract::class)`,
then `Contract::supports('1.0')`. Only after those checks may they resolve
other public services. Missing, disabled, or incompatible providers must be
reported or handled as unavailable without a fatal error or LocalBase fallback.

## Handshake, failure semantics, and compatibility (FR-02)

- `Contract` is the app-wide handshake: `APP_ID = 'flz_organization'`,
  `VERSION = '1.0'`, and `supports($requestedVersion)` returns true only for
  exactly `1.0`; every other requested version fails closed.
- Every public V1 contract object (snapshots and event identities) exposes
  `contractVersion()` and reports exactly `Contract::VERSION`. Consumers treat a
  mismatch as `UNKNOWN`/empty, never as usable data.
- Failure semantics are fail-closed: a missing or incompatible provider yields
  empty results or an explicit `unavailable`/`invalid` state — never rights,
  never fallback data, never a second data source. Event contracts without
  listeners stay empty. Manipulated or malformed inputs are rejected with
  `InvalidArgumentException`.
- V1 changes are additive only (ADR 0005): existing fields, keys, and methods
  remain; new fields may be appended. A breaking semantic or type change
  requires a new major public namespace and consumer migration.
- Provider- and consumer-side contract tests per contract live in
  `tests/Contract/` (`PublicApiV1HandshakeContractTest` plus one file per
  contract), wired into `tests/suite.php`.

## Organization and authorization

`OrganizationSnapshotService::snapshot()` returns semantic role and area
group mappings, the complete validated definition needed for ordering and
presentation, plus named organization identity groups without member lists.
The stable identity key `works_council_member` resolves the canonical
works-council membership group used by authorized consumers. Invalid
configuration returns `valid=false` with all mappings empty; missing,
duplicate, or malformed identity groups invalidate the whole snapshot.

`OrganizationAuthorizationService::canManage()` evaluates hierarchy, shared
areas, self-service, and configured peer groups for the stable scopes
`calendar.edit`, `vacation.edit`, and `vacation.approve`. It never interprets
native Nextcloud administration as a fachlich authorized bypass. Unknown
scopes are invalid; invalid provider state denies. `peerGroups()` exposes only
the enabled group IDs for one of these stable scopes.

## Calendar

`CalendarContextProvider` exposes country, ISO-3166-2 subdivision, and the
organization IANA timezone; the timezone always equals the instance timezone
from the Nextcloud system settings (`config.php` `timezone`, fallback UTC) and
applies across all apps. `HolidayCalendarProvider` exposes public holiday
dates, labels and inclusive periods plus explicit cache status. `stale` remains usable with a visible
freshness limitation; `unavailable` is not usable.

`HolidayCalendarSnapshot::toArray()` serializes a `context` object with
`timezone`, `countryCode`, and `subdivisionCode` (ISO 3166-2), sourced from
the stored organization calendar context, so consumers need no hardcoded
region labels. The flat `timezone` key remains for existing V1 consumers.
`HolidayCalendarSnapshot::fromArray()` parses the payload and falls back to
`DE` / `DE-BE` for legacy payloads without a `context` field; this addition is
backward compatible and V1 remains V1.

## Events

The public event identities are `AbsenceEmployeeDiscoveryEvent`,
`AbsenceQueryEvent`, `ScheduleConflictQueryEvent`,
`IntegrationCapabilityQueryEvent`, and `OrganizationRoleUsageQueryEvent`,
with their immutable value objects.
Intervals are half-open. Providers may contribute only requested UIDs,
overlapping intervals, non-self conflict sources, and requested capability
keys. No listener is a valid standalone result. Capability availability never
grants permission.

### OrganizationRoleUsageQueryEvent (Rollenschlüssel-Sperre)

`OrganizationRoleUsageQueryEvent` (contract version `1.0`) asks all enabled
apps which organization role keys their app logic persists (AppConfig
permission assignments, database rows, or hardcoded mappings). Providers call
`provideUsedRoleKeys(string $providerAppId, array $roleKeys)`; the aggregated
`usedRoleKeys()` map (roleKey => sorted provider app IDs) drives the admin UI
and the server-side lock: flz_organization renders a used role key disabled
and rejects renaming/reassigning it with HTTP 400 naming the provider apps.

**Provider obligation (binding for every FLZ/BR app):** any app that
persists organization role keys in its own logic MUST register an
`IEventListener` for `OrganizationRoleUsageQueryEvent` in its
`AppInfo\Application::register()` — unconditionally (no `class_exists` guard:
during app boot the provider autoloader may not be registered yet, a guard would
lose the listener permanently; standalone the event is never dispatched and the
listener checks via `instanceof`) — and report exactly the persisted keys — including defaults that apply when nothing was stored yet.
Without any listener the query is empty (fail-closed: nothing is locked), so
an unreported key can be renamed and silently deactivates the consuming app's
permissions. The event never grants rights; it only restricts editing.

