<?php

declare(strict_types=1);

namespace OCA\FlzOrganization\Tests\Controller;

use OCA\FlzOrganization\Calendar\CalendarContext;
use OCA\FlzOrganization\Calendar\CalendarContextSettingsService;
use OCA\FlzOrganization\Controller\AdminController;
use OCA\FlzOrganization\Organization\AuthorizationSettingsService;
use OCA\FlzOrganization\Organization\OrganizationDefinition;
use OCA\FlzOrganization\Organization\OrganizationSettingsService;
use OCA\FlzOrganization\Service\DemoContentToggleService;
use OCA\FlzOrganization\Service\OrganizationAdminService;
use OCA\FlzOrganization\Service\OrganizationDemoPackService;
use OCA\FlzOrganization\Tests\FakeAppConfig;
use OCA\FlzOrganization\Tests\FakeAppManager;
use OCA\FlzOrganization\Tests\FakeSystemConfig;
use OCA\FlzOrganization\Tests\FakeTimeFactory;
use OCA\FlzOrganization\Tests\FakeUser;
use OCA\FlzOrganization\Tests\FakeUserManager;
use OCA\FlzOrganization\Tests\FakeUrlGenerator;
use OCA\FlzOrganization\Tests\FakeUserSession;
use OCA\FlzOrganization\Tests\RecordingEventDispatcher;
use OCA\FlzOrganization\Tests\RecordingLogger;
use OCA\FlzOrganization\Vendor\Filzmann\Shared\Service\DemoAccountProvisioningService;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IRequest;
use ReflectionClass;

// Fachliche Invariante: Der AdminController bleibt dünn und liefert für jede
// Admin-Aktion eine TemplateResponse der eigenen App mit dem korrekten
// Template; Schreibaktionen bleiben ohne gültige Daten wirkungslos.
// Ebene: Controller-Test mit echtem OrganizationAdminService und FakeAppConfig.
// Beweist: Template-Auswahl, App-ID, Parameterübergabe, Persistenz bzw.
// deren Ausbleiben bei Validierungsfehlern. Beweist nicht: HTTP-Routing,
// CSRF- oder Admin-Prüfung (siehe Contract/AdminRouteSecurityContractTest).

$request = new class implements IRequest {
    public array $params = [];
    public function getParam(string $key, mixed $default = null): mixed { return $this->params[$key] ?? $default; }
};

// IGroupManager-Fake für die Combobox-Optionen der Admin-Formulare.
$groupManager = new \OCA\FlzOrganization\Tests\FakeGroupManager(['EB', 'Buero', 'BR']);

$config = new FakeAppConfig();
$organizationSettings = new OrganizationSettingsService($config);
$calendarSettings = new CalendarContextSettingsService($config, new FakeSystemConfig());
$authorizationSettings = new AuthorizationSettingsService($config, $organizationSettings);
$adminService = new OrganizationAdminService($organizationSettings, $calendarSettings, $authorizationSettings);
$toggleService = new DemoContentToggleService(
    new FakeUserSession(new FakeUser('admin-test')),
    $groupManager,
    new RecordingEventDispatcher(),
    $config,
    new RecordingLogger(),
    new FakeTimeFactory(),
);
$demoPack = new OrganizationDemoPackService(
    new DemoAccountProvisioningService(new FakeUserManager(), $groupManager, $config),
    $organizationSettings,
    $config,
);
$controller = new AdminController($request, $adminService, $groupManager, $toggleService, $demoPack, new FakeUrlGenerator(), new FakeAppManager());

