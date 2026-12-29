<?php

declare(strict_types=1);

// FR-02 OrganizationSnapshot V1: provider test against the real OrganizationSnapshotService
// (fail-closed on fresh/corrupt state) and consumer test against the serialized contract shape.
// Ebene: Contract-Test (Provider + Consumer). Beweist: fail-closed invalid/empty snapshot,
// stabile Payload-Schlüssel, contractVersion-Handshake, Checksum-Stabilität, keine Mitgliederlisten.
// Beweist nicht: echtes Nextcloud-DI-Container-Resolving (Consumer macht das selbst, siehe Parent-Vertragstest).

use OCA\FlzOrganization\AppInfo\Application;
use OCA\FlzOrganization\Organization\OrganizationDefinition;
use OCA\FlzOrganization\Organization\OrganizationSettingsService;
use OCA\FlzOrganization\PublicApi\V1\Contract;
use OCA\FlzOrganization\PublicApi\V1\OrganizationSnapshot;
use OCA\FlzOrganization\PublicApi\V1\OrganizationSnapshotService;
use OCA\FlzOrganization\Tests\FakeAppConfig;

// --- Provider: frische Installation liefert explizit ungültigen, leeren Snapshot (fail-closed) ---
$config = new FakeAppConfig();
$settings = new OrganizationSettingsService($config);
$provider = new OrganizationSnapshotService($settings);

$fresh = $provider->snapshot();
assertTrue(!$fresh->isValid(), 'Fresh install must produce an invalid snapshot.');
assertSame([], $fresh->roles(), 'Invalid snapshot must expose no roles (fail-closed).');
assertSame([], $fresh->areas(), 'Invalid snapshot must expose no areas (fail-closed).');
assertSame([], $fresh->identityGroups(), 'Invalid snapshot must expose no identity groups (fail-closed).');
assertSame([], $fresh->definition(), 'Invalid snapshot must expose no definition (fail-closed).');

// --- Provider: persistierte kanonische Definition wird zu gültigem V1-Snapshot ---
$definition = $settings->save(OrganizationDefinition::defaults()->toArray());
$snapshot = $provider->snapshot();
assertTrue($snapshot->isValid(), 'An explicitly persisted canonical definition must become a valid snapshot.');
assertSame(Contract::VERSION, $snapshot->contractVersion(), 'Snapshot must advertise the app-wide V1 contract version.');
assertSame($snapshot->checksum(), $provider->snapshot()->checksum(), 'Checksum must be stable for identical provider state.');
assertSame($definition->roles()['office']['groupId'], $snapshot->roleGroupId('office'), 'Snapshot must expose semantic role mappings.');
assertSame('BR-Mitglieder', $snapshot->identityGroupId('works_council_member'), 'Snapshot must expose the canonical works-council identity.');
assertSame('PFK', $snapshot->roles()['pfk']['shortLabel'] ?? null, 'Snapshot must expose the configurable role short label (2026-12-29, Simon).');
assertSame('BL', $snapshot->roles()['bl']['shortLabel'] ?? null, 'Role short labels come from the organization definition, not from consumers.');
assertSame('NO', $snapshot->areas()['northeast']['shortLabel'] ?? null, 'Snapshot must expose the configurable area short label.');
assertSame('BR', $snapshot->identityGroups()['works_council_member']['shortLabel'] ?? null, 'Snapshot must expose the identity group short label.');
assertSame('DSB', $snapshot->identityGroups()['privacy_officer']['shortLabel'] ?? null, 'The privacy officer identity group must be part of the snapshot.');

// --- Vertrag: serialisiertes V1-Payload hat exakt die vertraglichen Schlüssel (nur additive Änderungen) ---
$payload = $snapshot->toArray();
$expectedKeys = ['areas', 'checksum', 'contractVersion', 'definition', 'definitionVersion', 'identityGroups', 'roles', 'valid'];
$actualKeys = array_keys($payload);
sort($actualKeys);
assertSame($expectedKeys, $actualKeys, 'The V1 payload keys are contractual; V1 changes must stay additive.');
assertSame('1.0', $payload['contractVersion'], 'Payload must carry the stable V1 contract version.');
assertTrue(is_string($payload['checksum']) && preg_match('/^[0-9a-f]{64}$/', $payload['checksum']) === 1, 'Checksum must be a sha256 hex string.');
assertTrue(!array_key_exists('members', $payload), 'The public snapshot must never contain member lists.');
assertSame($definition->toArray(), $payload['definition'], 'The payload must carry the complete validated definition.');

// --- Consumer: liest das Payload fail-closed; nicht unterstützte Version => UNKNOWN/leer ---
$consumerRead = static function (array $payload, string $supportedVersion): array {
    if (($payload['contractVersion'] ?? null) !== $supportedVersion) {
        return ['status' => 'UNKNOWN', 'roles' => [], 'areas' => [], 'identityGroups' => []];
    }
    if (!($payload['valid'] ?? false)) {
        return ['status' => 'INVALID', 'roles' => [], 'areas' => [], 'identityGroups' => []];
    }
    return ['status' => 'VALID', 'roles' => $payload['roles'], 'areas' => $payload['areas'], 'identityGroups' => $payload['identityGroups']];
};

$valid = $consumerRead($payload, '1.0');
assertSame('VALID', $valid['status'], 'A consumer supporting 1.0 must accept the provider payload.');
assertSame($snapshot->roles(), $valid['roles'], 'Consumer must receive the provider role mappings.');

$wrongVersion = $consumerRead($payload, '2.0');
assertSame('UNKNOWN', $wrongVersion['status'], 'Consumer must fail closed to UNKNOWN on an unsupported contract version.');
assertSame([], $wrongVersion['roles'], 'UNKNOWN must never expose provider data.');
assertSame([], $wrongVersion['areas'], 'UNKNOWN must never expose provider data.');

// --- Provider: beschädigte Konfiguration fail-closed; serialisiertes Payload bleibt leer ---
$config->inject(Application::APP_ID, OrganizationSettingsService::CONFIG_KEY, '{broken');
$corrupt = $provider->snapshot();
assertTrue(!$corrupt->isValid(), 'Corrupt organization configuration must fail closed.');
$corruptPayload = $corrupt->toArray();
assertSame([], $corruptPayload['roles'], 'Corrupt configuration must serialize to empty roles (fail-closed).');
assertSame([], $corruptPayload['areas'], 'Corrupt configuration must serialize to empty areas (fail-closed).');
assertSame([], $corruptPayload['identityGroups'], 'Corrupt configuration must serialize to empty identity groups (fail-closed).');
$invalidRead = $consumerRead($corruptPayload, '1.0');
assertSame('INVALID', $invalidRead['status'], 'Consumer must report an invalid provider snapshot as INVALID.');
assertSame([], $invalidRead['identityGroups'], 'INVALID must never expose provider data.');

// --- Manipulation: ungültige Konstruktor-Eingaben werden mit InvalidArgumentException abgewiesen ---
assertThrows(
    static fn(): OrganizationSnapshot => new OrganizationSnapshot(true, 0, [], []),
    InvalidArgumentException::class,
    'A definition version below 1 must be rejected.',
);
assertThrows(
    static fn(): OrganizationSnapshot => new OrganizationSnapshot(true, 5, ['office' => ['groupId' => '', 'label' => 'Office']], []),
    InvalidArgumentException::class,
    'Empty group IDs must be rejected.',
);
