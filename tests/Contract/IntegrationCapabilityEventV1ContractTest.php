<?php

declare(strict_types=1);

// FR-02 IntegrationCapabilityQueryEvent/IntegrationCapabilities V1: fail-closed ohne
// Listener (leere Verfügbarkeit, niemals Rechte), InvalidArgumentException bei Manipulation,
// nur angefragte Capability-Schlüssel sichtbar. Ebene: Contract-Test (Provider-Event +
// Consumer-Dispatch).

use OCA\FlzOrganization\PublicApi\V1\Contract;
use OCA\FlzOrganization\PublicApi\V1\IntegrationCapabilities;
use OCA\FlzOrganization\PublicApi\V1\IntegrationCapabilityQueryEvent;
use OCA\FlzOrganization\Tests\ListenerEventDispatcher;

// --- Stabile öffentliche Capability-Schlüssel (V1-Vertrag) ---
assertSame(
    ['absence.read', 'schedule.conflicts.read', 'schedule.block.write', 'room.availability.read', 'room.booking.write', 'assistant.schedule.read'],
    IntegrationCapabilities::all(),
    'The capability keys and their order are contractual; V1 changes must stay additive.',
);

// --- Fail-closed: ohne Listener ist die Verfügbarkeit leer und erteilt keine Rechte ---
$noListeners = new ListenerEventDispatcher();
$capQuery = new IntegrationCapabilityQueryEvent(IntegrationCapabilities::all());
$noListeners->dispatchTyped($capQuery);
assertSame([], $capQuery->available(), 'Capability query without listeners must stay empty (fail-closed).');
assertTrue(!$capQuery->isAvailable(IntegrationCapabilities::ABSENCE_READ), 'Without listeners no capability may report available.');

// --- Manipulation: leere Provider-ID wird abgewiesen ---
assertThrows(
    static function (): void {
        $event = new IntegrationCapabilityQueryEvent(['absence.read']);
        $event->provide('', ['absence.read']);
    },
    InvalidArgumentException::class,
    'An empty provider app ID must be rejected.',
);

// --- Nur angefragte Capability-Schlüssel sind sichtbar ---
$requested = new IntegrationCapabilityQueryEvent(['absence.read']);
$requested->provide('flzurlaub', ['absence.read', 'room.booking.write']);
assertSame(['flzurlaub'], $requested->providersFor('absence.read'), 'Requested capabilities must expose their providers.');
assertSame([], $requested->providersFor('room.booking.write'), 'Unrequested capabilities must remain invisible.');
assertSame(['absence.read' => ['flzurlaub']], $requested->available(), 'available() must only contain requested capabilities with providers.');

// --- Positiv: aktiver Listener meldet nur Fähigkeiten, die er im aktiven Zustand anbietet ---
$withListener = new ListenerEventDispatcher();
$withListener->listeners[] = static function (object $event): void {
    if ($event instanceof IntegrationCapabilityQueryEvent) {
        $event->provide('flzrooms', [IntegrationCapabilities::ROOM_BOOKING_WRITE, 'unbekannte_faehigkeit']);
    }
};
$activeQuery = new IntegrationCapabilityQueryEvent([IntegrationCapabilities::ROOM_BOOKING_WRITE]);
$withListener->dispatchTyped($activeQuery);
assertSame(['flzrooms'], $activeQuery->providersFor(IntegrationCapabilities::ROOM_BOOKING_WRITE), 'Active listener capabilities must reach the consumer.');
assertTrue($activeQuery->isAvailable(IntegrationCapabilities::ROOM_BOOKING_WRITE), 'A provided requested capability must be available.');
assertSame([], $activeQuery->providersFor('unbekannte_faehigkeit'), 'Unknown capability keys must stay invisible.');

// --- Verfügbarkeit ist keine Berechtigung: das Ergebnis enthält ausschließlich Capability -> Provider-IDs ---
foreach ($activeQuery->available() as $capability => $providers) {
    assertTrue(is_string($capability), 'Capability keys must be strings.');
    assertTrue(is_array($providers) && $providers === array_values($providers), 'Providers must be a plain list.');
    foreach ($providers as $provider) {
        assertTrue(is_string($provider) && preg_match('/^[a-z][a-z0-9_]{0,63}$/', $provider) === 1, 'Provider entries must be app IDs, never permission flags.');
    }
}

// --- Versions-Handshake pro Eventvertrag ---
assertSame(Contract::VERSION, $capQuery->contractVersion(), 'IntegrationCapabilityQueryEvent must advertise the app-wide V1 contract version.');