// Test 1: index liefert die Übersichtsseite der eigenen App mit Statusdaten.
$response = $controller->index();
assertTrue($response instanceof TemplateResponse, 'index() must return a TemplateResponse.');
assertSame('flz_organization', $response->getApp(), 'index() must render in the flz_organization app.');
assertSame('admin/index', $response->getTemplateName(), 'index() must use the admin/index template.');
assertTrue(isset($response->getParams()['status']['organization']), 'index() must pass the configuration status to the template.');
assertSame(false, $response->getParams()['demoContent']['active'] ?? null, 'index() must pass the systemwide demo-content state (default inactive).');
assertSame(false, $response->getParams()['demoContent']['canToggle'] ?? null, 'index() must pass canToggle=false for a non-DPO, non-admin actor without a DPO group.');
assertSame('Datenschutzbeauftragte', $response->getParams()['demoContent']['group'] ?? null, 'index() must pass the DPO group name.');
assertSame(false, $response->getParams()['demoContent']['dpoExists'] ?? null, 'index() must pass dpoExists=false when the DPO group does not exist.');
assertSame(false, $response->getParams()['demoPack']['active'] ?? null, 'index() must pass the own demo-pack state.');
assertSame('0.1.12', $response->getParams()['assetVersion'] ?? null, 'index() must pass the app version for versioned asset URLs (?v= cache buster).');

// Test 2: organizationForm liefert das Formular mit der persisted Definition.
$response = $controller->organizationForm();
assertSame('admin/organization-form', $response->getTemplateName(), 'organizationForm() must use the admin/organization-form template.');
assertSame('0.1.12', $response->getParams()['assetVersion'] ?? null, 'organizationForm() must pass the app version for versioned asset URLs (?v= cache buster).');
$expectedDefinition = OrganizationDefinition::defaults()->toArray();
uasort($expectedDefinition['roles'], static fn(array $a, array $b): int => (int)($a['sortOrder'] ?? 0) <=> (int)($b['sortOrder'] ?? 0));
assertSame(
    $expectedDefinition,
    $response->getParams()['definition'],
    'organizationForm() must pass the current definition with roles sorted by sortOrder (table view).'
);
// Combobox-Vertrag: Rollen-Gruppenzuordnung als serverseitig befüllte Combobox-Optionen.
$groupOptions = $response->getParams()['groupOptions'] ?? null;
assertTrue(is_array($groupOptions) && $groupOptions !== [], 'organizationForm() must pass groupOptions (Nextcloud groups) to the template.');
$optionById = array_column($groupOptions, null, 'groupId');
assertSame(['BR', 'Buero', 'EB'], array_slice(array_column($groupOptions, 'groupId'), 0, 3), 'Existing Nextcloud groups must be listed first, sorted.');
assertTrue(($optionById['EB']['exists'] ?? null) === true, 'Existing groups must be marked exists=true.');
assertTrue(isset($optionById['PFK']) && ($optionById['PFK']['exists'] ?? true) === false, 'Configured but missing groups from the definition must stay visible as disabled options.');
$template = (string)file_get_contents(dirname(__DIR__, 2) . '/templates/admin/organization-form.php');
// Rollenkonfiguration läuft über das Organigramm (Karten-Overlay), nicht über Formularfelder:
// Die Dateninsel muss die serverseitig befüllten Gruppenoptionen für die Combobox im Overlay tragen.
assertTrue(str_contains($template, 'id="organigram-app"') && str_contains($template, 'id="organigram-data"'), 'The template must render the organigram app with its JSON data island.');
assertTrue(!str_contains($template, 'name="data[roles]['), 'The template must no longer post role fields as form inputs (roles are edited via the organigram overlay endpoints).');
$organigramParams = $response->getParams()['organigram'] ?? null;
assertTrue(is_array($organigramParams), 'organizationForm() must pass the organigram data island.');
assertTrue(is_array($organigramParams['groupOptions'] ?? null) && $organigramParams['groupOptions'] !== [], 'The organigram island must carry groupOptions (combobox options for the role overlay).');
assertTrue(isset($organigramParams['usedRoleKeys']) && isset($organigramParams['urls']['saveRoleField']), 'The organigram island must carry usedRoleKeys and the role endpoint urls.');

