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

// Fachliche Invariante: Der Struktur-Autosave (Hierarchie-Kanten, visuelle
// Diagrammreihenfolge, Bereiche, Teams) läuft über denselben serverseitigen Pfad
// wie der Formular-Submit (resolveNewGroups, normalizeRoleKeys, Vollvalidierung
// inkl. Zyklusprüfung, applyGroupRenames, Persistieren). Ungültige Eingaben
// (Zyklus, unbekannte Rollen-/Bereichsreferenzen, ungültige Diagrammknoten)
// werden abgelehnt, ohne etwas zu persistieren.
// Ebene: Execution-Test gegen OrganizationAdminService mit Fakes.
// Beweist: Persistenz der vier Sektionen, Negativfälle. Beweist nicht: HTTP/CSRF
// (Contract-Test), UI-Verhalten (JS-Tests).

function makeStructureService(FakeGroupManager $groups, FakeAppConfig &$config): OrganizationAdminService {
    $config = new FakeAppConfig();
    $organization = new OrganizationSettingsService($config);
    $calendar = new CalendarContextSettingsService($config, new FakeSystemConfig());
    $authorization = new AuthorizationSettingsService($config, $organization);
    return new OrganizationAdminService($organization, $calendar, $authorization, $groups);
}

function structureFixture(): array {
    return OrganizationDefinition::defaults()->toArray();
}

$groups = new FakeGroupManager(['GF-AS', 'PDL', 'BL', 'Bereich-Nordost']);
$service = makeStructureService($groups, $config);
$service->saveOrganizationDefinition(structureFixture());

// Test 1 (positiv): Hierarchiekante hinzufügen und persistiert lesen.
$hierarchy = structureFixture()['hierarchy'];
$hierarchy['gf_as'][] = 'it';
$r = $service->updateStructure($hierarchy, [], structureFixture()['areas'], structureFixture()['organizationTeams']);
assertSame(true, $r['success'], 'Adding a hierarchy edge must succeed: ' . json_encode($r['errors'] ?? []));
assertTrue(in_array('it', $service->getOrganizationDefinition()->toArray()['hierarchy']['gf_as'], true), 'The new edge must be persisted.');

// Test 2 (positiv): Hierarchiekante entfernen.
$hierarchy = $service->getOrganizationDefinition()->toArray()['hierarchy'];
$hierarchy['gf_as'] = array_values(array_filter($hierarchy['gf_as'], static fn($t) => $t !== 'it'));
$r = $service->updateStructure($hierarchy, [], structureFixture()['areas'], structureFixture()['organizationTeams']);
assertSame(true, $r['success'], 'Removing a hierarchy edge must succeed.');
assertTrue(!in_array('it', $service->getOrganizationDefinition()->toArray()['hierarchy']['gf_as'] ?? [], true), 'The removed edge must not be persisted.');

// Test 3 (negativ): Zyklus wird abgelehnt und nichts persistiert.
$before = $service->getOrganizationDefinition()->toArray();
$cycle = $before['hierarchy'];
$cycle['pdl'] = ['gf_as']; // gf_as => pdl existiert bereits -> echter Zyklus
$r = $service->updateStructure($cycle, [], $before['areas'], $before['organizationTeams']);
assertSame(false, $r['success'], 'A hierarchy cycle must be rejected.');
assertTrue(count($r['errors']) > 0, 'A rejected cycle must return an error message.');
assertSame($before, $service->getOrganizationDefinition()->toArray(), 'A rejected cycle must not change the persisted definition.');

// Test 4 (negativ): Unbekannte Rolle in der Hierarchie wird abgelehnt.
$bad = $before['hierarchy'];
$bad['gf_as'][] = 'unbekannte_rolle';
$r = $service->updateStructure($bad, [], $before['areas'], $before['organizationTeams']);
assertSame(false, $r['success'], 'An unknown role reference must be rejected.');
assertSame($before, $service->getOrganizationDefinition()->toArray(), 'A rejected reference must not change the persisted definition.');

// Test 5 (positiv): diagramOrder mit gültigen Knoten (Rolle und rolle::bereich).
$order = ['gf_as', 'pdl', 'staff_hr', 'office::northeast', 'office::west'];
$r = $service->updateStructure($before['hierarchy'], $order, $before['areas'], $before['organizationTeams']);
assertSame(true, $r['success'], 'A valid diagramOrder must succeed: ' . json_encode($r['errors'] ?? []));
assertSame($order, $service->getOrganizationDefinition()->toArray()['diagramOrder'], 'The diagramOrder must be persisted.');

