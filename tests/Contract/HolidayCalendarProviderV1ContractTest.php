<?php

declare(strict_types=1);

// FR-02 HolidayCalendarProvider V1: provider contract test with the real provider over the
// real HolidayCalendarService (fake HTTP/queue clock), plus consumer round-trip on the
// serialized snapshot. Ebene: Contract-Test.
// Beweist: cacheStatus ist Vertragsbestandteil (unavailable ist nie eine autoritative leere
// Liste), contractVersion-Handshake, Payload-Round-trip, InvalidArgumentException bei
// ungültigem Jahr ohne Provider-Zugriff (fail-closed).

namespace OCA\FlzOrganization\Tests\Contract {
    use OCP\Http\Client\IClient;
    use OCP\Http\Client\IClientService;
    use OCP\Http\Client\IResponse;

    final class ContractHttpResponse implements IResponse {
        public function __construct(private int $status, private string $body) {}
        public function getStatusCode(): int { return $this->status; }
        public function getBody(): mixed { return $this->body; }
    }

    /** Antwortet aus einer Queue; nach deren Ende wird die letzte Antwort wiederholt. */
    final class ContractQueueHttpClient implements IClient {
        public int $calls = 0;
        /** @param list<array{0:int,1:string}> $responses */
        public function __construct(private array $responses) {}
        public function get(string $url, array $options = []): IResponse {
            $this->calls++;
            [$status, $body] = $this->responses[min($this->calls - 1, count($this->responses) - 1)];
            return new ContractHttpResponse($status, $body);
        }
    }

    final class ContractHttpClientService implements IClientService {
        public function __construct(private IClient $client) {}
        public function newClient(): IClient { return $this->client; }
    }
}

namespace {

use OCA\FlzOrganization\Calendar\CalendarContextSettingsService;
use OCA\FlzOrganization\Calendar\HolidayCalendarCacheStore;
use OCA\FlzOrganization\Calendar\HolidayCalendarService;
use OCA\FlzOrganization\Calendar\OpenHolidaysClient;
use OCA\FlzOrganization\PublicApi\V1\Contract;
use OCA\FlzOrganization\PublicApi\V1\HolidayCalendarProvider;
use OCA\FlzOrganization\PublicApi\V1\HolidayCalendarSnapshot;
use OCA\FlzOrganization\Tests\Contract\ContractHttpClientService;
use OCA\FlzOrganization\Tests\Contract\ContractQueueHttpClient;
use OCA\FlzOrganization\Tests\FakeAppConfig;
use OCA\FlzOrganization\Tests\FakeSystemConfig;
use OCA\FlzOrganization\Tests\FakeTimeFactory;
use OCA\FlzOrganization\Tests\RecordingLogger;

$publicBody = (string)json_encode([[
    'type' => 'Public',
    'name' => [['language' => 'DE', 'text' => 'Tag der Deutschen Einheit']],
    'startDate' => '2026-10-03',
    'endDate' => '2026-10-03',
]]);
$schoolBody = (string)json_encode([]);
$okResponses = [[200, $schoolBody], [200, $publicBody]];
$failResponses = [[500, 'err'], [500, 'err']];

$buildProvider = static function (FakeAppConfig $config, array $responses, int $now, ?ContractQueueHttpClient &$http = null): HolidayCalendarProvider {
    $http = new ContractQueueHttpClient($responses);
    $service = new HolidayCalendarService(
        new OpenHolidaysClient(new ContractHttpClientService($http)),
        new HolidayCalendarCacheStore($config),
        new CalendarContextSettingsService($config, new FakeSystemConfig()),
        new FakeTimeFactory($now),
        new RecordingLogger(),
    );
    return new HolidayCalendarProvider($service);
};

$now = strtotime('2026-06-15 12:00:00 UTC');

// --- Provider-Ausfall ohne Cache: unavailable ist nie eine autoritative leere Liste ---
$configFail = new FakeAppConfig();
$providerFail = $buildProvider($configFail, $failResponses, $now, $httpFail);
$unavailable = $providerFail->calendar(2027);
assertSame('unavailable', $unavailable->cacheStatus(), 'Provider failure without cache must report unavailable.');
assertSame([], $unavailable->publicHolidayDates(), 'Unavailable must not masquerade as an authoritative empty list.');
assertTrue(!$unavailable->isUsable(), 'Unavailable must be explicitly unusable (fail-closed).');
assertSame(Contract::VERSION, $unavailable->contractVersion(), 'Holiday snapshot must advertise the app-wide V1 contract version.');
assertSame('1.0', $unavailable->toArray()['contractVersion'], 'Payload must carry the stable V1 contract version.');
assertSame(1, $httpFail->calls, 'A failing fetch must abort after the first endpoint error.');

// --- Frischer Abruf: fresh ist verwendbar, Payload round-trip-stabil ---
$configOk = new FakeAppConfig();
$providerOk = $buildProvider($configOk, $okResponses, $now, $httpOk);
$fresh = $providerOk->calendar(2026);
assertSame('fresh', $fresh->cacheStatus(), 'First fetch must report cacheStatus fresh.');
assertTrue($fresh->isUsable(), 'Fresh cache data must be usable.');
assertSame(['2026-10-03'], $fresh->publicHolidayDates(), 'Public holiday dates must come from the provider projection.');
assertSame(Contract::VERSION, $fresh->contractVersion(), 'Fresh snapshot must advertise the V1 contract version.');
$payload = $fresh->toArray();
$expectedKeys = ['cacheStatus', 'context', 'contractVersion', 'fetchedAt', 'publicHolidayDates', 'publicHolidays', 'schoolHolidays', 'timezone', 'year'];
$actualKeys = array_keys($payload);
sort($actualKeys);
assertSame($expectedKeys, $actualKeys, 'The holiday payload keys are contractual; V1 changes must stay additive.');
assertSame($payload, HolidayCalendarSnapshot::fromArray($payload)->toArray(), 'The serialized V1 payload must round-trip losslessly for consumers.');

// --- Manipulation: ungültiges Jahr wird abgewiesen, ohne den Provider zu kontaktieren ---
$configGuard = new FakeAppConfig();
$providerGuard = $buildProvider($configGuard, $okResponses, $now, $httpGuard);
assertThrows(
    static fn(): HolidayCalendarSnapshot => $providerGuard->calendar(1999),
    InvalidArgumentException::class,
    'Years outside 2000-2100 must be rejected with InvalidArgumentException.',
);
assertSame(0, $httpGuard->calls, 'A rejected year must not trigger a provider request (fail-closed).');

}
