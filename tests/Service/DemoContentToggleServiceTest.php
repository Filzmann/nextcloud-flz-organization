<?php

declare(strict_types=1);

// Fachliche Invariante (DC-01, Korrektur Simon 19.12.2026): Die zentrale kollektive
// Demo-Content-Steuerung liegt im Adminbereich von flz_organization. Jede Aktion prüft
// serverseitig ERNEUT die Mitgliedschaft des schaltenden Users in der nativen Gruppe
// 'Datenschutzbeauftragte' (deny by default, fail-closed auch bei Backend-Fehlern). Die
// Umschaltung erfolgt AUSSCHLIESSLICH über IEventDispatcher->dispatchTyped(new
// DemoContentStateChangedEvent($active)) plus Audit-Log mit strukturiertem Kontext
// (actor, timestamp, Zielzustand). Fremde App-Daten werden nie direkt verändert.
// Ebene: Service-Test mit In-Memory-Fakes.

use OCA\FlzOrganization\AppInfo\Application;
use OCA\FlzOrganization\Service\DemoContentToggleService;
use OCA\FlzOrganization\Tests\FakeAppConfig;
use OCA\FlzOrganization\Tests\FakeGroupManager;
use OCA\FlzOrganization\Tests\FakeTimeFactory;
use OCA\FlzOrganization\Tests\FakeUser;
use OCA\FlzOrganization\Tests\FakeUserSession;
use OCA\FlzOrganization\Tests\RecordingEventDispatcher;
use OCA\FlzOrganization\Tests\RecordingLogger;
use OCA\FlzOrganization\Vendor\Filzmann\Shared\Event\DemoContentStateChangedEvent;

function makeToggleService(
    FakeUserSession $session,
    FakeGroupManager $groups,
    RecordingEventDispatcher $dispatcher,
    FakeAppConfig $config,
    RecordingLogger $logger,
): DemoContentToggleService {
    return new DemoContentToggleService($session, $groups, $dispatcher, $config, $logger, new FakeTimeFactory());
}

// --- Positiv: DPO schaltet um -> genau ein Event mit richtigem Zustand, eigener Status gesetzt, Audit-Eintrag ---
$config = new FakeAppConfig();
$dispatcher = new RecordingEventDispatcher();
$logger = new RecordingLogger();
$groups = new FakeGroupManager(['Datenschutzbeauftragte']);
$groups->addMembership('dpo-1', 'Datenschutzbeauftragte');
$service = makeToggleService(new FakeUserSession(new FakeUser('dpo-1')), $groups, $dispatcher, $config, $logger);

assertSame(false, $service->isActive(), 'Ohne gespeicherten Zustand ist der Demo-Content deaktiviert (deny by default).');

$result = $service->setActive(true);
assertSame(200, $result['status'], 'DPO darf den Demo-Content aktivieren.');
assertSame(true, $result['active'], 'Rückgabe muss den neuen Zielzustand tragen.');
assertSame(1, count($dispatcher->dispatched), 'Es muss GENAU EIN Event gefeuert werden.');
$event = $dispatcher->dispatched[0];
assertTrue($event instanceof DemoContentStateChangedEvent, 'Das Event muss das gemeinsame Vendor-Event sein.');
assertSame(true, $event->isActive(), 'Das Event muss den Zielzustand true tragen.');
assertSame(true, $config->getValueBool(Application::APP_ID, DemoContentToggleService::SYSTEMWIDE_ACTIVE_KEY, false), 'Der eigene AppConfig-Status muss auf aktiv gesetzt sein.');
assertSame(true, $service->isActive(), 'isActive() muss den persistierten Zustand liefern.');

$audit = $logger->byLevel('info');
assertSame(1, count($audit), 'Erfolgreiche Umschaltung muss genau einen Audit-Eintrag (info) erzeugen.');
$auditContext = $audit[0]['context'];
assertSame('dpo-1', $auditContext['actor'] ?? null, 'Audit-Eintrag muss den Actor tragen.');
assertSame(true, $auditContext['active'] ?? null, 'Audit-Eintrag muss den Zielzustand tragen.');
assertTrue(is_string($auditContext['timestamp'] ?? null) && $auditContext['timestamp'] !== '', 'Audit-Eintrag muss den Zeitpunkt tragen.');
assertSame(Application::APP_ID, $auditContext['app'] ?? null, 'Audit-Eintrag muss die App tragen.');

$resultOff = $service->setActive(false);
assertSame(200, $resultOff['status'], 'DPO darf den Demo-Content deaktivieren.');
assertSame(2, count($dispatcher->dispatched), 'Auch die Deaktivierung muss genau ein Event feuern.');
assertSame(false, $dispatcher->dispatched[1]->isActive(), 'Das zweite Event muss den Zielzustand false tragen.');
assertSame(false, $config->getValueBool(Application::APP_ID, DemoContentToggleService::SYSTEMWIDE_ACTIVE_KEY, true), 'Der eigene AppConfig-Status muss auf deaktiviert gesetzt sein.');
assertSame(2, count($logger->byLevel('info')), 'Jede erfolgreiche Umschaltung erzeugt einen Audit-Eintrag.');