// Test 6 (negativ): Ungültiger Diagrammknoten wird abgelehnt.
$r = $service->updateStructure($before['hierarchy'], ['gf_as', 'ungueltiger::knoten::x'], $before['areas'], $before['organizationTeams']);
assertSame(false, $r['success'], 'An invalid diagram node must be rejected.');
assertSame($order, $service->getOrganizationDefinition()->toArray()['diagramOrder'], 'A rejected diagramOrder must not change the persisted order.');

// Test 7 (positiv): Bereich umbenennen (label) und sortOrder ändern.
$areas = $before['areas'];
$areas['northeast']['label'] = 'Nordost neu';
$areas['northeast']['sortOrder'] = 5;
$r = $service->updateStructure($before['hierarchy'], $order, $areas, $before['organizationTeams']);
assertSame(true, $r['success'], 'Renaming an area must succeed.');
$persistedAreas = $service->getOrganizationDefinition()->toArray()['areas'];
assertSame('Nordost neu', $persistedAreas['northeast']['label'], 'The area label must be persisted.');
assertSame(5, $persistedAreas['northeast']['sortOrder'], 'The area sortOrder must be persisted.');

// Test 8 (positiv): Team hinzufügen.
$teams = $before['organizationTeams'];
$teams[] = ['id' => 'qualitaet', 'label' => 'Qualitätsmanagement', 'roles' => ['staff_qmb'], 'areas' => [], 'sortOrder' => 90];
$r = $service->updateStructure($before['hierarchy'], $order, $areas, $teams);
assertSame(true, $r['success'], 'Adding a team must succeed: ' . json_encode($r['errors'] ?? []));
$persistedTeams = $service->getOrganizationDefinition()->toArray()['organizationTeams'];
assertSame('qualitaet', $persistedTeams[count($persistedTeams) - 1]['id'], 'The new team must be persisted.');

// Test 9 (negativ): Team mit unbekanntem Bereich wird abgelehnt.
$badTeams = $teams;
$badTeams[] = ['id' => 'falsch', 'label' => 'Falsch', 'roles' => ['it'], 'areas' => ['unbekannter_bereich'], 'sortOrder' => 100];
$r = $service->updateStructure($before['hierarchy'], $order, $areas, $badTeams);
assertSame(false, $r['success'], 'A team with an unknown area must be rejected.');
assertSame('qualitaet', $service->getOrganizationDefinition()->toArray()['organizationTeams'][count($service->getOrganizationDefinition()->toArray()['organizationTeams']) - 1]['id'], 'A rejected team must not be persisted.');

// Test 10 (negativ): Team mit doppelter ID wird abgelehnt.
$dupTeams = $teams;
$dupTeams[] = ['id' => 'qualitaet', 'label' => 'Duplikat', 'roles' => ['it'], 'areas' => [], 'sortOrder' => 100];
$r = $service->updateStructure($before['hierarchy'], $order, $areas, $dupTeams);
assertSame(false, $r['success'], 'A duplicate team id must be rejected.');

// Test 11 (positiv): Rollen bleiben unangetastet (Struktur-Autosave ändert keine Rollenfelder).
assertSame($before['roles'], $service->getOrganizationDefinition()->toArray()['roles'], 'Structure autosave must not touch roles.');

// Test 12 (positiv): Team ohne areas/roles-Schlüssel (urlencoded-POST kann leere
// Listen nicht übertragen — fehlende Params bedeuten leere Liste) wird gespeichert.
$current = $service->getOrganizationDefinition()->toArray();
$noLists = $current['organizationTeams'];
foreach ($noLists as $i => $team) {
    unset($noLists[$i]['areas']);
}
$r = $service->updateStructure($current['hierarchy'], $order, $current['areas'], $noLists);
assertSame(true, $r['success'], 'Teams without areas key (empty list via urlencoded) must succeed: ' . json_encode($r['errors'] ?? []));
$persistedTeams = $service->getOrganizationDefinition()->toArray()['organizationTeams'];
foreach ($persistedTeams as $team) {
    assertSame([], $team['areas'], 'A team without areas key must persist with an empty area list.');
    assertTrue(is_array($team['roles']) && count($team['roles']) > 0, 'Roles must remain untouched.');
}

