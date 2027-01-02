<?php

declare(strict_types=1);

// FR-02 contract handshake for flz_organization: provider-side Contract class plus a
// consumer-side simulation of the documented activation -> class_exists -> supports()
// sequence, and the minimal final V1 surface.
// Ebene: Contract-Test. Beweist: Handshake-Semantik, fail-closed bei fehlendem oder
// inkompatiblem Provider, Versionskonsistenz aller öffentlichen V1-Vertragsobjekte.
// Beweist nicht: echtes Nextcloud-Container-/Aktivierungs-Handling (siehe DDEV-Matrix in ROADMAP).

namespace OCP\App {
    if (!interface_exists(IAppManager::class)) { interface IAppManager { /** @return list<string> */ public function getEnabledApps(): array; public function getAppVersion(string $appId, bool $useCache = true): string; } }
}

namespace {

use OCA\FlzOrganization\PublicApi\V1\AbsenceEmployeeDiscoveryEvent;
use OCA\FlzOrganization\PublicApi\V1\AbsenceQueryEvent;
use OCA\FlzOrganization\PublicApi\V1\CalendarContextSnapshot;
use OCA\FlzOrganization\PublicApi\V1\Contract;
use OCA\FlzOrganization\PublicApi\V1\HolidayCalendarSnapshot;
use OCA\FlzOrganization\PublicApi\V1\IntegrationCapabilityQueryEvent;
use OCA\FlzOrganization\PublicApi\V1\OrganizationRoleUsageQueryEvent;
use OCA\FlzOrganization\PublicApi\V1\OrganizationSnapshot;
use OCA\FlzOrganization\PublicApi\V1\ScheduleConflictQueryEvent;

// --- Provider-Seite: stabile Identität und Versions-Handshake ---
assertSame('flz_organization', Contract::APP_ID, 'The provider app ID must stay stable for consumers.');
assertSame('1.0', Contract::VERSION, 'The public contract version must remain 1.0 within V1.');
assertTrue(Contract::supports('1.0'), 'The provider must support its advertised V1 version.');
foreach (['2.0', '1.1', '0.9', '1.0.0', ''] as $unsupported) {
    assertTrue(!Contract::supports($unsupported), "Unsupported requested version '{$unsupported}' must fail closed.");
}

// --- Consumer-Seite: Aktivierung -> class_exists -> supports; fail-closed leer/UNKNOWN ---
$resolveContract = static function (array $enabledApps, string $contractClass, string $requestedVersion): array {
    if (!in_array(Contract::APP_ID, $enabledApps, true)) {
        return ['status' => 'MISSING', 'contract' => null];
    }
    if (!class_exists($contractClass) || !method_exists($contractClass, 'supports') || !$contractClass::supports($requestedVersion)) {
        return ['status' => 'INCOMPATIBLE', 'contract' => null];
    }
    return ['status' => 'OK', 'contract' => $contractClass];
};

$enabled = ['flz_organization', 'flzcalendar'];
assertSame('OK', $resolveContract($enabled, Contract::class, '1.0')['status'], 'An enabled, compatible provider must resolve.');
$missing = $resolveContract(['flzcalendar'], Contract::class, '1.0');
assertSame('MISSING', $missing['status'], 'A disabled provider must be reported MISSING without fatal error.');
assertSame(null, $missing['contract'], 'MISSING must never resolve a contract object (no fallback data source).');
assertSame('INCOMPATIBLE', $resolveContract($enabled, 'OCA\\FlzOrganization\\PublicApi\\V2\\Contract', '1.0')['status'], 'A missing contract class must be INCOMPATIBLE.');
$incompatible = $resolveContract($enabled, Contract::class, '2.0');
assertSame('INCOMPATIBLE', $incompatible['status'], 'An unsupported requested version must fail closed as INCOMPATIBLE.');
assertSame(null, $incompatible['contract'], 'INCOMPATIBLE must never resolve a contract object.');

// --- Versionskonsistenz: jedes öffentliche V1-Vertragsobjekt meldet contractVersion() === Contract::VERSION ---
$start = new DateTimeImmutable('2027-02-01T00:00:00+00:00');
$end = new DateTimeImmutable('2027-02-08T00:00:00+00:00');
$versionedContracts = [
    'OrganizationSnapshot' => new OrganizationSnapshot(false, 1, [], []),
    'CalendarContextSnapshot' => new CalendarContextSnapshot('DE', 'DE-BE', 'Europe/Berlin'),
    'HolidayCalendarSnapshot' => new HolidayCalendarSnapshot(2027, 'Europe/Berlin', 'unavailable', [], null),
    'AbsenceQueryEvent' => new AbsenceQueryEvent($start, $end, ['u1']),
    'AbsenceEmployeeDiscoveryEvent' => new AbsenceEmployeeDiscoveryEvent($start, $end),
    'ScheduleConflictQueryEvent' => new ScheduleConflictQueryEvent('u1', $start, $end),
    'IntegrationCapabilityQueryEvent' => new IntegrationCapabilityQueryEvent(['absence.read']),
    'OrganizationRoleUsageQueryEvent' => new OrganizationRoleUsageQueryEvent(),
];
foreach ($versionedContracts as $name => $instance) {
    assertTrue(method_exists($instance, 'contractVersion'), "{$name} must expose contractVersion() for the per-contract V1 handshake.");
    assertSame(Contract::VERSION, $instance->contractVersion(), "{$name} must advertise the app-wide V1 contract version.");
}

// --- Minimale öffentliche V1-Grenze: exakt die dokumentierten Vertragsklassen, alle final ---
$expected = [
    'AbsenceEmployeeDiscoveryEvent',
    'AbsenceInterval',
    'AbsenceQueryEvent',
    'AuthorizationChangeService',
    'CalendarContextProvider',
    'CalendarContextSnapshot',
    'Contract',
    'HolidayCalendarProvider',
    'HolidayCalendarSnapshot',
    'IntegrationCapabilities',
    'IntegrationCapabilityQueryEvent',
    'OrganizationAuthorizationService',
    'OrganizationRoleUsageQueryEvent',
    'OrganizationSnapshot',
    'OrganizationSnapshotService',
    'ScheduleConflict',
    'ScheduleConflictQueryEvent',
];
$files = glob(dirname(__DIR__, 2) . '/lib/PublicApi/V1/*.php') ?: [];
$actual = array_map(static fn(string $file): string => basename($file, '.php'), $files);
sort($expected);
sort($actual);
assertSame($expected, $actual, 'The public V1 namespace must contain exactly the documented contract classes (minimal boundary, no second data source).');
foreach ($actual as $name) {
    $class = 'OCA\\FlzOrganization\\PublicApi\\V1\\' . $name;
    assertTrue((new ReflectionClass($class))->isFinal(), "{$class} must be final; V1 surface classes are immutable contracts.");
}

}
