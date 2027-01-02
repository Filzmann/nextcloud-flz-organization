<?php

declare(strict_types=1);

// AuthorizationChangeService V1: kanonische Schreib-Durchreichung für Autorisierungsumfänge.
// Ebene: Contract-Test. Beweist: stabile Scope-Konstanten, grant/revoke schreiben ausschließlich
// in die kanonische Ablage (authorization_settings) und liefern before/after-JSON, unbekannter
// Scope / unbekannte Gruppe / nicht peer-fähige Rolle / ungültige Organisation werden kontrolliert
// abgelehnt. Beweist nicht: die fachliche Policy (siehe OrganizationPermissionPolicyTest).

use OCA\FlzOrganization\Organization\AuthorizationSettingsService;
use OCA\FlzOrganization\Organization\OrganizationDefinition;
use OCA\FlzOrganization\Organization\OrganizationSettingsService;
use OCA\FlzOrganization\PublicApi\V1\AuthorizationChangeService;
use OCA\FlzOrganization\PublicApi\V1\OrganizationAuthorizationService;
use OCA\FlzOrganization\Tests\FakeAppConfig;
use OCA\FlzOrganization\Tests\FakeGroupManager;

$config = new FakeAppConfig();
$settings = new OrganizationSettingsService($config);
$authorizations = new AuthorizationSettingsService($config, $settings);
$groups = new FakeGroupManager();
$service = new AuthorizationChangeService($settings, $authorizations, $groups);
$reader = new OrganizationAuthorizationService($settings, $authorizations);

// --- Stabile öffentliche Scope-Schlüssel (V1-Vertrag) ---
assertSame('planer.team.read', OrganizationAuthorizationService::SCOPE_PLANER_TEAM_READ, 'Scope key planer.team.read must stay stable within V1.');
assertSame('planer.team.manage-own', OrganizationAuthorizationService::SCOPE_PLANER_TEAM_MANAGE_OWN, 'Scope key planer.team.manage-own must stay stable within V1.');
assertSame('planer.team.manage-team', OrganizationAuthorizationService::SCOPE_PLANER_TEAM_MANAGE_TEAM, 'Scope key planer.team.manage-team must stay stable within V1.');
assertSame('suite.menu', OrganizationAuthorizationService::SCOPE_SUITE_MENU, 'Scope key suite.menu must stay stable within V1.');
assertSame('suite.preview', OrganizationAuthorizationService::SCOPE_SUITE_PREVIEW, 'Scope key suite.preview must stay stable within V1.');

// --- Unbekannter Scope wird abgelehnt ---
assertThrows(
    static fn(): array => $service->grantPeerGroup('unknown.scope', 'office'),
    InvalidArgumentException::class,
    'An unknown scope must be rejected with InvalidArgumentException.',
);

// --- Unbekannte Gruppe wird abgelehnt ---
assertThrows(
    static fn(): array => $service->grantPeerGroup(OrganizationAuthorizationService::SCOPE_VACATION_EDIT, 'ghost'),
    InvalidArgumentException::class,
    'A group that does not exist must be rejected.',
);

// --- Ungültige Organisation sperrt Änderungen ---
assertThrows(
    static fn(): array => $service->grantPeerGroup(OrganizationAuthorizationService::SCOPE_VACATION_EDIT, 'office'),
    InvalidArgumentException::class,
    'Changes must be blocked while the organization is not validly configured.',
);

// --- Gültige Organisation ---
$definition = $settings->save(OrganizationDefinition::defaults()->toArray());
$office = $definition->roles()['office']['groupId'];
$groups->groups[$office] = new \OCA\FlzOrganization\Tests\FakeGroup($office);
assertSame([], $reader->peerGroups(OrganizationAuthorizationService::SCOPE_VACATION_APPROVE), 'Fresh scope must start empty.');

// grant schreibt in die kanonische Ablage und meldet before/after.
$result = $service->grantPeerGroup(OrganizationAuthorizationService::SCOPE_VACATION_APPROVE, $office);
assertSame('[]', $result['before'], 'Before state must be empty JSON.');
assertSame(json_encode([$office]), $result['after'], 'After state must list the granted peer group.');
assertSame([$office], $reader->peerGroups(OrganizationAuthorizationService::SCOPE_VACATION_APPROVE), 'Read model must reflect the canonical write.');
assertSame([$office], array_keys(array_filter($authorizations->vacationPeerApproval())), 'Canonical storage must hold the granted role.');

// Doppeltes grant ist idempotent.
$again = $service->grantPeerGroup(OrganizationAuthorizationService::SCOPE_VACATION_APPROVE, $office);
assertSame($result['after'], $again['after'], 'Repeated grant must stay idempotent.');

// revoke entfernt die Gruppe wieder aus der kanonischen Ablage.
$revoked = $service->revokePeerGroup(OrganizationAuthorizationService::SCOPE_VACATION_APPROVE, $office);
assertSame(json_encode([$office]), $revoked['before'], 'Revoke before state must list the group.');
assertSame('[]', $revoked['after'], 'Revoke after state must be empty JSON.');
assertSame([], $reader->peerGroups(OrganizationAuthorizationService::SCOPE_VACATION_APPROVE), 'Read model must reflect the revoke.');

// Neue Scopes schreiben in eigene kanonische Keys und bleiben unabhängig.
$service->grantPeerGroup(OrganizationAuthorizationService::SCOPE_PLANER_TEAM_READ, $office);
assertSame([$office], $reader->peerGroups(OrganizationAuthorizationService::SCOPE_PLANER_TEAM_READ), 'planer.team.read must read from its own canonical key.');
assertSame([$office], array_keys(array_filter($authorizations->planerTeamRead())), 'planerTeamRead must hold the granted role.');
assertSame([], $reader->peerGroups(OrganizationAuthorizationService::SCOPE_PLANER_TEAM_MANAGE_OWN), 'planer.team.manage-own must stay independent.');
assertSame([], $reader->peerGroups(OrganizationAuthorizationService::SCOPE_PLANER_TEAM_MANAGE_TEAM), 'planer.team.manage-team must stay independent.');
assertSame([], $reader->peerGroups(OrganizationAuthorizationService::SCOPE_SUITE_MENU), 'suite.menu must stay independent.');
assertSame([], $reader->peerGroups(OrganizationAuthorizationService::SCOPE_SUITE_PREVIEW), 'suite.preview must stay independent.');

// Gruppe ohne peer-fähige Rolle wird abgelehnt (Identity-Gruppe ohne peerEnabled).
$brMembers = $definition->identityGroups()['works_council_member']['groupId'] ?? 'BR-Members';
$groups->groups[$brMembers] = new \OCA\FlzOrganization\Tests\FakeGroup($brMembers);
assertThrows(
    static fn(): array => $service->grantPeerGroup(OrganizationAuthorizationService::SCOPE_SUITE_PREVIEW, $brMembers),
    InvalidArgumentException::class,
    'A group that is not a peer-enabled role must be rejected.',
);