// Test 3: calendarForm liefert das Formular mit dem persisted Kontext.
$response = $controller->calendarForm();
assertSame('admin/calendar-form', $response->getTemplateName(), 'calendarForm() must use the admin/calendar-form template.');
assertSame('DE', $response->getParams()['context']['countryCode'], 'calendarForm() must pass the current calendar context to the template.');

// Test 4 (positiv): saveOrganization mit gültigen Daten speichert und meldet Erfolg.
$validData = OrganizationDefinition::defaults()->toArray();
$validData['staffBlockLabel'] = 'Mitarbeiter';
$response = $controller->saveOrganization($validData);
assertTrue($response instanceof \OCP\AppFramework\Http\RedirectResponse, 'saveOrganization() must redirect after a successful save, so a reload cannot re-POST.');
assertSame('/apps/flz_organization/route/flz_organization.admin.organizationForm?saved=1', $response->getRedirectURL(), 'The redirect must target the normal org page (GET) with the saved flag.');
assertSame('Mitarbeiter', $adminService->getOrganizationDefinition()->toArray()['staffBlockLabel'], 'A valid save must persist the definition.');

// Test 5 (negativ): saveOrganization mit ungültigen Daten ändert nichts.
$invalidData = OrganizationDefinition::defaults()->toArray();
$invalidData['roles'] = [
    'office' => ['groupId' => 'same-id', 'label' => 'First', 'order' => 10],
    'another' => ['groupId' => 'same-id', 'label' => 'Second', 'order' => 20],
];
$response = $controller->saveOrganization($invalidData);
assertSame('admin/organization-form', $response->getTemplateName(), 'A rejected save must re-render the organization form.');
assertTrue(($response->getParams()['errors'] ?? []) !== [], 'A rejected save must expose validation errors.');
assertTrue(!isset($response->getParams()['saved']), 'A rejected save must not be flagged as saved.');
assertSame('Mitarbeiter', $adminService->getOrganizationDefinition()->toArray()['staffBlockLabel'], 'A rejected save must not change the persisted definition.');

// Test 6 (positiv): saveCalendar mit gültigem Kontext speichert und meldet Erfolg.
$validCalendar = [
    'version' => CalendarContext::VERSION,
    'countryCode' => 'DE',
    'subdivisionCode' => 'DE-BY',
    'timezone' => 'Europe/Berlin',
];
$response = $controller->saveCalendar($validCalendar);
assertSame('admin/calendar-form', $response->getTemplateName(), 'saveCalendar() must re-render the calendar form.');
assertSame(true, $response->getParams()['saved'] ?? null, 'saveCalendar() must flag a successful save.');
assertSame('DE-BY', $adminService->getCalendarContext()->subdivisionCode(), 'A valid save must persist the calendar context.');

// Test 7 (negativ): saveCalendar mit ungültigem Kontext ändert nichts.
$invalidCalendar = $validCalendar;
$invalidCalendar['countryCode'] = 'INVALID';
$response = $controller->saveCalendar($invalidCalendar);
assertSame('admin/calendar-form', $response->getTemplateName(), 'A rejected save must re-render the calendar form.');
assertTrue(($response->getParams()['errors'] ?? []) !== [], 'A rejected calendar save must expose validation errors.');
assertTrue(!isset($response->getParams()['saved']), 'A rejected calendar save must not be flagged as saved.');
assertSame('DE-BY', $adminService->getCalendarContext()->subdivisionCode(), 'A rejected calendar save must not change the persisted context.');

// Test 8: Der Controller ist der eigenen App-ID zugeordnet.
$appNameProperty = (new ReflectionClass($controller))->getProperty('appName');
$appNameProperty->setAccessible(true);
assertSame('flz_organization', $appNameProperty->getValue($controller), 'The controller must carry the flz_organization app ID.');

