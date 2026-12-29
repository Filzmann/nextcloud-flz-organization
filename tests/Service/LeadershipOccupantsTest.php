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
use OCA\FlzOrganization\Tests\FakeUser;
use OCA\FlzOrganization\Tests\TestCase;

// Service: leadershipOccupants()
// - staffBlock-Rolle mit Gruppenmitgliedern -> Besetzung mit uid + displayName
// - areaScoped-Leitungsrolle -> Besetzung je Bereich (Schnittmenge Rollengruppe ∩ Bereichsgruppe)
// - Person in mehreren Leitungszuordnungen (z. B. BL in Nordost UND West oder in zwei Rollen) -> multiPersons
// - Rollen ohne staffBlock werden nicht berücksichtigt
// - fehlende Gruppe -> leere Besetzung, kein Fehler

function makeLeadershipService(FakeGroupManager $groups, FakeAppConfig &$config): OrganizationAdminService
{
    $config = new FakeAppConfig();
    $organization = new OrganizationSettingsService($config);
    $calendar = new CalendarContextSettingsService($config, new FakeSystemConfig());
    $authorization = new AuthorizationSettingsService($config, $organization);
    return new OrganizationAdminService($organization, $calendar, $authorization, $groups);
}

$groups = new FakeGroupManager([
    'GF-AS', 'PDL', 'StvBL', 'BL',
    'Bereich-Nordost', 'Bereich-West',
    'Buero',
]);
$service = makeLeadershipService($groups, $config);
$service->saveOrganizationDefinition(OrganizationDefinition::defaults()->toArray());

$gf = new FakeUser('anna');
$gf->displayName = 'Anna GF';
$groups->groups['GF-AS']->members['anna'] = $gf;

$pdl = new FakeUser('bert');
$pdl->displayName = 'Bert PDL';
$groups->groups['PDL']->members['bert'] = $pdl;

// Eine Person ist BL in Nordost UND West
$bl = new FakeUser('claudia');
$bl->displayName = 'Claudia BL';
$groups->groups['BL']->members['claudia'] = $bl;
$groups->groups['Bereich-Nordost']->members['claudia'] = $bl;
$groups->groups['Bereich-West']->members['claudia'] = $bl;

// Büromitarbeiter ohne staffBlock-Rolle darf nicht auftauchen
$groups->groups['Buero']->members['dave'] = new FakeUser('dave');

$result = $service->leadershipOccupants();

TestCase::assertSame('anna', $result['roles']['gf_as']['occupants'][0]['uid'] ?? null, 'GF-AS Besetzung uid');
TestCase::assertSame('Anna GF', $result['roles']['gf_as']['occupants'][0]['displayName'] ?? null, 'GF-AS Besetzung displayName');
TestCase::assertSame([], $result['roles']['gf_as']['areas'] ?? null, 'nicht-bereichsbezogene Rolle hat keine Bereiche');

// bl bereichsbezogen: Nordost und West, aber nur wenn Person auch in BL-Gruppe
TestCase::assertSame('Claudia BL', $result['roles']['bl']['areas']['northeast'][0]['displayName'] ?? null, 'BL Nordost Besetzung');
TestCase::assertSame('Claudia BL', $result['roles']['bl']['areas']['west'][0]['displayName'] ?? null, 'BL West Besetzung');
TestCase::assertFalse(isset($result['roles']['bl']['areas']['south']), 'Bereich ohne Schnittmenge -> kein Eintrag');

// claudia hat zwei Zuordnungen (bl::northeast, bl::west) -> multiPersons
TestCase::assertSame(1, count($result['multiPersons']), 'genau eine Mehrfachbesetzung');
TestCase::assertSame('claudia', $result['multiPersons'][0]['uid'] ?? null, 'multiPerson uid');
TestCase::assertTrue(
    in_array('bl::northeast', $result['multiPersons'][0]['assignments'] ?? [], true)
    && in_array('bl::west', $result['multiPersons'][0]['assignments'] ?? [], true),
    'multiPerson assignments enthalten beide Bereiche'
);

// office ist keine staffBlock-Rolle
TestCase::assertFalse(isset($result['roles']['office']), 'Rolle ohne staffBlock wird nicht berücksichtigt');

// Person in zwei Rollen: bert zusätzlich StvBL -> multi mit Rollen-Zuordnungen
$groups->groups['StvBL']->members['bert'] = $pdl;
$result = $service->leadershipOccupants();
TestCase::assertSame(2, count($result['multiPersons']), 'zwei Mehrfachbesetzungen');
$bertMulti = null;
foreach ($result['multiPersons'] as $mp) {
    if (($mp['uid'] ?? '') === 'bert') {
        $bertMulti = $mp;
    }
}
TestCase::assertTrue($bertMulti !== null, 'bert als multiPerson erkannt');
TestCase::assertTrue(
    in_array('pdl', $bertMulti['assignments'] ?? [], true) && in_array('stvbl', $bertMulti['assignments'] ?? [], true),
    'bert assignments enthalten pdl und stvbl'
);

// fehlende Gruppe -> leere Besetzung, kein Fehler
unset($groups->groups['GF-AS']);
$result = $service->leadershipOccupants();
TestCase::assertSame([], $result['roles']['gf_as']['occupants'] ?? null, 'Fehlende Gruppe -> leere Besetzung ohne Fehler');

return true;
