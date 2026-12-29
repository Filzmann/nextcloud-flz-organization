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
$controller = new AdminController($request, $adminService, $groupManager, $toggleService, $demoPack, new FakeUrlGenerator());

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

// Test 2: organizationForm liefert das Formular mit der persisted Definition.
$response = $controller->organizationForm();
assertSame('admin/organization-form', $response->getTemplateName(), 'organizationForm() must use the admin/organization-form template.');
assertSame(
    OrganizationDefinition::defaults()->toArray(),
    $response->getParams()['definition'],
    'organizationForm() must pass the current organization definition to the template.'
);
// Combobox-Vertrag: Rollen-Gruppenzuordnung als serverseitig befüllte Combobox-Optionen.
$groupOptions = $response->getParams()['groupOptions'] ?? null;
assertTrue(is_array($groupOptions) && $groupOptions !== [], 'organizationForm() must pass groupOptions (Nextcloud groups) to the template.');
$optionById = array_column($groupOptions, null, 'groupId');
assertSame(['BR', 'Buero', 'EB'], array_slice(array_column($groupOptions, 'groupId'), 0, 3), 'Existing Nextcloud groups must be listed first, sorted.');
assertTrue(($optionById['EB']['exists'] ?? null) === true, 'Existing groups must be marked exists=true.');
assertTrue(isset($optionById['PFK']) && ($optionById['PFK']['exists'] ?? true) === false, 'Configured but missing groups from the definition must stay visible as disabled options.');
$template = (string)file_get_contents(dirname(__DIR__, 2) . '/templates/admin/organization-form.php');
assertTrue(str_contains($template, '<select name="roles[') && str_contains($template, '[groupId]"'), 'roles groupId must be a select combobox in the template.');
assertTrue(preg_match('/<input[^>]*\[groupId\]/', $template) !== 1, 'roles groupId must not be an input (free text) in the template.');
assertTrue(str_contains($template, '$_[' . "'groupOptions'" . ']'), 'The combobox options must be server-populated (groupOptions).');

// Test 3: calendarForm liefert das Formular mit dem persisted Kontext.
$response = $controller->calendarForm();
assertSame('admin/calendar-form', $response->getTemplateName(), 'calendarForm() must use the admin/calendar-form template.');
assertSame('DE', $response->getParams()['context']['countryCode'], 'calendarForm() must pass the current calendar context to the template.');

// Test 4 (positiv): saveOrganization mit gültigen Daten speichert und meldet Erfolg.
$validData = OrganizationDefinition::defaults()->toArray();
$validData['staffBlockLabel'] = 'Mitarbeiter';
$response = $controller->saveOrganization($validData);
assertSame('admin/organization-form', $response->getTemplateName(), 'saveOrganization() must re-render the organization form.');
assertSame(true, $response->getParams()['saved'] ?? null, 'saveOrganization() must flag a successful save.');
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
$controllerAdmin = new AdminController($request, $adminService, $gmAdmin, $toggleAdmin, $demoPack, new FakeUrlGenerator());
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
$controllerDpo = new AdminController($request, $adminService, $gmDpo, $toggleDpo, $demoPack, new FakeUrlGenerator());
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
$controllerDpo2 = new AdminController($request, $adminService, $gmDpo2, $toggleDpo2, $demoPack, new FakeUrlGenerator());
assertSame(true, $controllerDpo2->index()->getParams()['demoContent']['canToggle'] ?? null, 'A DPO member must get canToggle=true.');