// Test 9 (Admin-Fallback, Regel Simon 19.12.2026): Admin ohne DPO-Gruppe -> canToggle=true, dpoExists=false.
$gmAdmin = new \OCA\FlzOrganization\Tests\FakeGroupManager(['EB']);
$gmAdmin->admins['admin-x'] = true;
$toggleAdmin = new DemoContentToggleService(
    new FakeUserSession(new FakeUser('admin-x')),
    $gmAdmin,
    new RecordingEventDispatcher(),
    $config,
    new RecordingLogger(),
    new FakeTimeFactory(),
);
$controllerAdmin = new AdminController($request, $adminService, $gmAdmin, $toggleAdmin, $demoPack, new FakeUrlGenerator(), new FakeAppManager());
$paramsAdmin = $controllerAdmin->index()->getParams()['demoContent'];
assertSame(true, $paramsAdmin['canToggle'] ?? null, 'Admin must get canToggle=true while the DPO group does not exist.');
assertSame(false, $paramsAdmin['dpoExists'] ?? null, 'dpoExists must be false while the DPO group does not exist.');

// Test 10: Admin mit DPO-Mitglied in der Gruppe -> canToggle=false, dpoExists=true (nur DPO).
$gmDpo = new \OCA\FlzOrganization\Tests\FakeGroupManager(['EB', 'Datenschutzbeauftragte']);
$gmDpo->addMembership('dpo-1', 'Datenschutzbeauftragte');
$gmDpo->admins['admin-x'] = true;
$toggleDpo = new DemoContentToggleService(
    new FakeUserSession(new FakeUser('admin-x')),
    $gmDpo,
    new RecordingEventDispatcher(),
    $config,
    new RecordingLogger(),
    new FakeTimeFactory(),
);
$controllerDpo = new AdminController($request, $adminService, $gmDpo, $toggleDpo, $demoPack, new FakeUrlGenerator(), new FakeAppManager());
$paramsDpo = $controllerDpo->index()->getParams()['demoContent'];
assertSame(false, $paramsDpo['canToggle'] ?? null, 'Admin alone must get canToggle=false once a DPO exists.');
assertSame(true, $paramsDpo['dpoExists'] ?? null, 'dpoExists must be true once the DPO group has a member.');

// Test 11: DPO-Mitglied (nicht Admin) mit voller DPO-Gruppe -> canToggle=true.
$gmDpo2 = new \OCA\FlzOrganization\Tests\FakeGroupManager(['Datenschutzbeauftragte']);
$gmDpo2->addMembership('dpo-1', 'Datenschutzbeauftragte');
$toggleDpo2 = new DemoContentToggleService(
    new FakeUserSession(new FakeUser('dpo-1')),
    $gmDpo2,
    new RecordingEventDispatcher(),
    $config,
    new RecordingLogger(),
    new FakeTimeFactory(),
);
$controllerDpo2 = new AdminController($request, $adminService, $gmDpo2, $toggleDpo2, $demoPack, new FakeUrlGenerator(), new FakeAppManager());
assertSame(true, $controllerDpo2->index()->getParams()['demoContent']['canToggle'] ?? null, 'A DPO member must get canToggle=true.');

