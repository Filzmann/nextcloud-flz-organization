<?php

declare(strict_types=1);

// FR-02 OrganizationAuthorizationService V1: provider contract test.
// Ebene: Contract-Test. Beweist: stabile Scope-Konstanten, deny-by-default bei
// ungültigem Zustand, InvalidArgumentException bei unbekanntem Scope (gültiger Zustand),
// kein nativer-Admin-Bypass, fail-closed bei beschädigter Konfiguration.
// Beweist nicht: die fachliche Policy selbst (siehe OrganizationPermissionPolicyTest).

use OCA\FlzOrganization\AppInfo\Application;
use OCA\FlzOrganization\Organization\AuthorizationSettingsService;
use OCA\FlzOrganization\Organization\OrganizationDefinition;
use OCA\FlzOrganization\Organization\OrganizationSettingsService;
use OCA\FlzOrganization\PublicApi\V1\OrganizationAuthorizationService;
use OCA\FlzOrganization\Tests\FakeAppConfig;

$config = new FakeAppConfig();
$settings = new OrganizationSettingsService($config);
$authorizations = new AuthorizationSettingsService($config, $settings);
$service = new OrganizationAuthorizationService($settings, $authorizations);

// --- Stabile öffentliche Scope-Schlüssel (V1-Vertrag) ---
assertSame('calendar.edit', OrganizationAuthorizationService::SCOPE_CALENDAR_EDIT, 'Scope key calendar.edit must stay stable within V1.');
assertSame('vacation.edit', OrganizationAuthorizationService::SCOPE_VACATION_EDIT, 'Scope key vacation.edit must stay stable within V1.');
assertSame('vacation.approve', OrganizationAuthorizationService::SCOPE_VACATION_APPROVE, 'Scope key vacation.approve must stay stable within V1.');

// --- Frische Installation: fail-closed deny + leere Peer-Gruppen, kein Fehler ---
assertTrue(!$service->canManage('actor', ['g1'], 'target', ['g1'], OrganizationAuthorizationService::SCOPE_CALENDAR_EDIT), 'Unconfigured provider must deny peer authorization.');
assertSame([], $service->peerGroups(OrganizationAuthorizationService::SCOPE_CALENDAR_EDIT), 'Unconfigured provider must expose no peer groups.');
assertTrue(!$service->canManage('actor', [], 'target', [], 'unknown.scope'), 'Unknown scope on invalid state must deny without leaking.');

// --- Gültige Konfiguration ---
$definition = $settings->save(OrganizationDefinition::defaults()->toArray());
$office = $definition->roles()['office']['groupId'];
$west = $definition->areas()['west']['groupId'];

// Unbekannter Scope wirft bei gültigem Zustand eine stabile Validierungsausnahme.
assertThrows(
    static fn(): array => $service->peerGroups('unknown.scope'),
    InvalidArgumentException::class,
    'An unknown scope must be rejected with InvalidArgumentException.',
);
assertThrows(
    static fn(): bool => $service->canManage('a', [], 'b', [], 'unknown.scope'),
    InvalidArgumentException::class,
    'canManage must reject an unknown scope with InvalidArgumentException on valid state.',
);

// Peer-Gruppen sind nur die aktivierten Gruppen des Scope.
$peers = $service->peerGroups(OrganizationAuthorizationService::SCOPE_CALENDAR_EDIT);
assertSame([$office, $definition->roles()['eb']['groupId'], $definition->roles()['pfk']['groupId']], $peers, 'peerGroups must expose only the enabled calendar peer groups.');
assertSame([], $service->peerGroups(OrganizationAuthorizationService::SCOPE_VACATION_APPROVE), 'Vacation approval peer groups must stay empty until configured.');

// Positiv/negativ: Self-Service erlaubt, fremde Person ohne Peer-Konfiguration verweigert.
assertTrue($service->canManage('same', [], 'same', [], OrganizationAuthorizationService::SCOPE_VACATION_EDIT), 'Self-service must remain allowed for the stable scope.');
assertTrue($service->canManage('actor', [$office, $west], 'target', [$office, $west], OrganizationAuthorizationService::SCOPE_CALENDAR_EDIT), 'Configured calendar peer editing must permit peers in the same area.');
assertTrue(!$service->canManage('actor', [$office], 'target', [$office], OrganizationAuthorizationService::SCOPE_CALENDAR_EDIT), 'Area-scoped peer roles must not authorize without a shared area.');
assertTrue(!$service->canManage('actor', ['office-x'], 'target', ['office-x'], OrganizationAuthorizationService::SCOPE_CALENDAR_EDIT), 'Groups outside the configured peer scopes must not authorize.');
assertTrue(!$service->canManage('actor', [$office, $west], 'target', [$office, $west], OrganizationAuthorizationService::SCOPE_VACATION_APPROVE), 'Vacation approval must remain disabled until explicitly configured.');

// --- Deny by default: nativer Admin-Status erteilt niemals implizit fachliche Rechte ---
assertTrue(!$service->canManage('admin', [], 'target', [], OrganizationAuthorizationService::SCOPE_CALENDAR_EDIT), 'Native admin identity must not grant an implicit authorization bypass for a foreign target.');

// --- Beschädigte Konfiguration: fail-closed deny + leere Peer-Gruppen ---
$config->inject(Application::APP_ID, OrganizationSettingsService::CONFIG_KEY, '{broken');
assertTrue(!$service->canManage('same', [], 'same', [], OrganizationAuthorizationService::SCOPE_VACATION_EDIT), 'Corrupt configuration must deny even otherwise valid scope checks.');
assertSame([], $service->peerGroups(OrganizationAuthorizationService::SCOPE_VACATION_EDIT), 'Corrupt configuration must expose no peer groups.');
