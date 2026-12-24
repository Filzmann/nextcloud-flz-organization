<?php

declare(strict_types=1);

// Fachliche Invariante (DC-01, Teil B): OrganizationDemoPackService implementiert den
// gemeinsamen DemoContentPackInterface-Vertrag. install()/cleanup() wirken AUSSCHLIESSLICH
// auf app-eigene Daten (eigene AppConfig-Schlüssel) und die über die Suite-Demokonto-
// Registry registrierten Demokonten (flz-demo-organization-*); eine vorhandene
// Organisationsdefinition wird gesichert und beim Cleanup wiederhergestellt.
// setActive() bildet 1:1 auf den app-eigenen AppConfig-Key demo_content_active ab.
// Ebene: Service-Test mit echtem Vendor-DemoAccountProvisioningService und In-Memory-Fakes.

use OCA\FlzOrganization\AppInfo\Application;
use OCA\FlzOrganization\Organization\OrganizationSettingsService;
use OCA\FlzOrganization\Service\OrganizationDemoPackService;
use OCA\FlzOrganization\Tests\FakeAppConfig;
use OCA\FlzOrganization\Tests\FakeGroupManager;
use OCA\FlzOrganization\Tests\FakeUser;
use OCA\FlzOrganization\Tests\FakeUserManager;
use OCA\FlzOrganization\Vendor\Filzmann\Shared\DemoContent\DemoContentPackInterface;
use OCA\FlzOrganization\Vendor\Filzmann\Shared\Service\DemoAccountProvisioningService;

function makeDemoPack(FakeAppConfig $config, FakeUserManager $users, FakeGroupManager $groups): array {
    $accounts = new DemoAccountProvisioningService($users, $groups, $config);
    $settings = new OrganizationSettingsService($config);
    $pack = new OrganizationDemoPackService($accounts, $settings, $config);
    return [$pack, $settings, $accounts];
}

// --- Vertrag: Pack-Identität und Interface ---
$config = new FakeAppConfig();
$users = new FakeUserManager();
$groups = new FakeGroupManager();
[$pack, $settings, $accounts] = makeDemoPack($config, $users, $groups);
assertTrue($pack instanceof DemoContentPackInterface, 'Das Pack muss DemoContentPackInterface implementieren.');
assertSame('flz_organization-demo', $pack->packId(), 'Stabile Pack-ID.');
assertSame(false, $pack->isActive(), 'Ohne Installation ist das Pack inaktiv.');

// --- Positiv: install legt Demokonten, Demogruppen und die Demo-Definition an ---
$result = $pack->install();
assertSame(5, $result['accounts']['createdUsers'] ?? null, 'install() muss die fünf synthetischen Demokonten anlegen.');
foreach (['flz-demo-organization-gf', 'flz-demo-organization-bl', 'flz-demo-organization-bo', 'flz-demo-organization-eb', 'flz-demo-organization-br'] as $uid) {
    assertTrue($users->get($uid) !== null, "Demokonto {$uid} muss existieren.");
}
$proposed = $result['accounts']['proposedGroups'] ?? [];
foreach (['FLZ-Demo-GF-AS', 'FLZ-Demo-BL', 'FLZ-Demo-Buero', 'FLZ-Demo-EB', 'FLZ-Demo-Bereich-Nordost', 'FLZ-Demo-BR-Mitglieder'] as $gid) {
    assertTrue(!$groups->groupExists($gid), "Demogruppe {$gid} darf nicht automatisch angelegt werden.");
    assertTrue(in_array($gid, $proposed, true), "Demogruppe {$gid} muss als Neuanlage-Vorschlag gemeldet werden.");
}
// Erst nach expliziter Bestätigung (hier: Gruppe existiert) wird zugeordnet.
$groups->createGroup('FLZ-Demo-GF-AS');
$accounts->provision('flz_organization-demo', [['uid' => 'flz-demo-organization-gf', 'displayName' => 'GF Demo', 'groups' => ['FLZ-Demo-GF-AS']]]);
assertSame('FLZ-Demo-GF-AS', $groups->get('FLZ-Demo-GF-AS')->inGroup($users->get('flz-demo-organization-gf')) ? 'FLZ-Demo-GF-AS' : '', 'Demokonto wird erst bei vorhandener Gruppe zugeordnet.');

$state = $settings->state();
assertSame(true, $state['persisted'], 'Die Demo-Definition muss persistiert sein.');
assertSame('FLZ-Demo-GF-AS', $state['definition']->roleGroupId('gf_as'), 'Die Demo-Definition muss Demo-Gruppen referenzieren.');
assertSame('FLZ-Demo-Bereich-Nordost', $state['definition']->areaGroupId('northeast'), 'Auch Bereiche müssen Demo-Gruppen referenzieren.');
assertSame('FLZ-Demo-BR-Mitglieder', $state['definition']->identityGroups()['works_council_member']['groupId'] ?? null, 'Auch Identitätsgruppen müssen Demo-Gruppen referenzieren.');
assertSame(true, $pack->isActive(), 'install() muss das Pack aktiv setzen.');
assertSame(true, $config->getValueBool(Application::APP_ID, 'demo_content_active', false), 'setActive(true) muss 1:1 auf den AppConfig-Key abbilden.');
assertTrue($config->has(Application::APP_ID, 'demo_pack_definition_backup'), 'install() muss die vorherige Definition sichern.');

