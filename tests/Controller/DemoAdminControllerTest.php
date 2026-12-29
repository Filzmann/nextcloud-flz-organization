<?php

declare(strict_types=1);

// Fachliche Invariante (DC-01, Teil B): DemoAdminController startet/räumt den eigenen
// Demo-Pack ausschließlich mit serverseitigem Admin-Check und ausdrücklicher Bestätigung
// (confirmed === true, manipulierte Werte -> 400 ohne Mutation). CSRF wird auf
// Framework-Ebene durch die POST-Routen ohne NoCSRFRequired sichergestellt (siehe
// Contract/DemoContentRoutesContractTest). Backend-Fehler liefern 500 mit Log, ohne
// interne Details preiszugeben.
// Ebene: Controller-Test mit echtem OrganizationDemoPackService und Fakes.

use OCA\FlzOrganization\Controller\DemoAdminController;
use OCA\FlzOrganization\Organization\OrganizationSettingsService;
use OCA\FlzOrganization\Service\OrganizationDemoPackService;
use OCA\FlzOrganization\Tests\FakeAppConfig;
use OCA\FlzOrganization\Tests\FakeGroupManager;
use OCA\FlzOrganization\Tests\FakeUser;
use OCA\FlzOrganization\Tests\FakeUserManager;
use OCA\FlzOrganization\Tests\FakeUserSession;
use OCA\FlzOrganization\Tests\RecordingLogger;
use OCA\FlzOrganization\Vendor\Filzmann\Shared\Service\DemoAccountProvisioningService;
use OCP\IRequest;

function makeDemoAdminController(?FakeUser $user, bool $admin, FakeAppConfig $config, FakeUserManager $users, FakeGroupManager $groups, RecordingLogger $logger): DemoAdminController {
    $pack = new OrganizationDemoPackService(
        new DemoAccountProvisioningService($users, $groups, $config),
        new OrganizationSettingsService($config),
        $config,
    );
    if ($user !== null) {
        $groups->admins[$user->getUID()] = $admin;
    }
    return new DemoAdminController(new class implements IRequest { public function getParam(string $key, mixed $default = null): mixed { return $default; } }, new FakeUserSession($user), $groups, $pack, $logger);
}

// --- Negativ: Nicht-Admin -> 403, keine Mutation ---
$config = new FakeAppConfig();
$users = new FakeUserManager();
$groups = new FakeGroupManager();
$logger = new RecordingLogger();
$controller = makeDemoAdminController(new FakeUser('user-1'), false, $config, $users, $groups, $logger);
$denied = $controller->install(true);
assertSame(403, $denied->getStatus(), 'Nicht-Admin muss 403 erhalten.');
assertSame(0, $users->countActive(), 'Bei 403 darf nichts angelegt werden.');
assertSame(403, $controller->cleanup(true)->getStatus(), 'Cleanup ohne Admin muss 403 liefern.');

// --- Negativ: keine Session -> 403 ---
$controllerNoUser = makeDemoAdminController(null, false, $config, $users, $groups, $logger);
assertSame(403, $controllerNoUser->install(true)->getStatus(), 'Ohne Session muss 403 geliefert werden.');

// --- Positiv + Negativ: Admin mit/ohne Bestätigung ---
$adminController = makeDemoAdminController(new FakeUser('admin-1'), true, $config, $users, $groups, $logger);
foreach ([false, 'true', 1, '1', null, [], 'yes'] as $notConfirmed) {
    $response = $adminController->install($notConfirmed);
    assertSame(400, $response->getStatus(), 'Nur confirmed === true darf installieren (' . var_export($notConfirmed, true) . ').');
    assertSame(0, $users->countActive(), 'Ohne echte Bestätigung darf keine Mutation stattfinden.');
    assertSame(400, $adminController->cleanup($notConfirmed)->getStatus(), 'Cleanup erfordert ebenfalls confirmed === true.');
}

$installed = $adminController->install(true);
assertSame(200, $installed->getStatus(), 'Bestätigte Admin-Installation muss 200 liefern.');
assertSame(5, $installed->getData()['result']['accounts']['createdUsers'] ?? null, 'install() muss die Demokonten anlegen.');
assertSame(5, $users->countActive(), 'Fünf Demokonten müssen existieren.');

$cleaned = $adminController->cleanup(true);
assertSame(200, $cleaned->getStatus(), 'Bestätigtes Admin-Cleanup muss 200 liefern.');
assertSame(5, $cleaned->getData()['result']['deletedUsers'] ?? null, 'cleanup() muss die Demokonten entfernen.');
assertSame(0, $users->countActive(), 'Nach cleanup() dürfen keine Demokonten mehr existieren.');

// --- Negativ: Backend-Fehler (unregistriertes fremdes Konto kollidiert) -> 500 + Log, keine Details ---
$configE = new FakeAppConfig();
$usersE = new FakeUserManager();
$usersE->users['flz-demo-organization-gf'] = new FakeUser('flz-demo-organization-gf'); // existiert, aber NICHT in der Registry
$groupsE = new FakeGroupManager();
$loggerE = new RecordingLogger();
$errorController = makeDemoAdminController(new FakeUser('admin-1'), true, $configE, $usersE, $groupsE, $loggerE);
$errorResponse = $errorController->install(true);
assertSame(500, $errorResponse->getStatus(), 'Backend-Fehler muss mit 500 enden.');
assertTrue(isset($errorResponse->getData()['error']), 'Fehlerantwort muss eine generische Fehlermeldung tragen.');
assertSame(0, count($groupsE->groups), 'Vor der ersten Mutation muss abgebrochen werden: keine Demogruppen angelegt.');
assertSame(1, count($loggerE->byLevel('error')), 'Backend-Fehler muss geloggt werden.');
assertTrue(!str_contains(json_encode($errorResponse->getData()) ?: '', 'SQL'), 'Fehlerantwort darf keine internen Details preisgeben.');

echo "DemoAdminControllerTest: OK\n";