// Test 12: organizationForm sortiert die Rollen nach sortOrder für die Tabellenanzeige (Drag'n'Drop-Reihenfolge bleibt sichtbar).
$unsorted = OrganizationDefinition::defaults()->toArray();
$unsorted['roles']['pdl']['sortOrder'] = 5; // vor gf_as (10)
$organizationSettings->save($unsorted);
$params = $controller->organizationForm()->getParams();
$roleKeys = array_keys($params['definition']['roles']);
assertSame('pdl', $roleKeys[0], 'organizationForm() must sort roles by sortOrder (stable) for the table view.');
assertSame('gf_as', $roleKeys[1], 'organizationForm() must sort roles by sortOrder (stable) for the table view.');
// Test 13: Die Rollenkonfiguration läuft über das Organigramm (editierbares Overlay pro Karte),
// die alte Rollentabelle darf nicht mehr im Template stehen (keine Doppel-UI).
$template = (string)file_get_contents(dirname(__DIR__, 2) . '/templates/admin/organization-form.php');
assertTrue(!str_contains($template, 'id="roles-tbody"'), 'The roles table must be removed from the template (roles are edited via the organigram overlay).');
assertTrue(!str_contains($template, 'name="data[roles]['), 'The template must not post role fields as form inputs anymore.');
assertTrue(str_contains($template, "partials/assets.php"), 'The template must load its assets via the versioned assets partial (?v= cache buster).');
assertTrue(str_contains($template, "'organigram'"), 'The organigram script (Karten-Overlay) must be loaded.');
// Sortierung läuft im Organigramm: Die visuelle Position (links oben zeilenweise nach rechts unten)
// wird als roleOrder[] an den Struktur-Endpunkt gesendet (serverseitig in OrganizationStructureAutosaveTest
// Test 13/14 abgedeckt). Rollenschlüssel-Sperre und editierbare Felder rendert das Karten-Overlay aus
// der Dateninsel (usedRoleKeys, groupOptions — siehe Test 2/13 oben und js-organigram.test.mjs).
assertTrue(!str_contains($template, 'role-sort-order'), 'No sortOrder form input may remain in the template.');
assertTrue(!str_contains($template, '[roleKey]'), 'No roleKey form input may remain in the template.');

// Test 14 (positiv): Tabellen-Payload (nach Rollenschlüssel keyed, wie das Template sie sendet) speichert erfolgreich.
$formShaped = OrganizationDefinition::defaults()->toArray();
$keyed = [];
foreach ($formShaped['roles'] as $roleKey => $role) {
    $keyed[$roleKey] = [
        'groupId' => $role['groupId'],
        'label' => $role['label'],
        'shortLabel' => $role['shortLabel'],
        'sortOrder' => $role['sortOrder'],
    ];
}
$formShaped['roles'] = array_reverse($keyed, true); // DnD-Reihenfolge als Übermittlungsreihenfolge
$response = $controller->saveOrganization($formShaped);
assertTrue($response instanceof \OCP\AppFramework\Http\RedirectResponse, 'A table-shaped (role-keyed) payload must save successfully (redirect).');
assertSame(array_keys($formShaped['roles']), array_keys($adminService->getOrganizationDefinition()->toArray()['roles']), 'A keyed payload must persist roles keyed by role key.');

// Test 15 (positiv): Rollenschlüssel umbenennen — Hierarchie-, Team- und Diagramm-Referenzen werden mitgezogen.
$rename = OrganizationDefinition::defaults()->toArray();
$rename['roles']['office']['roleKey'] = 'buero';
$rename['diagramOrder'] = ['pdl', 'office::northeast'];
$response = $controller->saveOrganization($rename);
assertTrue($response instanceof \OCP\AppFramework\Http\RedirectResponse, 'Renaming a role key must save when the new key is valid and unique (redirect).');
$saved = $adminService->getOrganizationDefinition()->toArray();
assertTrue(isset($saved['roles']['buero']) && !isset($saved['roles']['office']), 'The persisted definition must use the new role key.');
assertTrue(in_array('buero', $saved['hierarchy']['bl'] ?? [], true), 'Hierarchy targets must be migrated to the new role key.');
assertTrue(in_array('buero', $saved['organizationTeams'][0]['roles'] ?? [], true), 'Organization team roles must be migrated to the new role key.');
assertSame(['pdl', 'buero::northeast'], $saved['diagramOrder'], 'diagramOrder nodes must be migrated to the new role key.');