// --- Negativ: Nicht-DPO -> 403, nichts gefeuert, nichts geändert, kein Audit-info ---
$config2 = new FakeAppConfig();
$dispatcher2 = new RecordingEventDispatcher();
$logger2 = new RecordingLogger();
$groups2 = new FakeGroupManager(['Datenschutzbeauftragte']);
$service2 = makeToggleService(new FakeUserSession(new FakeUser('user-1')), $groups2, $dispatcher2, $config2, $logger2);
$resultDenied = $service2->setActive(true);
assertSame(403, $resultDenied['status'], 'Nicht-DPO muss mit 403 abgelehnt werden.');
assertSame(0, count($dispatcher2->dispatched), 'Bei Verweigerung darf kein Event gefeuert werden.');
assertSame(false, $config2->has(Application::APP_ID, DemoContentToggleService::SYSTEMWIDE_ACTIVE_KEY), 'Bei Verweigerung darf kein Zustand persistiert werden.');
assertSame(0, count($logger2->byLevel('info')), 'Bei Verweigerung darf kein Erfolgs-Audit entstehen.');
assertSame(1, count($logger2->byLevel('warning')), 'Verweigerungen werden als Security-Event protokolliert.');
assertSame('user-1', $logger2->byLevel('warning')[0]['context']['actor'] ?? null, 'Verweisungs-Log muss den Actor tragen.');

// --- Negativ: Gruppe fehlt -> 403 (deny by default) ---
$config3 = new FakeAppConfig();
$dispatcher3 = new RecordingEventDispatcher();
$logger3 = new RecordingLogger();
$groups3 = new FakeGroupManager([]); // Gruppe 'Datenschutzbeauftragte' existiert nicht
$service3 = makeToggleService(new FakeUserSession(new FakeUser('dpo-1')), $groups3, $dispatcher3, $config3, $logger3);
assertSame(false, $service3->isPrivacyOfficer(new FakeUser('dpo-1')), 'Ohne die native Gruppe darf niemand DPO sein.');
$resultMissingGroup = $service3->setActive(true);
assertSame(403, $resultMissingGroup['status'], 'Fehlende Gruppe muss fail-closed mit 403 enden.');
assertSame(0, count($dispatcher3->dispatched), 'Bei fehlender Gruppe darf kein Event gefeuert werden.');

// --- Negativ: Backend-Fehler bei der Gruppenprüfung -> fail-closed 403 ---
$config4 = new FakeAppConfig();
$dispatcher4 = new RecordingEventDispatcher();
$logger4 = new RecordingLogger();
$groups4 = new FakeGroupManager(['Datenschutzbeauftragte']);
$groups4->addMembership('dpo-1', 'Datenschutzbeauftragte');
$groups4->throwOnAccess = true;
$service4 = makeToggleService(new FakeUserSession(new FakeUser('dpo-1')), $groups4, $dispatcher4, $config4, $logger4);
assertSame(false, $service4->isPrivacyOfficer(new FakeUser('dpo-1')), 'Backend-Fehler muss fail-closed als "nicht DPO" werten.');
$resultBackendError = $service4->setActive(true);
assertSame(403, $resultBackendError['status'], 'Backend-Fehler darf nicht zur Umschaltung führen.');
assertSame(0, count($dispatcher4->dispatched), 'Bei Backend-Fehler darf kein Event gefeuert werden.');
assertSame(false, $config4->has(Application::APP_ID, DemoContentToggleService::SYSTEMWIDE_ACTIVE_KEY), 'Bei Backend-Fehler darf nichts persistiert werden.');

// --- Negativ: keine Session -> 403 ---
$config5 = new FakeAppConfig();
$dispatcher5 = new RecordingEventDispatcher();
$service5 = makeToggleService(new FakeUserSession(null), new FakeGroupManager(['Datenschutzbeauftragte']), $dispatcher5, $config5, new RecordingLogger());
assertSame(403, $service5->setActive(true)['status'], 'Ohne eingeloggten User darf niemand umschalten.');
assertSame(0, count($dispatcher5->dispatched), 'Ohne Session darf kein Event gefeuert werden.');

// --- Negativ: Event-Versand schlägt fehl -> 500, Zustand bleibt unverändert, Fehler-Log ---
$config6 = new FakeAppConfig();
$dispatcher6 = new RecordingEventDispatcher();
$dispatcher6->throwOnDispatch = true;
$logger6 = new RecordingLogger();
$groups6 = new FakeGroupManager(['Datenschutzbeauftragte']);
$groups6->addMembership('dpo-1', 'Datenschutzbeauftragte');
$service6 = makeToggleService(new FakeUserSession(new FakeUser('dpo-1')), $groups6, $dispatcher6, $config6, $logger6);
$resultDispatchError = $service6->setActive(true);
assertSame(500, $resultDispatchError['status'], 'Fehlschlagender Event-Versand muss mit 500 enden.');
assertSame(false, $config6->has(Application::APP_ID, DemoContentToggleService::SYSTEMWIDE_ACTIVE_KEY), 'Bei Event-Fehler darf der Zustand nicht persistiert werden (fail-closed).');
assertSame(0, count($logger6->byLevel('info')), 'Bei Event-Fehler darf kein Erfolgs-Audit entstehen.');
assertSame(1, count($logger6->byLevel('error')), 'Event-Fehler muss als error protokolliert werden.');

echo "DemoContentToggleServiceTest: OK\n";