// --- Cleanup nach frischer Installation: Definition wird entfernt (keine Vor-Definition), Konten/Gruppen entfernt ---
$cleanup = $pack->cleanup();
assertSame(5, $cleanup['deletedUsers'] ?? null, 'cleanup() muss alle registrierten Demokonten entfernen.');
assertSame(0, $cleanup['deletedGroups'] ?? null, 'cleanup() entfernt keine Gruppen, die nie automatisch angelegt wurden.');
assertSame(false, $settings->state()['persisted'], 'Ohne Vor-Definition muss cleanup() die Definition entfernen.');
assertSame(false, $config->has(Application::APP_ID, 'demo_pack_definition_backup'), 'cleanup() muss die Sicherung entfernen.');
assertSame(false, $pack->isActive(), 'cleanup() muss das Pack deaktivieren.');
foreach (['flz-demo-organization-gf', 'flz-demo-organization-br'] as $uid) {
    assertTrue($users->get($uid) === null, "Demokonto {$uid} muss gelöscht sein.");
}

// --- Cleanup ist idempotent ---
$cleanupAgain = $pack->cleanup();
assertSame(0, $cleanupAgain['deletedUsers'] ?? null, 'Erneutes cleanup() darf keine Konten mehr löschen.');

// --- Positiv: vorhandene Definition wird gesichert und wiederhergestellt ---
$config2 = new FakeAppConfig();
$users2 = new FakeUserManager();
$groups2 = new FakeGroupManager();
[$pack2, $settings2] = makeDemoPack($config2, $users2, $groups2);
$realDefinition = \OCA\FlzOrganization\Organization\OrganizationDefinition::defaults()->toArray();
$realDefinition['roles']['gf_as']['groupId'] = 'GF-AS-Produktiv';
$settings2->save($realDefinition);
$rawBefore = $config2->getValueString(Application::APP_ID, OrganizationSettingsService::CONFIG_KEY, '');

$pack2->install();
assertSame('FLZ-Demo-GF-AS', $settings2->state()['definition']->roleGroupId('gf_as'), 'install() muss die Demo-Definition einspielen.');

$cleanup2 = $pack2->cleanup();
assertSame($rawBefore, $config2->getValueString(Application::APP_ID, OrganizationSettingsService::CONFIG_KEY, ''), 'cleanup() muss die gesicherte Original-Definition byte-identisch wiederherstellen.');
assertSame('GF-AS-Produktiv', $settings2->state()['definition']->roleGroupId('gf_as'), 'Nach cleanup() muss die Original-Definition aktiv sein.');

// --- Negativ: Registry-Isolation — fremde Demokonten anderer Owner bleiben unberührt ---
$config3 = new FakeAppConfig();
$users3 = new FakeUserManager();
$groups3 = new FakeGroupManager();
[$pack3, $settings3, $accounts3] = makeDemoPack($config3, $users3, $groups3);
$accounts3->provision('other-app', [
    ['uid' => 'flz-demo-other-app', 'displayName' => 'Anderes Demokonto', 'groups' => ['FLZ-Demo-Fremd']],
]);
$groups3->createGroup('FLZ-Demo-Fremd'); // bereits vorhandene (zuvor bestätigte) Fremddemogruppe
$pack3->install();
$cleanup3 = $pack3->cleanup();
assertTrue($users3->get('flz-demo-other-app') !== null, 'cleanup() des eigenen Packs darf fremde Demokonten nicht löschen.');
assertTrue($groups3->groupExists('FLZ-Demo-Fremd'), 'cleanup() des eigenen Packs darf fremde Demogruppen nicht löschen.');
assertSame(5, $cleanup3['deletedUsers'] ?? null, 'Nur die eigenen fünf Demokonten dürfen entfernt werden.');

// --- setActive bildet 1:1 auf den app-eigenen Key ab ---
$pack3->setActive(true);
assertSame(true, $config3->getValueBool(Application::APP_ID, 'demo_content_active', false), 'setActive(true) setzt den eigenen Key.');
$pack3->setActive(false);
assertSame(false, $config3->getValueBool(Application::APP_ID, 'demo_content_active', true), 'setActive(false) löscht den eigenen Key-Zustand.');
assertSame(false, $config3->has('flzplaner', 'demo_content_active'), 'setActive darf fremde AppConfig-Keys niemals berühren.');

echo "OrganizationDemoPackServiceTest: OK\n";
