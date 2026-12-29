<?php

declare(strict_types=1);

namespace OCA\FlzOrganization\Tests\Service;

use OCA\FlzOrganization\Calendar\CalendarContextSettingsService;
use OCA\FlzOrganization\Organization\AuthorizationSettingsService;
use OCA\FlzOrganization\Organization\OrganizationDefinition;
use OCA\FlzOrganization\Organization\OrganizationSettingsService;
use OCA\FlzOrganization\Service\OrganizationAdminService;
use OCA\FlzOrganization\Tests\FakeAppConfig;
use OCA\FlzOrganization\Tests\FakeGroupManager;
use OCA\FlzOrganization\Tests\FakeSystemConfig;

// Fachliche Invariante: Nextcloud-Gruppen werden ausschließlich über ihren
// Anzeigenamen umbenannt (GID bleibt stabil, alle Rollen-/Bereichs-/Identitäts-Referenzen
// bleiben gültig). Das Umbenennen geschieht serverseitig nur beim expliziten Speichern
// einer validen Definition; ungültige Namen oder nicht existierende Gruppen werden abgelehnt,
// ohne Gruppe oder persistierte Definition zu verändern. Das Formularfeld groupDisplayName
// landet nicht in der persistierten Definition.
// Ebene: Execution-Test gegen OrganizationAdminService mit FakeGroupManager/FakeAppConfig.
// Beweist: Umbenenn-Logik, Fehlerfälle, Nicht-Mutation, kein Leaken des Formularfelds.
// Beweist nicht: HTTP-/Controller-Schicht, echtes Nextcloud-Gruppen-Backend (DDEV-Smoke).

function makeRenameService(FakeGroupManager $groups, FakeAppConfig &$config): OrganizationAdminService {
    $config = new FakeAppConfig();
    $organization = new OrganizationSettingsService($config);
    $calendar = new CalendarContextSettingsService($config, new FakeSystemConfig());
    $authorization = new AuthorizationSettingsService($config, $organization);
    return new OrganizationAdminService($organization, $calendar, $authorization, $groups);
}

// Test 1 (positiv): Anzeigename einer vorhandenen Gruppe wird beim Speichern umbenannt.
$groups = new FakeGroupManager(['GF-AS', 'PDL']);
$service = makeRenameService($groups, $config);
$data = OrganizationDefinition::defaults()->toArray();
$data['roles']['gf_as']['groupDisplayName'] = 'GF Assistenz';
$result = $service->saveOrganizationDefinition($data);
assertSame(true, $result['success'], 'Saving with a group rename must succeed.');
assertSame('GF Assistenz', $groups->groups['GF-AS']->getDisplayName(), 'The group display name must be renamed.');
assertSame(1, $groups->groups['GF-AS']->setDisplayNameCalls, 'setDisplayName must be called exactly once.');
assertSame('GF-AS', $result['definition']->toArray()['roles']['gf_as']['groupId'], 'The group ID must stay stable across a rename.');
assertTrue(!array_key_exists('groupDisplayName', $result['definition']->toArray()['roles']['gf_as']), 'The form-only field groupDisplayName must not leak into the persisted definition.');

// Test 2 (No-op): unveränderter Anzeigename ruft setDisplayName nicht auf.
$groups = new FakeGroupManager(['GF-AS']);
$service = makeRenameService($groups, $config);
$data = OrganizationDefinition::defaults()->toArray();
$data['roles']['gf_as']['groupDisplayName'] = 'GF-AS';
$result = $service->saveOrganizationDefinition($data);
assertSame(true, $result['success'], 'Saving with an unchanged display name must succeed.');
assertSame(0, $groups->groups['GF-AS']->setDisplayNameCalls, 'An unchanged display name must not call setDisplayName.');

// Test 3 (negativ): leerer Anzeigename wird abgelehnt, Gruppe und Persistenz bleiben unverändert.
$groups = new FakeGroupManager(['GF-AS']);
$service = makeRenameService($groups, $config);
$data = OrganizationDefinition::defaults()->toArray();
$data['roles']['gf_as']['groupDisplayName'] = '   ';
$result = $service->saveOrganizationDefinition($data);
assertSame(false, $result['success'], 'An empty display name must be rejected.');
assertSame(1, count($result['errors']), 'An empty display name must produce exactly one error.');
assertSame('GF-AS', $groups->groups['GF-AS']->getDisplayName(), 'A rejected rename must not change the group.');
assertSame(0, $groups->groups['GF-AS']->setDisplayNameCalls, 'A rejected rename must not call setDisplayName.');
assertSame('', $config->getValueString('flz_organization', OrganizationSettingsService::CONFIG_KEY, ''), 'A rejected rename must not persist anything.');

// Test 4 (negativ): nicht existierende Gruppe (ohne new:-Präfix) wird abgelehnt.
$groups = new FakeGroupManager(['GF-AS']);
$service = makeRenameService($groups, $config);
$data = OrganizationDefinition::defaults()->toArray();
$data['roles']['gf_as']['groupId'] = 'Ghost';
$data['roles']['gf_as']['groupDisplayName'] = 'Geist';
$result = $service->saveOrganizationDefinition($data);
assertSame(false, $result['success'], 'Renaming a non-existing group must be rejected.');
assertTrue(!isset($groups->groups['Ghost']), 'A rejected rename must not create the group.');
assertSame('', $config->getValueString('flz_organization', OrganizationSettingsService::CONFIG_KEY, ''), 'A rejected rename must not persist anything.');

// Test 5 (positiv): new:-Gruppe wird angelegt und direkt mit dem Anzeigenamen versehen.
$groups = new FakeGroupManager([]);
$service = makeRenameService($groups, $config);
$data = OrganizationDefinition::defaults()->toArray();
$data['roles']['gf_as']['groupId'] = 'new:Vertrieb';
$data['roles']['gf_as']['groupDisplayName'] = 'Vertriebsteam';
$result = $service->saveOrganizationDefinition($data);
assertSame(true, $result['success'], 'Saving with a new group and display name must succeed.');
assertTrue(isset($groups->groups['Vertrieb']), 'The new group must be created.');
assertSame('Vertriebsteam', $groups->groups['Vertrieb']->getDisplayName(), 'The new group must carry the display name.');
assertSame('Vertrieb', $result['definition']->toArray()['roles']['gf_as']['groupId'], 'The definition must reference the resolved group ID.');

// Test 6 (negativ): schreibgeschützte Gruppe (setDisplayName schlägt fehl) wird gemeldet, nichts persistiert.
$groups = new FakeGroupManager([]);
$groups->groups['GF-AS'] = new \OCA\FlzOrganization\Tests\FakeGroup('GF-AS', false);
$service = makeRenameService($groups, $config);
$data = OrganizationDefinition::defaults()->toArray();
$data['roles']['gf_as']['groupDisplayName'] = 'Neu';
$result = $service->saveOrganizationDefinition($data);
assertSame(false, $result['success'], 'A failing setDisplayName must be reported as an error.');
assertSame('GF-AS', $groups->groups['GF-AS']->getDisplayName(), 'A failed rename must not change the display name.');
