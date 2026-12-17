<?php

declare(strict_types=1);

namespace OCA\FlzOrganization\Tests\Calendar;

use OCA\FlzOrganization\Calendar\CalendarContextSettingsService;
use OCA\FlzOrganization\Calendar\HolidayCalendarCacheStore;
use OCA\FlzOrganization\Calendar\HolidayCalendarService;
use OCA\FlzOrganization\Calendar\OpenHolidaysClient;
use OCA\FlzOrganization\Tests\FakeAppConfig;
use OCA\FlzOrganization\Tests\FakeSystemConfig;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use Psr\Log\LoggerInterface;
use Stringable;

// Fachliche Invariante: HolidayCalendarService liefert bei frischem Abruf cacheStatus
// fresh, bei Cache-Treffer current, bei Provider-Ausfall den Altbestand als stale bzw.
// ohne Bestand unavailable – niemals eine leere Liste als gültigen Stand. Ein fehlgeschlagener
// Versuch wird erst nach FAILURE_RETRY_SECONDS erneut versucht. Ungültige Jahre lösen weder
// Provider-Zugriffe noch Cache-Einträge aus.
// Ebene: Execution-Test mit echtem Service, HTTP-Fake und FakeAppConfig-Cache.
// Beweist: Cache-Lebenszyklus und Fallback-Verhalten. Beweist nicht: echtes HTTP/Netzwerk.

final class ExecFakeClock implements ITimeFactory
{
    public function __construct(private int $time)
    {
    }

    public function getTime(): int
    {
        return $this->time;
    }
}

final class ExecFakeResponse implements IResponse
{
    public function __construct(private int $status, private string $body)
    {
    }

    public function getStatusCode(): int
    {
        return $this->status;
    }

    public function getBody(): mixed
    {
        return $this->body;
    }
}

/** Antwortet aus einer Queue; nach deren Ende wird die letzte Antwort wiederholt. */
final class ExecQueueHttpClient implements IClient
{
    public int $calls = 0;

    /** @param list<array{0:int,1:string}> $responses */
    public function __construct(private array $responses)
    {
    }

    public function get(string $url, array $options = []): IResponse
    {
        $this->calls++;
        [$status, $body] = $this->responses[min($this->calls - 1, count($this->responses) - 1)];
        return new ExecFakeResponse($status, $body);
    }
}

final class ExecFakeClientService implements IClientService
{
    public function __construct(private IClient $client)
    {
    }

    public function newClient(): IClient
    {
        return $this->client;
    }
}

final class ExecRecordingLogger implements LoggerInterface
{
    /** @var list<string> */
    public array $warnings = [];

    public function emergency(string|Stringable $message, array $context = []): void {}
    public function alert(string|Stringable $message, array $context = []): void {}
    public function critical(string|Stringable $message, array $context = []): void {}
    public function error(string|Stringable $message, array $context = []): void {}
    public function warning(string|Stringable $message, array $context = []): void { $this->warnings[] = (string)$message; }
    public function notice(string|Stringable $message, array $context = []): void {}
    public function info(string|Stringable $message, array $context = []): void {}
    public function debug(string|Stringable $message, array $context = []): void {}
    public function log($level, string|Stringable $message, array $context = []): void {}
}

$schoolBody = (string)json_encode([[
    'type' => 'School',
    'name' => [['language' => 'DE', 'text' => 'Herbstferien']],
    'startDate' => '2026-10-01',
    'endDate' => '2026-10-10',
]]);
$publicBody = (string)json_encode([[
    'type' => 'Public',
    'name' => [['language' => 'DE', 'text' => 'Tag der Deutschen Einheit']],
    'startDate' => '2026-10-03',
    'endDate' => '2026-10-03',
]]);
$okResponses = [[200, $schoolBody], [200, $publicBody]];
$failResponses = [[500, 'err'], [500, 'err']];

$buildService = static function (FakeAppConfig $config, array $responses, int $now, ?ExecQueueHttpClient &$http = null, ?ExecRecordingLogger &$logger = null): HolidayCalendarService {
    $http = new ExecQueueHttpClient($responses);
    $logger = new ExecRecordingLogger();
    $contexts = new CalendarContextSettingsService($config, new FakeSystemConfig());
    return new HolidayCalendarService(
        new OpenHolidaysClient(new ExecFakeClientService($http)),
        new HolidayCalendarCacheStore($config),
        $contexts,
        new ExecFakeClock($now),
        $logger,
    );
};

