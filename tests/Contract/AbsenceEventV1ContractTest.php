<?php

declare(strict_types=1);

// FR-02 Absence-V1-Eventverträge (AbsenceQueryEvent, AbsenceEmployeeDiscoveryEvent,
// AbsenceInterval): fail-closed ohne Listener (leere Ergebnisse, niemals Rechte oder
// Fallback-Daten), InvalidArgumentException bei Manipulation, Filterregeln (nur angefragte
// UIDs, halboffene Überlappung). Ebene: Contract-Test (Provider-Event + Consumer-Dispatch).

use OCA\FlzOrganization\PublicApi\V1\AbsenceEmployeeDiscoveryEvent;
use OCA\FlzOrganization\PublicApi\V1\AbsenceInterval;
use OCA\FlzOrganization\PublicApi\V1\AbsenceQueryEvent;
use OCA\FlzOrganization\PublicApi\V1\Contract;
use OCA\FlzOrganization\Tests\ListenerEventDispatcher;

$start = new DateTimeImmutable('2027-02-01T00:00:00+00:00');
$end = new DateTimeImmutable('2027-02-08T00:00:00+00:00');

// --- Manipulation: ungültige Eingaben werden mit InvalidArgumentException abgewiesen ---
assertThrows(
    static fn(): AbsenceQueryEvent => new AbsenceQueryEvent($end, $start, ['u1']),
    InvalidArgumentException::class,
    'A reversed query range must be rejected.',
);
assertThrows(
    static fn(): AbsenceEmployeeDiscoveryEvent => new AbsenceEmployeeDiscoveryEvent($end, $start),
    InvalidArgumentException::class,
    'A reversed discovery range must be rejected.',
);
assertThrows(
    static fn(): AbsenceInterval => new AbsenceInterval('', $start, $end, AbsenceInterval::STATUS_APPROVED),
    InvalidArgumentException::class,
    'An empty employee UID must be rejected.',
);
assertThrows(
    static fn(): AbsenceInterval => new AbsenceInterval('u1', $end, $start, AbsenceInterval::STATUS_APPROVED),
    InvalidArgumentException::class,
    'A reversed interval must be rejected.',
);
assertThrows(
    static fn(): AbsenceInterval => new AbsenceInterval('u1', $start, $end, 'bogus'),
    InvalidArgumentException::class,
    'An unknown absence status must be rejected.',
);

// --- Fail-closed: ohne Listener bleiben die Ergebnisse leer (kein Fehler, kein Fallback) ---
$noListeners = new ListenerEventDispatcher();

$absenceQuery = new AbsenceQueryEvent($start, $end, ['u1']);
$noListeners->dispatchTyped($absenceQuery);
assertSame([], $absenceQuery->absences(), 'Absence query without listeners must stay empty (fail-closed).');

$discovery = new AbsenceEmployeeDiscoveryEvent($start, $end);
$noListeners->dispatchTyped($discovery);
assertSame([], $discovery->employeeUids(), 'Discovery without listeners must stay empty (fail-closed).');

// --- Positiv: aktiver Listener füllt das Event; Consumer sieht die Daten ---
$withListener = new ListenerEventDispatcher();
$withListener->listeners[] = static function (object $event) use ($start, $end): void {
    if ($event instanceof AbsenceQueryEvent) {
        $event->add(new AbsenceInterval('u1', $start, $end, AbsenceInterval::STATUS_APPROVED));
    }
    if ($event instanceof AbsenceEmployeeDiscoveryEvent) {
        $event->provide(['u1', 'u2']);
    }
};
$activeQuery = new AbsenceQueryEvent($start, $end, ['u1']);
$withListener->dispatchTyped($activeQuery);
assertSame(['u1'], array_map(static fn(AbsenceInterval $a): string => $a->employeeUid(), $activeQuery->absences()), 'Active listener results must reach the consumer.');
$activeDiscovery = new AbsenceEmployeeDiscoveryEvent($start, $end);
$withListener->dispatchTyped($activeDiscovery);
assertSame(['u1', 'u2'], $activeDiscovery->employeeUids(), 'Active discovery listener must reach the consumer.');

// --- Filterregeln: nur angefragte UIDs, halboffene Überlappung [start, end) ---
$query = new AbsenceQueryEvent($start, $end, ['u1']);
$query->add(new AbsenceInterval('u-unbekannt', $start, $end, AbsenceInterval::STATUS_APPROVED));
$query->add(new AbsenceInterval('u1', $end, $end->add(new DateInterval('P1D')), AbsenceInterval::STATUS_APPROVED));
assertSame([], $query->absences(), 'Unrequested UIDs and intervals starting exactly at the half-open end must be ignored.');
$boundary = new AbsenceInterval('u1', $start->sub(new DateInterval('P1D')), $start->add(new DateInterval('P1D')), AbsenceInterval::STATUS_PLANNED);
$query->add($boundary);
assertSame(1, count($query->absences()), 'An interval overlapping the query start must be included.');

// --- Discovery: provide() normalisiert (trim, dedup, sort, leere ignorieren) ---
$discoveryEvent = new AbsenceEmployeeDiscoveryEvent($start, $end);
$discoveryEvent->provide([' b ', 'a', 'a', '', '   ']);
assertSame(['a', 'b'], $discoveryEvent->employeeUids(), 'Discovery UIDs must be trimmed, deduplicated and sorted.');

// --- AbsenceInterval: Status-Marker und Serialisierung sind Vertragsbestandteil ---
$approved = new AbsenceInterval('u1', $start, $end, AbsenceInterval::STATUS_APPROVED);
assertTrue($approved->approved(), 'Approved status must be exposed.');
assertSame('U', $approved->toArray()['marker'], 'Approved marker must stay stable within V1.');
assertTrue($approved->toArray()['blocks'], 'Approved absences must block.');
$planned = new AbsenceInterval('u1', $start, $end, AbsenceInterval::STATUS_PLANNED);
assertTrue(!$planned->approved(), 'Planned status must not be approved.');
assertSame('U?', $planned->toArray()['marker'], 'Planned marker must stay stable within V1.');
assertTrue(!$planned->toArray()['blocks'], 'Planned absences must not block.');
$intervalKeys = array_keys($approved->toArray());
sort($intervalKeys);
assertSame(['blocks', 'employeeUid', 'end', 'label', 'marker', 'start', 'status'], $intervalKeys, 'The interval payload keys are contractual; V1 changes must stay additive.');

// --- Versions-Handshake pro Eventvertrag ---
assertSame(Contract::VERSION, $query->contractVersion(), 'AbsenceQueryEvent must advertise the app-wide V1 contract version.');
assertSame(Contract::VERSION, $discoveryEvent->contractVersion(), 'AbsenceEmployeeDiscoveryEvent must advertise the app-wide V1 contract version.');