// Test 16 (negativ): Doppelte oder ungültige Rollenschlüssel werden abgelehnt und ändern nichts.
$before = $adminService->getOrganizationDefinition()->toArray();
$dup = OrganizationDefinition::defaults()->toArray();
$dup['roles']['pdl']['roleKey'] = 'gf_as';
$response = $controller->saveOrganization($dup);
assertTrue(($response->getParams()['errors'] ?? []) !== [], 'A duplicate role key must be rejected with errors.');
assertTrue(!isset($response->getParams()['saved']), 'A duplicate role key must not be flagged as saved.');
$bad = OrganizationDefinition::defaults()->toArray();
$bad['roles']['pdl']['roleKey'] = 'Buero!';
$response = $controller->saveOrganization($bad);
assertTrue(($response->getParams()['errors'] ?? []) !== [], 'An invalid role key format must be rejected with errors.');
assertSame($before, $adminService->getOrganizationDefinition()->toArray(), 'Rejected renames must not change the persisted definition.');

// Test 17: groupOptions liefern den Anzeigenamen (nicht nur die GID) als Label, damit umbenannte Gruppen korrekt angezeigt werden.
$groupManager->groups['BR']->displayName = 'Betriebsrat';
$response = $controller->organizationForm();
$optionById = array_column($response->getParams()['groupOptions'], null, 'groupId');
assertSame('Betriebsrat', $optionById['BR']['label'] ?? null, 'groupOptions labels must use the group display name.');

// Test 17b: organizationForm spiegelt den saved-Query-Parameter (Redirect-Ziel nach dem Speichern).
$request->params['saved'] = '1';
$savedForm = $controller->organizationForm();
assertSame(true, $savedForm->getParams()['saved'] ?? null, 'organizationForm() must expose the saved flag from the query param after the redirect.');
$request->params = [];
$plainForm = $controller->organizationForm();
assertTrue(empty($plainForm->getParams()['saved']), 'organizationForm() must not flag saved without the query param.');

// Test 18: organizationForm übergibt groupDisplayNames (GID => Anzeigename) zum Vorbefüllen des Umbenennen-Felds.
$displayNames = $response->getParams()['groupDisplayNames'] ?? null;
assertTrue(is_array($displayNames), 'organizationForm() must pass groupDisplayNames to the template.');
assertSame('Betriebsrat', $displayNames['BR'] ?? null, 'groupDisplayNames must map the display name for existing groups.');
assertSame('PFK', $displayNames['PFK'] ?? null, 'Missing configured groups must fall back to the GID as display name.');
// Test 19: Der Gruppen-Anzeigename (Umbenennen im Overlay) kommt serverseitig befüllt über die Dateninsel.
$template = (string)file_get_contents(dirname(__DIR__, 2) . '/templates/admin/organization-form.php');
assertTrue(!str_contains($template, '[groupDisplayName]'), 'No groupDisplayName form input may remain in the template (rename happens in the overlay).');
$organigramParams = $response->getParams()['organigram'] ?? [];
assertTrue(isset($organigramParams['groupDisplayNames']['BR']) && $organigramParams['groupDisplayNames']['BR'] === 'Betriebsrat', 'The organigram island must prefill groupDisplayNames for the overlay rename field.');

// Test 20 (positiv): Form-Payload ohne die serverseitig übernommenen Sektionen (areas, hierarchy, ...) speichert erfolgreich und erhält diese aus dem persistierten Stand.
$formOnly = $adminService->getOrganizationDefinition()->toArray();
$formOnly['staffBlockLabel'] = 'Formular-Test';
$expectedAreas = $formOnly['areas'];
$expectedHierarchy = $formOnly['hierarchy'];
unset($formOnly['areas'], $formOnly['identityGroups'], $formOnly['hierarchy'], $formOnly['organizationTeams'], $formOnly['diagramOrder'], $formOnly['version']);
$response = $controller->saveOrganization($formOnly);
assertTrue($response instanceof \OCP\AppFramework\Http\RedirectResponse, 'A form-shaped payload (roles + base fields only) must save successfully (redirect).');
$saved = $adminService->getOrganizationDefinition()->toArray();
assertSame('Formular-Test', $saved['staffBlockLabel'], 'The submitted base field must be persisted.');
assertSame($expectedAreas, $saved['areas'], 'Unedited sections (areas) must be preserved from the persisted definition.');
assertSame($expectedHierarchy, $saved['hierarchy'], 'Unedited sections (hierarchy) must be preserved from the persisted definition.');

