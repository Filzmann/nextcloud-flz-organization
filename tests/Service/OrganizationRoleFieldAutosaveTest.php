<?php

declare(strict_types=1);

namespace OCA\FlzOrganization\Tests\Service;

use OCA\FlzOrganization\Calendar\CalendarContextSettingsService;
use OCA\FlzOrganization\Organization\AuthorizationSettingsService;
use OCA\FlzOrganization\Organization\OrganizationDefinition;
use OCA\FlzOrganization\Organization\OrganizationSettingsService;
use OCA\FlzOrganization\Service\OrganizationAdminService;
use OCA\FlzOrganization\Tests\FakeAppConfig;
use OCA\FlzOrganization\Tests\FakeGroupManager;
use OCA\FlzOrganization\Tests\FakeSystemConfig;

// Fachliche Invariante: Autosave einzelner Rollenfelder (Fokus-out) und der
// Sortierreihenfolge (Drag'n'Drop) läuft über denselben serverseitigen Pfad wie der
// Formular-Submit (resolveNewGroups, normalizeRoleKeys, Validierung, applyGroupRenames,
// Persistieren). Erlaubte Felder sind whitelist-geschützt; unbekannte Rollen/Schlüssel/
// Felder werden abgelehnt, ohne etwas zu persistieren. Gruppen-Umbenennung (groupDisplayName)
// benennt nur den Anzeigenamen um, nie die GID.
// Ebene: Execution-Test gegen OrganizationAdminService mit FakeGroupManager/FakeAppConfig.
// Beweist: Feld-Whitelist, Persistenz, Negativfälle. Beweist nicht: HTTP/CSRF (Contract-Test).

function makeAutosaveService(FakeGroupManager $groups, FakeAppConfig &$config): OrganizationAdminService {
    $config = new FakeAppConfig();
    $organization = new OrganizationSettingsService($config);
    $calendar = new CalendarContextSettingsService($config, new FakeSystemConfig());
    $authorization = new AuthorizationSettingsService($config, $organization);
    return new OrganizationAdminService($organization, $calendar, $authorization, $groups);
}

// Basis: valide Definition persistieren.
$groups = new FakeGroupManager(['GF-AS', 'Buero', 'Leitung-X']);
$service = makeAutosaveService($groups, $config);
$base = OrganizationDefinition::defaults()->toArray();
$service->saveOrganizationDefinition($base);

// Test 1 (positiv): label per Autosave ändern.
$r = $service->updateRoleField('gf_as', 'label', 'Geschäftsführung Assistenz neu');
assertSame(true, $r['success'], 'Label-Autosave must succeed.');
assertSame('Geschäftsführung Assistenz neu', $service->getOrganizationDefinition()->toArray()['roles']['gf_as']['label'], 'The label must be persisted.');

// Test 2 (positiv): shortLabel per Autosave ändern.
$r = $service->updateRoleField('gf_as', 'shortLabel', 'GF-AS*');
assertSame(true, $r['success'], 'shortLabel-Autosave must succeed.');
assertSame('GF-AS*', $service->getOrganizationDefinition()->toArray()['roles']['gf_as']['shortLabel'], 'The shortLabel must be persisted.');

// Test 3 (positiv): groupId auf vorhandene Gruppe ändern.
$r = $service->updateRoleField('gf_as', 'groupId', 'Leitung-X');
assertSame(true, $r['success'], 'groupId-Autosave must succeed.');
assertSame('Leitung-X', $service->getOrganizationDefinition()->toArray()['roles']['gf_as']['groupId'], 'The groupId must be persisted.');

// Test 4 (positiv): groupDisplayName benennt die Gruppe um (GID bleibt).
$r = $service->updateRoleField('gf_as', 'groupDisplayName', 'GF Assistenz');
assertSame(true, $r['success'], 'groupDisplayName-Autosave must succeed.');
assertSame('GF Assistenz', $groups->groups['Leitung-X']->getDisplayName(), 'The group display name must be renamed.');
assertSame('Leitung-X', $service->getOrganizationDefinition()->toArray()['roles']['gf_as']['groupId'], 'The group ID must stay stable.');

