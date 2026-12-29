<?php

declare(strict_types=1);

// Fachliche Invariante: Der zentrale Demo-Content-Schalter (Adminbereich
// flz_organization, DC-01) ist serverseitig über canToggle() abgesichert
// (DPO-Mitglied ODER — solange die Gruppe 'Datenschutzbeauftragte' fehlt/leer ist —
// nativer Admin; deny by default), manipulierte Zielzustände werden mit 400 abgelehnt,
// und nur ein echtes Boolean löst genau ein DemoContentStateChangedEvent aus.
// CSRF wird auf Framework-Ebene durch die POST-Route ohne NoCSRFRequired sichergestellt
// (siehe Contract/DemoContentRoutesContractTest).
// Ebene: Controller-Test mit echtem DemoContentToggleService und Fakes.

use OCA\FlzOrganization\AppInfo\Application;
use OCA\FlzOrganization\Controller\DemoContentAdminController;
use OCA\FlzOrganization\Service\DemoContentToggleService;
use OCA\FlzOrganization\Tests\FakeAppConfig;
use OCA\FlzOrganization\Tests\FakeGroupManager;
use OCA\FlzOrganization\Tests\FakeTimeFactory;
use OCA\FlzOrganization\Tests\FakeUser;
use OCA\FlzOrganization\Tests\FakeUserSession;
use OCA\FlzOrganization\Tests\RecordingEventDispatcher;
use OCA\FlzOrganization\Tests\RecordingLogger;
use OCA\FlzOrganization\Vendor\Filzmann\Shared\Event\DemoContentStateChangedEvent;
use OCP\IRequest;

function makeToggleController(
    ?FakeUser $user,
    FakeGroupManager $groups,
    RecordingEventDispatcher $dispatcher,
    FakeAppConfig $config,
    RecordingLogger $logger,
): DemoContentAdminController {
    $service = new DemoContentToggleService(
        new FakeUserSession($user),
        $groups,
        $dispatcher,
        $config,
        $logger,
        new FakeTimeFactory(),
    );
    return new DemoContentAdminController(new class implements IRequest { public function getParam(string $key, mixed $default = null): mixed { return $default; } }, $service);
}

// --- Positiv: DPO schaltet -> 200, genau ein Event mit Zielzustand, Audit ---
$config = new FakeAppConfig();
$dispatcher = new RecordingEventDispatcher();
$logger = new RecordingLogger();
$groups = new FakeGroupManager(['Datenschutzbeauftragte']);
$groups->addMembership('dpo-1', 'Datenschutzbeauftragte');
$controller = makeToggleController(new FakeUser('dpo-1'), $groups, $dispatcher, $config, $logger);

$response = $controller->setState(true);
assertSame(200, $response->getStatus(), 'DPO-Schaltung muss 200 liefern.');
assertSame(true, $response->getData()['active'] ?? null, 'Antwort muss den neuen Zustand liefern.');
assertSame(1, count($dispatcher->dispatched), 'Es muss genau ein Event gefeuert werden.');
assertTrue($dispatcher->dispatched[0] instanceof DemoContentStateChangedEvent, 'Das Event muss das Vendor-Event sein.');
assertSame(true, $dispatcher->dispatched[0]->isActive(), 'Das Event muss active=true tragen.');
assertSame(1, count($logger->byLevel('info')), 'Es muss ein Audit-Eintrag entstehen.');

$responseOff = $controller->setState(false);
assertSame(200, $responseOff->getStatus(), 'DPO-Deaktivierung muss 200 liefern.');
assertSame(false, $responseOff->getData()['active'] ?? null, 'Antwort muss active=false liefern.');
assertSame(2, count($dispatcher->dispatched), 'Deaktivierung feuert ein weiteres Event.');
assertSame(false, $dispatcher->dispatched[1]->isActive(), 'Das zweite Event muss active=false tragen.');

