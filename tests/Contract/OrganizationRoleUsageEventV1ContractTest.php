<?php

declare(strict_types=1);

namespace OCA\FlzOrganization\Tests\Contract;

use OCA\FlzOrganization\PublicApi\V1\Contract;
use OCA\FlzOrganization\PublicApi\V1\OrganizationRoleUsageQueryEvent;

// Vertrag: OrganizationRoleUsageQueryEvent meldet contractVersion() === Contract::VERSION.
// Provider melden tatsächlich von App-Logik verwendete Rollenschlüssel samt App-ID;
// usedRoleKeys() liefert roleKey => sortierte Provider-Liste, isUsed()/usedBy()fail-closed.
// Leere App-IDs und leere Schlüssel werden abgelehnt bzw. gefiltert.
// Ebene: Contract-Test des öffentlichen V1-Events (Handshake + Semantik + Negativfälle).

$event = new OrganizationRoleUsageQueryEvent();
assertSame(Contract::VERSION, $event->contractVersion(), 'OrganizationRoleUsageQueryEvent must advertise the app-wide V1 contract version.');
assertSame([], $event->usedRoleKeys(), 'Without providers the usage map must be empty (fail-closed).');
assertSame(false, $event->isUsed('gf_as'), 'isUsed must be false without providers.');

$event->provideUsedRoleKeys('flz_akut', ['gf_as', 'pdl', 'gf_as', '']);
$event->provideUsedRoleKeys('flzroom', ['pdl']);
$event->provideUsedRoleKeys('flzrecruitment', []);
assertSame(['gf_as' => ['flz_akut'], 'pdl' => ['flz_akut', 'flzroom']], $event->usedRoleKeys(), 'usedRoleKeys must map each role key to the sorted provider list, deduplicated, empty keys filtered.');
assertSame(true, $event->isUsed('pdl'), 'isUsed must be true for a reported role key.');
assertSame(['flz_akut', 'flzroom'], $event->usedBy('pdl'), 'usedBy must list all providers of a role key.');
assertSame([], $event->usedBy('unbekannt'), 'usedBy must be empty for an unknown role key.');

// Negativ: leere Provider-App-ID wird abgelehnt.
$thrown = false;
try {
    $event->provideUsedRoleKeys('', ['gf_as']);
} catch (\InvalidArgumentException $e) {
    $thrown = true;
}
assertTrue($thrown, 'An empty provider app ID must be rejected.');
