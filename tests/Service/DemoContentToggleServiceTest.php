<?php

declare(strict_types=1);

// Fachliche Invariante (DC-01, Korrektur Simon 19.12.2026): Die zentrale kollektive
// Demo-Content-Steuerung liegt im Adminbereich von flz_organization. Jede Aktion prüft
// serverseitig ERNEUT canToggle(uid) des schaltenden Users (deny by default, fail-closed
// auch bei Backend-Fehlern). canToggle(uid) ist genau dann true, wenn uid Mitglied der
// nativen Gruppe 'Datenschutzbeauftragte' ist ODER die Gruppe fehlt/leer ist UND uid
// nativer Nextcloud-Admin ist (Admin-Fallback, solange kein DPO existiert — Regel Simon
// 19.12.2026). Die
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

// === Admin-Fallback (Regel Simon 19.12.2026): Solange KEIN DPO existiert, darf der Admin
// nicht ausgesperrt werden. canToggle(uid) = DPO-Mitglied ODER (Gruppe fehlt/leer UND Admin). ===

// Fall 1: DPO-Mitglied -> erlaubt.
$g1 = new FakeGroupManager(['Datenschutzbeauftragte']);
$g1->addMembership('dpo-1', 'Datenschutzbeauftragte');
$s1 = makeToggleService(new FakeUserSession(new FakeUser('dpo-1')), $g1, new RecordingEventDispatcher(), new FakeAppConfig(), new RecordingLogger());
assertSame(true, $s1->canToggle('dpo-1'), 'DPO-Mitglied darf umschalten.');

// Fall 2: Admin + DPO-Gruppe existiert MIT Mitglied -> verweigert (deny by default sobald ein DPO existiert).
$g2 = new FakeGroupManager(['Datenschutzbeauftragte']);
$g2->addMembership('dpo-1', 'Datenschutzbeauftragte');
$g2->admins['admin-1'] = true;
$s2 = makeToggleService(new FakeUserSession(new FakeUser('admin-1')), $g2, new RecordingEventDispatcher(), new FakeAppConfig(), new RecordingLogger());
assertSame(false, $s2->canToggle('admin-1'), 'Sobald die DPO-Gruppe mindestens ein Mitglied hat, genügt Admin allein nicht mehr.');

// Fall 3: Admin + DPO-Gruppe existiert, aber LEER -> erlaubt (Admin-Fallback).
$g3 = new FakeGroupManager(['Datenschutzbeauftragte']);
$g3->admins['admin-1'] = true;
$s3 = makeToggleService(new FakeUserSession(new FakeUser('admin-1')), $g3, new RecordingEventDispatcher(), new FakeAppConfig(), new RecordingLogger());
assertSame(true, $s3->canToggle('admin-1'), 'Admin darf umschalten, solange die DPO-Gruppe leer ist.');

// Fall 4: Admin + DPO-Gruppe fehlt komplett -> erlaubt (Admin-Fallback).
$g4 = new FakeGroupManager([]);
$g4->admins['admin-1'] = true;
$s4 = makeToggleService(new FakeUserSession(new FakeUser('admin-1')), $g4, new RecordingEventDispatcher(), new FakeAppConfig(), new RecordingLogger());
assertSame(true, $s4->canToggle('admin-1'), 'Admin darf umschalten, solange die DPO-Gruppe nicht existiert.');

// Fall 5: Nicht-Admin + leere DPO-Gruppe -> verweigert.
$g5 = new FakeGroupManager(['Datenschutzbeauftragte']);
$s5 = makeToggleService(new FakeUserSession(new FakeUser('user-1')), $g5, new RecordingEventDispatcher(), new FakeAppConfig(), new RecordingLogger());
assertSame(false, $s5->canToggle('user-1'), 'Nicht-Admin darf nicht umschalten, solange kein DPO existiert.');

// Fall 6: DPO-Mitglied bei voller Gruppe (mehrere Mitglieder) -> erlaubt.
$g6 = new FakeGroupManager(['Datenschutzbeauftragte']);
$g6->addMembership('dpo-1', 'Datenschutzbeauftragte');
$g6->addMembership('dpo-2', 'Datenschutzbeauftragte');
$s6 = makeToggleService(new FakeUserSession(new FakeUser('dpo-2')), $g6, new RecordingEventDispatcher(), new FakeAppConfig(), new RecordingLogger());
assertSame(true, $s6->canToggle('dpo-2'), 'DPO-Mitglied darf auch bei voller DPO-Gruppe umschalten.');