// Test 21: saveRoleField liefert JSON success bei gültiger Feldänderung.
$json = $controller->saveRoleField('pdl', 'label', 'PDL neu');
assertSame(200, $json->getStatus(), 'A valid autosave must return HTTP 200.');
$payload = $json->getData();
assertSame(true, $payload['success'] ?? null, 'A valid autosave must report success.');
assertSame('PDL neu', $adminService->getOrganizationDefinition()->toArray()['roles']['pdl']['label'], 'The autosave must persist the label.');

// Test 22 (negativ): ungültige Änderung liefert HTTP 400 mit Fehlern und ändert nichts.
$before = $adminService->getOrganizationDefinition()->toArray();
$json = $controller->saveRoleField('pdl', 'label', '');
assertSame(400, $json->getStatus(), 'An invalid autosave must return HTTP 400.');
assertSame(false, $json->getData()['success'] ?? null, 'An invalid autosave must report failure.');
assertTrue(($json->getData()['errors'] ?? []) !== [], 'An invalid autosave must carry errors.');
assertSame($before, $adminService->getOrganizationDefinition()->toArray(), 'A rejected autosave must not persist anything.');

// Test 23 (negativ): nicht whitelisted Feld wird abgelehnt.
$json = $controller->saveRoleField('pdl', 'areaScoped', '1');
assertSame(400, $json->getStatus(), 'A non-whitelisted field must be rejected with HTTP 400.');

// Test 24 (positiv): order-Autosave nach Drag'n'Drop.
$json = $controller->saveRoleField('', 'order', '', ['pfk', 'pdl']);
assertSame(200, $json->getStatus(), 'A valid order autosave must return HTTP 200.');
$roles = $adminService->getOrganizationDefinition()->toArray()['roles'];
assertSame(10, $roles['pfk']['sortOrder'], 'The first dragged role must get sortOrder 10.');
assertSame(20, $roles['pdl']['sortOrder'], 'The second dragged role must get sortOrder 20.');

// Tests 25-28: addRole/deleteRole mit GroupManager (new:-Gruppen werden beim Speichern angelegt).
$adminServiceGm = new OrganizationAdminService($organizationSettings, $calendarSettings, $authorizationSettings, $groupManager);
$controllerGm = new AdminController($request, $adminServiceGm, $groupManager, $toggleService, $demoPack, new FakeUrlGenerator(), new FakeAppManager());

// Test 25 (positiv): addRole legt eine Rolle an und liefert den Schlüssel als JSON.
$json = $controllerGm->addRole('', 'Controller-Rolle', '', 'new:Controller-Gruppe');
assertSame(200, $json->getStatus(), 'A valid addRole must return HTTP 200.');
$payload = $json->getData();
assertSame(true, $payload['success'] ?? null, 'A valid addRole must report success.');
$newKey = $payload['roleKey'] ?? '';
assertTrue($newKey !== '', 'addRole must return the generated role key.');
assertTrue(isset($adminServiceGm->getOrganizationDefinition()->toArray()['roles'][$newKey]), 'The new role must be persisted.');
assertTrue($groupManager->groupExists('Controller-Gruppe'), 'The new: group must be created on save.');

// Test 26 (negativ): addRole mit vorhandenem Schlüssel liefert HTTP 400.
$json = $controllerGm->addRole('pdl', 'Duplikat', '', 'new:Duplikat-2');
assertSame(400, $json->getStatus(), 'A duplicate role key must be rejected with HTTP 400.');
assertSame(false, $json->getData()['success'] ?? null, 'A duplicate must report failure.');