// state() liefert den aktuellen Zustand für DPOs.
$stateResponse = $controller->state();
assertSame(200, $stateResponse->getStatus(), 'state() muss für DPOs 200 liefern.');
assertSame(false, $stateResponse->getData()['active'] ?? null, 'state() muss den aktuellen Zustand liefern.');
assertSame('Datenschutzbeauftragte', $stateResponse->getData()['group'] ?? null, 'state() muss die Berechtigungsgruppe nennen.');

// --- Negativ: manipulierte Werte -> 400, nichts gefeuert, nichts geändert ---
foreach (['true', 'false', 1, 0, 'yes', '1', null, [], ['active' => true], 1.5] as $manipulated) {
    $before = count($dispatcher->dispatched);
    $manipulatedResponse = $controller->setState($manipulated);
    assertSame(400, $manipulatedResponse->getStatus(), 'Manipulierter Zielzustand ' . var_export($manipulated, true) . ' muss mit 400 abgelehnt werden.');
    assertSame($before, count($dispatcher->dispatched), 'Bei 400 darf kein Event gefeuert werden.');
}
assertSame(false, $config->getValueBool(Application::APP_ID, DemoContentToggleService::SYSTEMWIDE_ACTIVE_KEY, true), 'Bei 400 darf der Zustand unverändert bleiben.');

// --- Negativ: Nicht-DPO -> 403, nichts gefeuert/geändert ---
$configN = new FakeAppConfig();
$dispatcherN = new RecordingEventDispatcher();
$loggerN = new RecordingLogger();
$groupsN = new FakeGroupManager(['Datenschutzbeauftragte']);
$controllerN = makeToggleController(new FakeUser('user-1'), $groupsN, $dispatcherN, $configN, $loggerN);
$denied = $controllerN->setState(true);
assertSame(403, $denied->getStatus(), 'Nicht-DPO muss 403 erhalten.');
assertSame(0, count($dispatcherN->dispatched), 'Bei 403 darf nichts gefeuert werden.');
assertSame(false, $configN->has(Application::APP_ID, DemoContentToggleService::SYSTEMWIDE_ACTIVE_KEY), 'Bei 403 darf nichts geändert werden.');
assertSame(0, count($loggerN->byLevel('info')), 'Bei 403 darf kein Audit-Eintrag entstehen.');
assertSame(403, $controllerN->state()->getStatus(), 'state() muss für Nicht-DPOs 403 liefern.');

// --- Negativ: keine Session -> 403 ---
$configS = new FakeAppConfig();
$dispatcherS = new RecordingEventDispatcher();
$controllerS = makeToggleController(null, new FakeGroupManager(['Datenschutzbeauftragte']), $dispatcherS, $configS, new RecordingLogger());
assertSame(403, $controllerS->setState(true)->getStatus(), 'Ohne Session muss 403 geliefert werden.');
assertSame(0, count($dispatcherS->dispatched), 'Ohne Session darf nichts gefeuert werden.');

// --- Negativ: Backend-Fehler bei der Gruppenprüfung -> 403 (fail-closed) ---
$configB = new FakeAppConfig();
$dispatcherB = new RecordingEventDispatcher();
$groupsB = new FakeGroupManager(['Datenschutzbeauftragte']);
$groupsB->throwOnAccess = true;
$controllerB = makeToggleController(new FakeUser('dpo-1'), $groupsB, $dispatcherB, $configB, new RecordingLogger());
assertSame(403, $controllerB->setState(true)->getStatus(), 'Backend-Fehler muss fail-closed mit 403 enden.');
assertSame(0, count($dispatcherB->dispatched), 'Bei Backend-Fehler darf nichts gefeuert werden.');