// Fall 7: Backend-Fehler -> verweigert (fail-closed), auch für einen Admin.
$g7 = new FakeGroupManager(['Datenschutzbeauftragte']);
$g7->admins['admin-1'] = true;
$g7->throwOnAccess = true;
$s7 = makeToggleService(new FakeUserSession(new FakeUser('admin-1')), $g7, new RecordingEventDispatcher(), new FakeAppConfig(), new RecordingLogger());
assertSame(false, $s7->canToggle('admin-1'), 'Backend-Fehler muss fail-closed liefern (auch für Admins).');

// setActive nutzt serverseitig die Session-UID + canToggle: Admin OHNE DPO-Gruppe darf umschalten.
$configF = new FakeAppConfig();
$dispatcherF = new RecordingEventDispatcher();
$loggerF = new RecordingLogger();
$gF = new FakeGroupManager([]); // keine DPO-Gruppe
$gF->admins['admin-1'] = true;
$sF = makeToggleService(new FakeUserSession(new FakeUser('admin-1')), $gF, $dispatcherF, $configF, $loggerF);
assertSame(true, $sF->canCurrentUserToggle(), 'Admin ohne DPO-Gruppe darf laut canCurrentUserToggle umschalten.');
$resultAdminFallback = $sF->setActive(true);
assertSame(200, $resultAdminFallback['status'], 'Admin darf umschalten, solange kein DPO existiert.');
assertSame(1, count($dispatcherF->dispatched), 'Admin-Fallback muss genau ein Event feuern.');
assertSame(true, $configF->getValueBool(Application::APP_ID, DemoContentToggleService::SYSTEMWIDE_ACTIVE_KEY, false), 'Admin-Fallback muss den Zustand persistieren.');
assertSame(1, count($loggerF->byLevel('info')), 'Admin-Fallback muss einen Audit-Eintrag erzeugen.');

// setActive: Admin MIT DPO-Mitglied in der Gruppe -> 403, nichts gefeuert, DPO-Fehlertext.
$configG = new FakeAppConfig();
$dispatcherG = new RecordingEventDispatcher();
$loggerG = new RecordingLogger();
$gG = new FakeGroupManager(['Datenschutzbeauftragte']);
$gG->addMembership('dpo-1', 'Datenschutzbeauftragte');
$gG->admins['admin-1'] = true;
$sG = makeToggleService(new FakeUserSession(new FakeUser('admin-1')), $gG, $dispatcherG, $configG, $loggerG);
assertSame(false, $sG->canCurrentUserToggle(), 'Admin allein genügt nicht mehr, sobald ein DPO existiert.');
$resultAdminDenied = $sG->setActive(true);
assertSame(403, $resultAdminDenied['status'], 'Admin muss mit 403 abgelehnt werden, sobald die DPO-Gruppe ein Mitglied hat.');
assertSame(0, count($dispatcherG->dispatched), 'Bei 403 darf kein Event gefeuert werden.');
assertSame(false, $configG->has(Application::APP_ID, DemoContentToggleService::SYSTEMWIDE_ACTIVE_KEY), 'Bei 403 darf nichts persistiert werden.');
assertSame('Keine Berechtigung: Nur Mitglieder der Gruppe „Datenschutzbeauftragte“ dürfen den Demo-Content systemweit umschalten.', $resultAdminDenied['error'] ?? null, 'Mit DPO-Mitglied muss der DPO-only-Fehlertext geliefert werden.');

// setActive: Nicht-Admin ohne DPO-Gruppe -> 403 mit Admin-Fallback-Fehlertext.
$configH = new FakeAppConfig();
$dispatcherH = new RecordingEventDispatcher();
$gH = new FakeGroupManager([]);
$sH = makeToggleService(new FakeUserSession(new FakeUser('user-1')), $gH, $dispatcherH, $configH, new RecordingLogger());
$resultNoDpoDenied = $sH->setActive(true);
assertSame(403, $resultNoDpoDenied['status'], 'Nicht-Admin muss auch ohne DPO-Gruppe mit 403 abgelehnt werden.');
assertSame('Keine Berechtigung: Solange die Gruppe „Datenschutzbeauftragte“ kein Mitglied hat, darf nur der Nextcloud-Admin den Demo-Content systemweit umschalten.', $resultNoDpoDenied['error'] ?? null, 'Ohne DPO muss der Admin-Fallback-Fehlertext geliefert werden.');
assertSame(0, count($dispatcherH->dispatched), 'Bei 403 darf kein Event gefeuert werden.');

echo "DemoContentToggleServiceTest: OK\n";
