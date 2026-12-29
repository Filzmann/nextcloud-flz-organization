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

// Fachliche Invariante: Rollen hinzufügen/löschen läuft über denselben
// serverseitigen Pfad wie der Formular-Submit. Hinzufügen generiert bei leerem
// Schlüssel einen eindeutigen Schlüssel (rolle_1, ...), hängt die Rolle hinten
// an (sortOrder max+10) und legt "new:"-Gruppen erst beim Speichern an.
// Löschen entfernt NUR die Rolle aus der Definition — die Nextcloud-Gruppe bleibt
// bestehen — und streicht alle Referenzen (Hierarchie, Teams, Diagramm). Fachlich
// erforderliche Rollen (z. B. pfk-Nachbarn eb, finance, payroll) sind löschgeschützt.
// Ebene: Execution-Test gegen OrganizationAdminService mit Fakes.
// Beweist: Anlegen/Löschen, Referenz-Entfernung, Gruppenerhalt, Negativfälle.
// Beweist nicht: HTTP/CSRF (Contract-Test), UI.

function makeAddDeleteService(FakeGroupManager $groups, FakeAppConfig &$config): OrganizationAdminService {
    $config = new FakeAppConfig();
    $organization = new OrganizationSettingsService($config);
    $calendar = new CalendarContextSettingsService($config, new FakeSystemConfig());
    $authorization = new AuthorizationSettingsService($config, $organization);
    return new OrganizationAdminService($organization, $calendar, $authorization, $groups);
}

// Basis: valide Definition mit Hierarchie-/Team-/Diagramm-Referenzen auf 'it'.
$groups = new FakeGroupManager(['GF-AS', 'IT', 'Buero', 'Bereich-Nordost']);
$service = makeAddDeleteService($groups, $config);
$base = OrganizationDefinition::defaults()->toArray();
$service->saveOrganizationDefinition($base);
assertSame('IT', $service->getOrganizationDefinition()->toArray()['roles']['it']['groupId'], 'Precondition: role it is mapped to group IT.');

// Test 1 (positiv): Rolle mit leerem Schlüssel wird generiert (rolle_1) und hinten angehängt.
$r = $service->addRole('', 'Neue Rolle', '', 'new:Leitung-Neu');
assertSame(true, $r['success'], 'addRole must succeed.');
assertSame('rolle_1', $r['roleKey'], 'An empty role key must be generated as rolle_1.');
$roles = $service->getOrganizationDefinition()->toArray()['roles'];
assertSame('Neue Rolle', $roles['rolle_1']['label'], 'The label must be persisted.');
assertSame('Leitung-Neu', $roles['rolle_1']['groupId'], 'The resolved groupId must be persisted.');
assertTrue($groups->groupExists('Leitung-Neu'), 'The new: group must be created on save.');
assertSame(250, $roles['rolle_1']['sortOrder'], 'The new role must be appended with max sortOrder + 10.');

// Test 2 (positiv): Rolle mit Vorgabe-Schlüssel und "new:"-Gruppe — Gruppe wird erst beim Speichern angelegt.
assertTrue(!$groups->groupExists('Qualitaet'), 'Precondition: group Qualitaet does not exist yet.');
$r = $service->addRole('qm', 'Qualitätsmanagement', 'QM', 'new:Qualitaet');
assertSame(true, $r['success'], 'addRole with new: group must succeed.');
assertSame('qm', $r['roleKey'], 'The given role key must be used.');
assertTrue($groups->groupExists('Qualitaet'), 'The new: group must be created on save.');
assertSame('Qualitaet', $service->getOrganizationDefinition()->toArray()['roles']['qm']['groupId'], 'The resolved group ID must be persisted.');

// Test 3 (negativ): Doppelter Schlüssel wird abgelehnt.
$r = $service->addRole('qm', 'Duplikat', '', 'new:Duplikat');
assertSame(false, $r['success'], 'A duplicate role key must be rejected.');
assertTrue(($r['errors'] ?? []) !== [], 'A duplicate must carry an error message.');

// Test 4 (negativ): Ungültiger Schlüssel wird abgelehnt.
$r = $service->addRole('1ABC', 'Bad', '', 'new:Bad');
assertSame(false, $r['success'], 'An invalid role key must be rejected.');

// Test 5 (negativ): Leere Bezeichnung wird von der Validierung abgelehnt.
$r = $service->addRole('leer', '', '', 'new:Leer');
assertSame(false, $r['success'], 'An empty label must be rejected by validation.');

// Test 6 (positiv): Löschen entfernt die Rolle UND alle Referenzen, nicht aber die Nextcloud-Gruppe.
$data = $service->getOrganizationDefinition()->toArray();
assertTrue(in_array('it', $data['hierarchy']['assistant_gf_digi'] ?? [], true), 'Precondition: it is a hierarchy target.');
assertTrue(in_array('it', $data['organizationTeams'][5]['roles'] ?? [], true), 'Precondition: it is in team staff.');
$r = $service->deleteRole('it');
assertSame(true, $r['success'], 'deleteRole must succeed.');
$data = $service->getOrganizationDefinition()->toArray();
assertTrue(!isset($data['roles']['it']), 'The role must be removed from the definition.');
assertTrue(!in_array('it', $data['hierarchy']['assistant_gf_digi'] ?? [], true), 'The hierarchy reference must be removed.');
assertTrue(!in_array('it', $data['organizationTeams'][5]['roles'] ?? [], true), 'The team reference must be removed.');
assertTrue($groups->groupExists('IT'), 'The Nextcloud group must NOT be deleted.');

// Test 7 (negativ): Fachlich erforderliche Rolle ist löschgeschützt.
$r = $service->deleteRole('eb');
assertSame(false, $r['success'], 'A required role must not be deletable.');
assertTrue(isset($service->getOrganizationDefinition()->toArray()['roles']['eb']), 'A required role (eb) must still exist after a rejected delete.');

// Test 8 (negativ): Unbekannte Rolle wird abgelehnt.
$r = $service->deleteRole('gibt_es_nicht');
assertSame(false, $r['success'], 'Deleting an unknown role must be rejected.');

// Test 9 (positiv): Nach dem Löschen ist die Definition weiterhin valide und speicherbar.
$r = $service->updateRoleField('gf_as', 'label', 'GF-AS neu');
assertSame(true, $r['success'], 'The definition must stay valid and savable after a deletion.');
