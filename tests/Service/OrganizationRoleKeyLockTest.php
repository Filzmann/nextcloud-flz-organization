<?php

declare(strict_types=1);

namespace OCA\FlzOrganization\Tests\Service;

use OCA\FlzOrganization\Calendar\CalendarContextSettingsService;
use OCA\FlzOrganization\Organization\AuthorizationSettingsService;
use OCA\FlzOrganization\Organization\OrganizationDefinition;
use OCA\FlzOrganization\Organization\OrganizationSettingsService;
use OCA\FlzOrganization\PublicApi\V1\OrganizationRoleUsageQueryEvent;
use OCA\FlzOrganization\Service\OrganizationAdminService;
use OCA\FlzOrganization\Tests\FakeAppConfig;
use OCA\FlzOrganization\Tests\FakeGroupManager;
use OCA\FlzOrganization\Tests\FakeSystemConfig;
use OCA\FlzOrganization\Tests\ListenerEventDispatcher;

// Fachliche Invariante: Rollenschlüssel, die Fachapp-Logik persistiert verwendet
// (gemeldet per OrganizationRoleUsageQueryEvent), dürfen nicht umbenannt/neu vergeben
// werden — serverseitig durchgesetzt im zentralen normalizeRoleKeys-Pfad UND in
// addRole. Nicht verwendete Schlüssel bleiben änderbar. Ohne Dispatcher/Listener
// ist die Menge leer (fail-closed, Sperre greift nicht).
// Ebene: Execution-Test gegen OrganizationAdminService mit ListenerEventDispatcher.
// Beweist: Sperre im Autosave- und Formularpfad, addRole-Sperre, Negativfälle.
// Beweist nicht: UI-Sperre (disabled im Template, siehe AdminControllerTest + DDEV-Smoke).

function makeLockService(FakeGroupManager $groups, FakeAppConfig &$config, ?ListenerEventDispatcher $dispatcher): OrganizationAdminService {
    $config = new FakeAppConfig();
    $organization = new OrganizationSettingsService($config);
    $calendar = new CalendarContextSettingsService($config, new FakeSystemConfig());
    $authorization = new AuthorizationSettingsService($config, $organization);
    return new OrganizationAdminService($organization, $calendar, $authorization, $groups, null, $dispatcher);
}

// Basis: valide Definition; flz_akut meldet 'gf_as' als verwendet.
$groups = new FakeGroupManager(['GF-AS', 'IT']);
$dispatcher = new ListenerEventDispatcher();
$dispatcher->listeners[] = static function (object $event): void {
    if ($event instanceof OrganizationRoleUsageQueryEvent) {
        $event->provideUsedRoleKeys('flz_akut', ['gf_as', 'stale_key']);
    }
};
$service = makeLockService($groups, $config, $dispatcher);
$service->saveOrganizationDefinition(OrganizationDefinition::defaults()->toArray());

// Test 1: usedRoleKeys liefert die gemeldeten Schlüssel mit Provider.
assertSame(['gf_as' => ['flz_akut'], 'stale_key' => ['flz_akut']], $service->usedRoleKeys(), 'usedRoleKeys must return the reported map.');

// Test 2 (negativ): Autosave-Rename eines verwendeten Schlüssels wird abgelehnt, nichts persistiert.
$before = $service->getOrganizationDefinition()->toArray();
$r = $service->updateRoleField('gf_as', 'roleKey', 'gf_as_neu');
assertSame(false, $r['success'], 'Renaming a used role key must be rejected.');
assertTrue(str_contains($r['errors'][0] ?? '', 'flz_akut'), 'The error must name the using app.');
assertSame($before, $service->getOrganizationDefinition()->toArray(), 'A rejected rename must not persist anything.');

// Test 3 (positiv): Rename eines nicht verwendeten Schlüssels funktioniert weiterhin.
$r = $service->updateRoleField('staff_hr', 'roleKey', 'stab_hr_neu');
assertSame(true, $r['success'], 'Renaming an unused role key must still work.');
assertSame('stab_hr_neu', $r['roleKey'], 'The new key must be reported.');
assertTrue(isset($service->getOrganizationDefinition()->toArray()['roles']['stab_hr_neu']), 'The renamed role must be persisted under the new key.');

// Test 4 (negativ): Formularpfad (saveOrganizationDefinition) sperrt ebenfalls.
$data = $service->getOrganizationDefinition()->toArray();
$data['roles']['pdl']['roleKey'] = 'pdl_umbenannt'; // pdl ist nicht verwendet — okay
$data['roles']['gf_as']['roleKey'] = 'gf_as_geaendert'; // verwendet — Sperre
$r = $service->saveOrganizationDefinition($data);
assertSame(false, $r['success'], 'The full save path must reject renaming a used role key.');
assertTrue(!isset($service->getOrganizationDefinition()->toArray()['roles']['gf_as_geaendert']), 'Nothing must be persisted on rejection.');

// Test 5 (negativ): addRole darf einen von App-Logik verwendeten (Stale-)Schlüssel nicht neu vergeben.
$r = $service->addRole('stale_key', 'Neu', '', 'new:Neu-X');
assertSame(false, $r['success'], 'addRole with a used (stale) role key must be rejected.');
assertTrue(str_contains($r['errors'][0] ?? '', 'flz_akut'), 'The addRole error must name the using app.');

// Test 6 (positiv): addRole mit nicht verwendeten Schlüssel funktioniert.
$r = $service->addRole('neu_rolle', 'Neu', '', 'new:Neu-Y');
assertSame(true, $r['success'], 'addRole with an unused key must succeed.');

// Test 7 (fail-closed): ohne Dispatcher ist die Sperre inaktiv.
$configNoDispatcher = new FakeAppConfig();
$serviceNoDispatcher = makeLockService($groups, $configNoDispatcher, null);
$serviceNoDispatcher->saveOrganizationDefinition(OrganizationDefinition::defaults()->toArray());
assertSame([], $serviceNoDispatcher->usedRoleKeys(), 'Without a dispatcher the usage map must be empty.');
$r = $serviceNoDispatcher->updateRoleField('gf_as', 'roleKey', 'gf_as_frei');
assertSame(true, $r['success'], 'Without a dispatcher a rename must succeed (fail-closed, no false lock).');
