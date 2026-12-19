<?php

declare(strict_types=1);

// FR-02 CalendarContextProvider V1: provider test (real provider over fake AppConfig/system
// config) and consumer test on the serialized snapshot payload.
// Ebene: Contract-Test. Beweist: contractVersion-Handshake, exakte Payload-Schlüssel,
// Instanz-Zeitzone als Quelle, fail-closed bei Manipulation (InvalidArgumentException).

use OCA\FlzOrganization\Calendar\CalendarContext;
use OCA\FlzOrganization\Calendar\CalendarContextSettingsService;
use OCA\FlzOrganization\PublicApi\V1\CalendarContextProvider;
use OCA\FlzOrganization\PublicApi\V1\CalendarContextSnapshot;
use OCA\FlzOrganization\PublicApi\V1\Contract;
use OCA\FlzOrganization\Tests\FakeAppConfig;
use OCA\FlzOrganization\Tests\FakeSystemConfig;

// --- Provider: frische Installation spiegelt die Instanz-Zeitzone, Defaults DE/DE-BE ---
$config = new FakeAppConfig();
$settings = new CalendarContextSettingsService($config, new FakeSystemConfig(['timezone' => 'Europe/Vienna']));
$provider = new CalendarContextProvider($settings);

$context = $provider->context();
assertSame(Contract::VERSION, $context->contractVersion(), 'Context snapshot must advertise the app-wide V1 contract version.');
$payload = $context->toArray();
assertSame(['contractVersion', 'countryCode', 'subdivisionCode', 'timezone'], array_keys($payload), 'The V1 context payload keys are contractual; V1 changes must stay additive.');
assertSame('1.0', $payload['contractVersion'], 'Payload must carry the stable V1 contract version.');
assertSame('Europe/Vienna', $payload['timezone'], 'The public timezone must mirror the Nextcloud instance timezone.');
assertSame('DE', $payload['countryCode'], 'Fresh installs must expose the default country.');
assertSame('DE-BE', $payload['subdivisionCode'], 'Fresh installs must expose the default subdivision.');

// --- Provider: gespeicherter Kontext wird 1:1 projiziert ---
$settings->save([
    'version' => CalendarContext::VERSION,
    'countryCode' => 'DE',
    'subdivisionCode' => 'DE-BY',
    'timezone' => 'Europe/Berlin',
]);
$projected = $provider->context()->toArray();
assertSame('DE-BY', $projected['subdivisionCode'], 'The provider projection must pass the stored subdivision through.');
assertSame('Europe/Vienna', $projected['timezone'], 'The stored timezone must always be the instance timezone.');

// --- Consumer: Payload nur bei unterstützter Vertragsversion verwenden, sonst UNKNOWN ---
$consumerRead = static function (array $payload, string $supportedVersion): array {
    if (($payload['contractVersion'] ?? null) !== $supportedVersion) {
        return ['status' => 'UNKNOWN', 'context' => null];
    }
    return ['status' => 'OK', 'context' => $payload];
};
assertSame('OK', $consumerRead($payload, '1.0')['status'], 'A consumer supporting 1.0 must accept the context payload.');
$unknown = $consumerRead($payload, '2.0');
assertSame('UNKNOWN', $unknown['status'], 'Consumer must fail closed to UNKNOWN on an unsupported version.');
assertSame(null, $unknown['context'], 'UNKNOWN must never expose provider data.');

// --- Manipulation: ungültige Snapshot-Eingaben werden abgewiesen ---
assertThrows(
    static fn(): CalendarContextSnapshot => new CalendarContextSnapshot('D1', 'DE-BY', 'Europe/Berlin'),
    InvalidArgumentException::class,
    'A malformed country code must be rejected.',
);
assertThrows(
    static fn(): CalendarContextSnapshot => new CalendarContextSnapshot('DE', 'FR-BE', 'Europe/Berlin'),
    InvalidArgumentException::class,
    'A subdivision that does not match the country must be rejected.',
);
assertThrows(
    static fn(): CalendarContextSnapshot => new CalendarContextSnapshot('DE', 'DE-BE', 'Not/AZone'),
    InvalidArgumentException::class,
    'An unknown timezone must be rejected.',
);