// Test 13 (positiv): roleOrder (visuelle Lesefolge links oben zeilenweise nach rechts unten)
// setzt ausschließlich die sortOrder der Rollen (10, 20, 30, ...), alle übrigen Felder bleiben.
$current = $service->getOrganizationDefinition()->toArray();
$roleOrder = ['pdl', 'gf_as', 'staff_hr'];
$rolesBefore = $current['roles'];
$r = $service->updateStructure($current['hierarchy'], $current['diagramOrder'], $current['areas'], $current['organizationTeams'], $roleOrder);
assertSame(true, $r['success'], 'A valid roleOrder must succeed: ' . json_encode($r['errors'] ?? []));
$rolesAfter = $service->getOrganizationDefinition()->toArray()['roles'];
assertSame(10, $rolesAfter['pdl']['sortOrder'], 'First role in reading order must get sortOrder 10.');
assertSame(20, $rolesAfter['gf_as']['sortOrder'], 'Second role in reading order must get sortOrder 20.');
assertSame(30, $rolesAfter['staff_hr']['sortOrder'], 'Third role in reading order must get sortOrder 30.');
foreach ($rolesAfter as $key => $role) {
    $copy = $rolesBefore[$key];
    unset($copy['sortOrder'], $role['sortOrder']);
    assertSame($copy, $role, "Role {$key} must stay untouched apart from sortOrder.");
}

// Test 14 (negativ): roleOrder mit unbekannter Rolle oder Duplikat wird abgelehnt, nichts persistiert.
$before2 = $service->getOrganizationDefinition()->toArray();
$r = $service->updateStructure($before2['hierarchy'], $before2['diagramOrder'], $before2['areas'], $before2['organizationTeams'], ['pdl', 'ghost']);
assertSame(false, $r['success'], 'A roleOrder with an unknown role must be rejected.');
$r = $service->updateStructure($before2['hierarchy'], $before2['diagramOrder'], $before2['areas'], $before2['organizationTeams'], ['pdl', 'pdl']);
assertSame(false, $r['success'], 'A roleOrder with duplicates must be rejected.');
assertSame($before2, $service->getOrganizationDefinition()->toArray(), 'A rejected roleOrder must not change the persisted definition.');

// Test 15 (positiv): diagramPositions (freie 2D-Positionen, v7) werden persistiert.
$current = $service->getOrganizationDefinition()->toArray();
$positions = ['gf_as' => ['x' => 40, 'y' => 20], 'pdl' => ['x' => 300, 'y' => 260], 'office::northeast' => ['x' => 10, 'y' => 500]];
$r = $service->updateStructure($current['hierarchy'], $current['diagramOrder'], $current['areas'], $current['organizationTeams'], [], $positions);
assertSame(true, $r['success'], 'Valid diagramPositions must succeed: ' . json_encode($r['errors'] ?? []));
assertSame($positions, $service->getOrganizationDefinition()->toArray()['diagramPositions'], 'diagramPositions must be persisted.');

// Test 16 (negativ): unbekannter Positions-Knoten wird abgelehnt, nichts persistiert.
$before3 = $service->getOrganizationDefinition()->toArray();
$r = $service->updateStructure($before3['hierarchy'], $before3['diagramOrder'], $before3['areas'], $before3['organizationTeams'], [], ['ghost::x' => ['x' => 1, 'y' => 1]]);
assertSame(false, $r['success'], 'An unknown position node must be rejected.');
assertSame($before3, $service->getOrganizationDefinition()->toArray(), 'A rejected diagramPositions payload must not change the persisted definition.');

// Test 17 (positiv): leeres diagramPositions-Array erhält den bisherigen Stand
// (urlencoded-POSTs können eine leere Map nicht übertragen — fehlender Param = unverändert).
$current = $service->getOrganizationDefinition()->toArray();
$r = $service->updateStructure($current['hierarchy'], $current['diagramOrder'], $current['areas'], $current['organizationTeams'], [], []);
assertSame(true, $r['success'], 'Empty diagramPositions must succeed.');
assertSame($positions, $service->getOrganizationDefinition()->toArray()['diagramPositions'], 'Empty diagramPositions must preserve the persisted positions.');