$now = strtotime('2026-06-15 12:00:00 UTC');

// Test 1 (negativ): Ungültiges Jahr wird abgewiesen, ohne Provider oder Cache zu berühren.
$configA = new FakeAppConfig();
$serviceA = $buildService($configA, $okResponses, $now, $httpA, $loggerA);
assertThrows(
    static fn() => $serviceA->forYear(1999),
    \InvalidArgumentException::class,
    'Years outside 2000-2100 must be rejected.'
);
assertSame(0, $httpA->calls, 'A rejected year must not trigger a provider request.');
assertSame(null, (new HolidayCalendarCacheStore($configA))->get(1999, (new CalendarContextSettingsService($configA, new FakeSystemConfig()))->context()), 'A rejected year must not gain a cache entry.');

// Test 2 (positiv): Frischer Abruf liefert fresh und normalisierte Provider-Daten.
$calendar = $serviceA->forYear(2026);
assertSame('fresh', $calendar->toArray()['cacheStatus'], 'First fetch must report cacheStatus fresh.');
assertSame(2, $httpA->calls, 'A fetch must request school and public holidays exactly once each.');
assertSame('school', $calendar->toArray()['schoolHolidays'][0]['type'], 'School holidays must be normalized with type school.');
assertSame('Herbstferien', $calendar->toArray()['schoolHolidays'][0]['name'], 'School holiday name must come from the DE provider entry.');
assertSame('public', $calendar->toArray()['publicHolidays'][0]['type'], 'Public holidays must be normalized with type public.');
assertSame('Tag der Deutschen Einheit', $calendar->toArray()['publicHolidays'][0]['name'], 'Public holiday name must come from the DE provider entry.');
assertTrue($calendar->fetchedAt() !== null, 'A fresh fetch must set fetchedAt.');

// Test 3: Cache-Treffer innerhalb der TTL fragt den Provider nicht erneut und liefert current.
$again = $serviceA->forYear(2026);
assertSame(2, $httpA->calls, 'A fresh cache hit must not trigger new provider requests.');
assertSame('current', $again->toArray()['cacheStatus'], 'A cache hit within the TTL must report cacheStatus current.');

// Test 4: Provider-Ausfall ohne Cache liefert unavailable, setzt fetchedAt nicht und protokolliert einmal.
$configB = new FakeAppConfig();
$serviceB = $buildService($configB, $failResponses, $now, $httpB, $loggerB);
$missing = $serviceB->forYear(2027);
assertSame('unavailable', $missing->toArray()['cacheStatus'], 'Provider failure without cache must report unavailable.');
assertSame(null, $missing->fetchedAt(), 'Without a successful fetch fetchedAt must stay null.');
assertSame([], $missing->toArray()['publicHolidays'], 'Without cache the fallback must be empty, flagged unavailable.');
assertSame(1, $httpB->calls, 'A failing fetch must abort after the first endpoint error.');
assertSame(1, count($loggerB->warnings), 'A provider failure must be logged exactly once per call.');

// Test 5: Ein frischer Fehlversuch wird vor Ablauf des Retry-Intervalls nicht erneut versucht.
$serviceB2 = $buildService($configB, $failResponses, $now + 60, $httpB2);
$retrySkipped = $serviceB2->forYear(2027);
assertSame(0, $httpB2->calls, 'A failed attempt must not be retried before the retry interval elapsed.');
assertSame('unavailable', $retrySkipped->toArray()['cacheStatus'], 'The cached failure must be returned as unavailable.');

// Test 6: Provider-Ausfall mit veraltetem Altbestand liefert stale und bewahrt den Altbestand.
$configC = new FakeAppConfig();
$old = strtotime('2026-01-01 12:00:00 UTC');
$serviceC = $buildService($configC, $okResponses, $old);
$serviceC->forYear(2026);
$serviceC2 = $buildService($configC, $failResponses, $now, $httpC2, $loggerC2);
$stale = $serviceC2->forYear(2026);
assertSame('stale', $stale->toArray()['cacheStatus'], 'Provider failure with outdated cache must report stale.');
assertSame('Tag der Deutschen Einheit', $stale->toArray()['publicHolidays'][0]['name'], 'The stale fallback must preserve the previously cached data.');
assertSame(1, $httpC2->calls, 'A retry after the retry interval must have tried the provider again.');
assertSame(1, count($loggerC2->warnings), 'The failed retry must be logged.');