// Test 5 (positiv): roleKey umbenennen — Referenzen werden migriert, neuer Schlüssel wird gemeldet.
$r = $service->updateRoleField('gf_as', 'roleKey', 'gf_as_neu');
assertSame(true, $r['success'], 'roleKey-Autosave must succeed.');
assertSame('gf_as_neu', $r['roleKey'] ?? null, 'The new role key must be returned.');
$saved = $service->getOrganizationDefinition()->toArray();
assertTrue(isset($saved['roles']['gf_as_neu']) && !isset($saved['roles']['gf_as']), 'The role must be persisted under the new key.');
assertSame([], array_values(array_filter($saved['hierarchy']['gf_as_neu'] ?? [], static fn($t) => $t === 'gf_as')), 'No hierarchy target may keep the old key.');

// Test 6 (positiv): order-Liste (Drag'n'Drop) sortiert die Rollen neu.
$r = $service->updateRoleField('', 'order', '', ['pfk', 'gf_as_neu', 'pdl']);
assertSame(true, $r['success'], 'order-Autosave must succeed.');
$roles = $service->getOrganizationDefinition()->toArray()['roles'];
assertSame(10, $roles['pfk']['sortOrder'], 'First order entry must get sortOrder 10.');
assertSame(20, $roles['gf_as_neu']['sortOrder'], 'Second order entry must get sortOrder 20.');
assertSame(30, $roles['pdl']['sortOrder'], 'Third order entry must get sortOrder 30.');

// Test 7 (negativ): leeres label wird abgelehnt, nichts persistiert.
$before = $service->getOrganizationDefinition()->toArray();
$r = $service->updateRoleField('pdl', 'label', '   ');
assertSame(false, $r['success'], 'An empty label must be rejected.');
assertSame($before, $service->getOrganizationDefinition()->toArray(), 'A rejected autosave must not change the persisted definition.');

// Test 8 (negativ): unbekannter Rollen-Schlüssel.
$r = $service->updateRoleField('ghost', 'label', 'X');
assertSame(false, $r['success'], 'An unknown role key must be rejected.');

// Test 9 (negativ): unbekanntes Feld (Whitelist — Bool-Flags sind seit dem Organigramm-Overlay erlaubt).
$r = $service->updateRoleField('pdl', 'sortOrder', '999');
assertSame(false, $r['success'], 'A non-whitelisted field must be rejected.');
assertSame($before, $service->getOrganizationDefinition()->toArray(), 'A rejected field must not change the persisted definition.');

// Test 10 (negativ): order mit unbekanntem Schlüssel oder Duplikat.
$r = $service->updateRoleField('', 'order', '', ['pdl', 'ghost']);
assertSame(false, $r['success'], 'An order list with unknown keys must be rejected.');
$r = $service->updateRoleField('', 'order', '', ['pdl', 'pdl']);
assertSame(false, $r['success'], 'An order list with duplicates must be rejected.');

// Test 11 (positiv): Bool-Flag per Autosave setzen (Organigramm-Overlay).
$r = $service->updateRoleField('pdl', 'areaScoped', '1');
assertSame(true, $r['success'], 'Setting a bool flag must succeed: ' . json_encode($r['errors'] ?? []));
assertSame(true, $service->getOrganizationDefinition()->toArray()['roles']['pdl']['areaScoped'], 'The bool flag must be persisted as true.');
$r = $service->updateRoleField('pdl', 'areaScoped', '0');
assertSame(true, $r['success'], 'Clearing a bool flag must succeed.');
assertSame(false, $service->getOrganizationDefinition()->toArray()['roles']['pdl']['areaScoped'], 'The bool flag must be persisted as false.');

// Test 12 (negativ): Bool-Flag mit ungültigem Wert wird abgelehnt.
$r = $service->updateRoleField('pdl', 'peerEnabled', 'vielleicht');
assertSame(false, $r['success'], 'A bool flag with a non-boolean value must be rejected.');
