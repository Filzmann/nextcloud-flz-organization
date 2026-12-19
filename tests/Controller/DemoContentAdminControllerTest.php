<?php

declare(strict_types=1);

// Fachliche Invariante: Der zentrale Demo-Content-Schalter (Adminbereich
// flz_organization, DC-01) ist serverseitig gegen die Gruppe 'Datenschutzbeauftragte'
// abgesichert (deny by default), manipulierte Zielzustände werden mit 400 abgelehnt,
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
    return new DemoContentAdminController(new class implements IRequest {}, $service);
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

echo "DemoContentAdminControllerTest: OK\n";
