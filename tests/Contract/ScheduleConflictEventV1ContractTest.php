<?php

declare(strict_types=1);

// FR-02 ScheduleConflictQueryEvent/ScheduleConflict V1: fail-closed ohne Listener,
// InvalidArgumentException bei Manipulation, Self-Echo-Unterdrückung des Requesters.
// Ebene: Contract-Test (Provider-Event + Consumer-Dispatch).

use OCA\FlzOrganization\PublicApi\V1\Contract;
use OCA\FlzOrganization\PublicApi\V1\ScheduleConflict;
use OCA\FlzOrganization\PublicApi\V1\ScheduleConflictQueryEvent;
use OCA\FlzOrganization\Tests\ListenerEventDispatcher;

$start = new DateTimeImmutable('2027-02-01T00:00:00+00:00');
$end = new DateTimeImmutable('2027-02-08T00:00:00+00:00');

// --- Manipulation: ungültige Eingaben werden mit InvalidArgumentException abgewiesen ---
assertThrows(
    static fn(): ScheduleConflictQueryEvent => new ScheduleConflictQueryEvent('', $start, $end),
    InvalidArgumentException::class,
    'An empty employee UID must be rejected.',
);
assertThrows(
    static fn(): ScheduleConflictQueryEvent => new ScheduleConflictQueryEvent('u1', $end, $start),
    InvalidArgumentException::class,
    'A reversed range must be rejected.',
);
assertThrows(
    static fn(): ScheduleConflictQueryEvent => new ScheduleConflictQueryEvent('u1', $start, $end, 'Bad App!'),
    InvalidArgumentException::class,
    'A malformed requester app ID must be rejected.',
);
assertThrows(
    static fn(): ScheduleConflict => new ScheduleConflict('bogus', $start, $end),
    InvalidArgumentException::class,
    'An unknown conflict type must be rejected.',
);
assertThrows(
    static fn(): ScheduleConflict => new ScheduleConflict('shift', $end, $start),
    InvalidArgumentException::class,
    'A reversed conflict interval must be rejected.',
);
assertThrows(
    static fn(): ScheduleConflict => new ScheduleConflict('shift', $start, $end, '', '1Invalid'),
    InvalidArgumentException::class,
    'A malformed source app ID must be rejected.',
);

// --- Fail-closed: ohne Listener bleibt die Konfliktliste leer (kein Fehler, kein Fallback) ---
$noListeners = new ListenerEventDispatcher();
$conflictQuery = new ScheduleConflictQueryEvent('u1', $start, $end, 'flzcalendar');
$noListeners->dispatchTyped($conflictQuery);
assertSame([], $conflictQuery->conflicts(), 'Conflict query without listeners must stay empty (fail-closed).');

// --- Positiv: aktiver Listener füllt das Event ---
$withListener = new ListenerEventDispatcher();
$withListener->listeners[] = static function (object $event) use ($start, $end): void {
    if ($event instanceof ScheduleConflictQueryEvent) {
        $event->add(new ScheduleConflict('shift', $start, $end, 'External', 'flzplaner'));
    }
};
$activeQuery = new ScheduleConflictQueryEvent('u1', $start, $end, 'flzcalendar');
$withListener->dispatchTyped($activeQuery);
assertSame(['flzplaner'], array_map(static fn(ScheduleConflict $c): string => $c->sourceAppId(), $activeQuery->conflicts()), 'Active listener conflicts must reach the consumer.');

// --- Self-Echo-Unterdrückung: Konflikte der anfragenden App selbst werden ignoriert ---
$query = new ScheduleConflictQueryEvent('u1', $start, $end, 'flzcalendar');
$query->add(new ScheduleConflict('appointment', $start, $end, 'Own', 'flzcalendar'));
$query->add(new ScheduleConflict('shift', $start, $end, 'External', 'flzplaner'));
assertSame(['flzplaner'], array_map(static fn(ScheduleConflict $c): string => $c->sourceAppId(), $query->conflicts()), 'Requester self-echoes must be suppressed.');
$noRequester = new ScheduleConflictQueryEvent('u1', $start, $end);
$noRequester->add(new ScheduleConflict('appointment', $start, $end, 'Own', 'flzcalendar'));
assertSame(1, count($noRequester->conflicts()), 'Without a requester app ID no conflict is suppressed.');

// --- Serialisierung ist Vertragsbestandteil (nur additive Änderungen) ---
$conflict = new ScheduleConflict('shift', $start, $end, 'External', 'flzplaner');
$conflictKeys = array_keys($conflict->toArray());
sort($conflictKeys);
assertSame(['end', 'label', 'sourceAppId', 'start', 'type'], $conflictKeys, 'The conflict payload keys are contractual; V1 changes must stay additive.');
assertSame('shift', $conflict->toArray()['type'], 'Conflict type must serialize unchanged.');

// --- Versions-Handshake pro Eventvertrag ---
assertSame(Contract::VERSION, $query->contractVersion(), 'ScheduleConflictQueryEvent must advertise the app-wide V1 contract version.');