// Test 27 (positiv): deleteRole entfernt die Rolle, nicht aber die Nextcloud-Gruppe.
$json = $controllerGm->deleteRole($newKey);
assertSame(200, $json->getStatus(), 'A valid deleteRole must return HTTP 200.');
assertTrue(!isset($adminServiceGm->getOrganizationDefinition()->toArray()['roles'][$newKey]), 'The role must be removed.');
assertTrue($groupManager->groupExists('Controller-Gruppe'), 'The Nextcloud group must NOT be deleted.');

// Test 28 (negativ): deleteRole einer fachlich erforderlichen Rolle liefert HTTP 400.
$json = $controllerGm->deleteRole('eb');
assertSame(400, $json->getStatus(), 'Deleting a required role must be rejected with HTTP 400.');
assertTrue(isset($adminServiceGm->getOrganizationDefinition()->toArray()['roles']['eb']), 'A required role must still exist.');

// --- RED v7: saveStructure übergibt diagramPositions an den Service (freie 2D-Positionen) ---
$json = $controller->saveStructure(['gf_as' => ['pdl']], [], OrganizationDefinition::defaults()->toArray()['areas'], [], [], ['pdl' => ['x' => 11, 'y' => 22]]);
assertSame(200, $json->getStatus(), 'A valid structure autosave with positions must return HTTP 200.');
assertSame(true, $json->getData()['success'] ?? null, 'A valid structure autosave with positions must report success.');
assertSame(['pdl' => ['x' => 11, 'y' => 22]], $adminService->getOrganizationDefinition()->toArray()['diagramPositions'] ?? null, 'saveStructure must persist diagramPositions.');

// --- RED v7: organigram-Dateninsel enthält diagramPositions ---
$formResp = $controller->organizationForm();
assertTrue(array_key_exists('diagramPositions', $formResp->getParams()['organigram'] ?? []), 'organigramData() must expose diagramPositions to the JS editor.');

// --- RED v7: Formular-Submit ohne diagramPositions erhält den persistierten Stand ---
$formOnlyPos = $adminService->getOrganizationDefinition()->toArray();
$formOnlyPos['staffBlockLabel'] = 'Pos-Test';
unset($formOnlyPos['diagramPositions']);
$response = $controller->saveOrganization($formOnlyPos);
assertTrue($response instanceof \OCP\AppFramework\Http\RedirectResponse, 'A form payload without diagramPositions must save successfully.');
assertSame(['pdl' => ['x' => 11, 'y' => 22]], $adminService->getOrganizationDefinition()->toArray()['diagramPositions'] ?? null, 'Unedited diagramPositions must be preserved from the persisted definition.');

// --- RED v7: Rollenschlüssel-Rename zieht diagramPositions-Knoten mit ---
$renamePos = OrganizationDefinition::defaults()->toArray();
$renamePos['roles']['office']['roleKey'] = 'buero';
$renamePos['diagramPositions'] = ['office::northeast' => ['x' => 5, 'y' => 6], 'pdl' => ['x' => 1, 'y' => 2]];
$response = $controller->saveOrganization($renamePos);
assertTrue($response instanceof \OCP\AppFramework\Http\RedirectResponse, 'Renaming a role key with positions must save (redirect).');
$savedPos = $adminService->getOrganizationDefinition()->toArray()['diagramPositions'] ?? null;
assertSame(['buero::northeast' => ['x' => 5, 'y' => 6], 'pdl' => ['x' => 1, 'y' => 2]], $savedPos, 'diagramPositions keys must be migrated to the new role key.');

// --- RED v8: organigram-Dateninsel enthält leadership (Besetzung der Leitungsebene) ---
$formResp2 = $controller->organizationForm();
$leadership = $formResp2->getParams()['organigram']['leadership'] ?? null;
assertTrue(is_array($leadership) && array_key_exists('roles', $leadership) && array_key_exists('multiPersons', $leadership), 'organigramData() must expose leadership (roles + multiPersons).');