// --- Admin-Fallback (Regel Simon 19.12.2026): Admin ohne DPO-Gruppe darf umschalten ---
$configA = new FakeAppConfig();
$dispatcherA = new RecordingEventDispatcher();
$loggerA = new RecordingLogger();
$groupsA = new FakeGroupManager([]); // DPO-Gruppe fehlt komplett
$groupsA->admins['admin-1'] = true;
$controllerA = makeToggleController(new FakeUser('admin-1'), $groupsA, $dispatcherA, $configA, $loggerA);
$responseAdmin = $controllerA->setState(true);
assertSame(200, $responseAdmin->getStatus(), 'Admin darf umschalten, solange kein DPO existiert.');
assertSame(true, $responseAdmin->getData()['active'] ?? null, 'Antwort muss den neuen Zustand liefern.');
assertSame(1, count($dispatcherA->dispatched), 'Admin-Fallback muss genau ein Event feuern.');
assertSame(true, $dispatcherA->dispatched[0]->isActive(), 'Das Event muss active=true tragen.');
assertSame(1, count($loggerA->byLevel('info')), 'Admin-Fallback muss einen Audit-Eintrag erzeugen.');
assertSame(200, $controllerA->state()->getStatus(), 'state() muss für den Admin ohne DPO-Gruppe 200 liefern.');

// --- Admin-Fallback: leere DPO-Gruppe genügt dem Admin ---
$configA2 = new FakeAppConfig();
$dispatcherA2 = new RecordingEventDispatcher();
$groupsA2 = new FakeGroupManager(['Datenschutzbeauftragte']); // existiert, aber leer
$groupsA2->admins['admin-1'] = true;
$controllerA2 = makeToggleController(new FakeUser('admin-1'), $groupsA2, $dispatcherA2, $configA2, new RecordingLogger());
assertSame(200, $controllerA2->setState(true)->getStatus(), 'Admin darf umschalten, solange die DPO-Gruppe leer ist.');

// --- Negativ: Admin MIT DPO-Mitglied in der Gruppe -> 403 (Admin allein genügt nicht mehr) ---
$configAD = new FakeAppConfig();
$dispatcherAD = new RecordingEventDispatcher();
$groupsAD = new FakeGroupManager(['Datenschutzbeauftragte']);
$groupsAD->addMembership('dpo-1', 'Datenschutzbeauftragte');
$groupsAD->admins['admin-1'] = true;
$controllerAD = makeToggleController(new FakeUser('admin-1'), $groupsAD, $dispatcherAD, $configAD, new RecordingLogger());
$deniedAdmin = $controllerAD->setState(true);
assertSame(403, $deniedAdmin->getStatus(), 'Admin muss mit 403 abgelehnt werden, sobald ein DPO existiert.');
assertSame(0, count($dispatcherAD->dispatched), 'Bei 403 darf nichts gefeuert werden.');
assertSame(false, $configAD->has(Application::APP_ID, DemoContentToggleService::SYSTEMWIDE_ACTIVE_KEY), 'Bei 403 darf nichts persistiert werden.');
assertSame(403, $controllerAD->state()->getStatus(), 'state() muss für den Admin mit DPO-Mitglied 403 liefern.');

// --- Negativ: Nicht-Admin ohne DPO-Gruppe -> 403 mit Admin-Fallback-Fehlertext ---
$configU = new FakeAppConfig();
$dispatcherU = new RecordingEventDispatcher();
$groupsU = new FakeGroupManager([]);
$controllerU = makeToggleController(new FakeUser('user-1'), $groupsU, $dispatcherU, $configU, new RecordingLogger());
$deniedUser = $controllerU->setState(true);
assertSame(403, $deniedUser->getStatus(), 'Nicht-Admin muss ohne DPO-Gruppe mit 403 abgelehnt werden.');
assertSame('Keine Berechtigung: Solange die Gruppe „Datenschutzbeauftragte“ kein Mitglied hat, darf nur der Nextcloud-Admin den Demo-Content systemweit umschalten.', $deniedUser->getData()['error'] ?? null, 'Ohne DPO muss der Admin-Fallback-Fehlertext geliefert werden.');
assertSame(0, count($dispatcherU->dispatched), 'Bei 403 darf nichts gefeuert werden.');

echo "DemoContentAdminControllerTest: OK\n";
