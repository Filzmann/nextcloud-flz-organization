<?php

declare(strict_types=1);

namespace OCA\FlzOrganization\PublicApi\V1;

use InvalidArgumentException;
use OCA\FlzOrganization\Calendar\HolidayCalendar;

/** Datensparsame, unveränderliche Feiertagsprojektion für Consumer. */
final class HolidayCalendarSnapshot {
    public const CONTRACT_VERSION = '1.0';

    /**
     * @param list<string> $publicHolidayDates
     * @param list<array{startDate:string,endDate:string,name:string}> $publicHolidays
     * @param list<array{startDate:string,endDate:string,name:string}> $schoolHolidays
     */
    public const DEFAULT_COUNTRY_CODE = 'DE';
    public const DEFAULT_SUBDIVISION_CODE = 'DE-BE';

    public function __construct(
        private int $year,
        private string $timezone,
        private string $cacheStatus,
        private array $publicHolidayDates,
        private ?string $fetchedAt,
        private array $publicHolidays = [],
        private array $schoolHolidays = [],
        private string $countryCode = self::DEFAULT_COUNTRY_CODE,
        private string $subdivisionCode = self::DEFAULT_SUBDIVISION_CODE,
    ) {
        if ($year < 2000 || $year > 2100) throw new InvalidArgumentException('Ungültiges Feiertagsjahr.');
        if ($timezone === '') throw new InvalidArgumentException('Feiertags-Zeitzone fehlt.');
        $countryCode = strtoupper(trim($countryCode));
        $subdivisionCode = strtoupper(trim($subdivisionCode));
        if (preg_match('/^[A-Z]{2}$/', $countryCode) !== 1) throw new InvalidArgumentException('Der Ländercode muss aus zwei Buchstaben bestehen.');
        if (preg_match('/^' . preg_quote($countryCode, '/') . '-[A-Z0-9]{1,3}$/', $subdivisionCode) !== 1) throw new InvalidArgumentException('Der Regionscode muss zum Land passen und ISO 3166-2 entsprechen.');
        $this->countryCode = $countryCode;
        $this->subdivisionCode = $subdivisionCode;
        if (!in_array($cacheStatus, ['fresh', 'current', 'stale', 'unavailable'], true)) throw new InvalidArgumentException('Ungültiger Kalendercachestatus.');
        foreach ($publicHolidayDates as $date) {
            if (!is_string($date) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1) throw new InvalidArgumentException('Ungültiges Feiertagsdatum.');
        }
        $this->publicHolidayDates = array_values(array_unique($publicHolidayDates));
        sort($this->publicHolidayDates);
        $this->publicHolidays = array_map(static function (mixed $period): array {
            if (!is_array($period)) throw new InvalidArgumentException('Ungültiger öffentlicher Feiertagszeitraum.');
            $startDate = $period['startDate'] ?? null;
            $endDate = $period['endDate'] ?? null;
            $name = $period['name'] ?? null;
            if (!is_string($startDate) || !is_string($endDate) || !is_string($name)
                || preg_match('/^\d{4}-\d{2}-\d{2}$/', $startDate) !== 1
                || preg_match('/^\d{4}-\d{2}-\d{2}$/', $endDate) !== 1
                || trim($name) === '' || $endDate < $startDate) {
                throw new InvalidArgumentException('Ungültiger öffentlicher Feiertagszeitraum.');
            }
            return ['startDate' => $startDate, 'endDate' => $endDate, 'name' => trim($name)];
        }, $publicHolidays);
        $this->schoolHolidays = array_map(static function (mixed $period): array {
            if (!is_array($period)) throw new InvalidArgumentException('Ungültiger Schulferienzeitraum.');
            $startDate = $period['startDate'] ?? null;
            $endDate = $period['endDate'] ?? null;
            $name = $period['name'] ?? null;
            if (!is_string($startDate) || !is_string($endDate) || !is_string($name)
                || preg_match('/^\d{4}-\d{2}-\d{2}$/', $startDate) !== 1
                || preg_match('/^\d{4}-\d{2}-\d{2}$/', $endDate) !== 1
                || trim($name) === '' || $endDate < $startDate) {
                throw new InvalidArgumentException('Ungültiger Schulferienzeitraum.');
            }
            return ['startDate' => $startDate, 'endDate' => $endDate, 'name' => trim($name)];
        }, $schoolHolidays);
        if ($cacheStatus === 'unavailable') {
            $this->publicHolidayDates = [];
            $this->publicHolidays = [];
            $this->schoolHolidays = [];
        }
    }

    public static function fromCalendar(HolidayCalendar $calendar): self {
        $data = $calendar->toArray();
        $dates = [];
        foreach ($data['publicHolidays'] as $period) {
            $start = new \DateTimeImmutable($period['startDate']);
            $end = new \DateTimeImmutable($period['endDate']);
            for ($date = $start; $date <= $end; $date = $date->modify('+1 day')) $dates[] = $date->format('Y-m-d');
        }
        $periods = array_map(static fn(array $period): array => [
            'startDate' => (string)$period['startDate'],
            'endDate' => (string)$period['endDate'],
            'name' => (string)$period['name'],
        ], $data['publicHolidays']);
        $schoolPeriods = array_map(static fn(array $period): array => [
            'startDate' => (string)$period['startDate'],
            'endDate' => (string)$period['endDate'],
            'name' => (string)$period['name'],
        ], $data['schoolHolidays'] ?? []);
        return new self(
            (int)$data['year'],
            (string)$data['context']['timezone'],
            (string)$data['cacheStatus'],
            $dates,
            $data['fetchedAt'],
            $periods,
            $schoolPeriods,
            (string)($data['context']['countryCode'] ?? self::DEFAULT_COUNTRY_CODE),
            (string)($data['context']['subdivisionCode'] ?? self::DEFAULT_SUBDIVISION_CODE),
        );
    }

    /** Parst ein serialisiertes V1-Payload; alte Payloads ohne context-Feld liefern Fallback-Werte. */
    public static function fromArray(array $data): self {
        $context = is_array($data['context'] ?? null) ? $data['context'] : [];
        return new self(
            (int)($data['year'] ?? 0),
            (string)($context['timezone'] ?? $data['timezone'] ?? 'UTC'),
            (string)($data['cacheStatus'] ?? 'unavailable'),
            array_values(array_map(static fn(mixed $date): string => (string)$date, is_array($data['publicHolidayDates'] ?? null) ? $data['publicHolidayDates'] : [])),
            isset($data['fetchedAt']) ? (string)$data['fetchedAt'] : null,
            is_array($data['publicHolidays'] ?? null) ? $data['publicHolidays'] : [],
            is_array($data['schoolHolidays'] ?? null) ? $data['schoolHolidays'] : [],
            (string)($context['countryCode'] ?? self::DEFAULT_COUNTRY_CODE),
            (string)($context['subdivisionCode'] ?? self::DEFAULT_SUBDIVISION_CODE),
        );
    }

    public function contractVersion(): string { return self::CONTRACT_VERSION; }
    public function year(): int { return $this->year; }
    public function timezone(): string { return $this->timezone; }
    public function countryCode(): string { return $this->countryCode; }
    public function subdivisionCode(): string { return $this->subdivisionCode; }
    /** @return array{timezone:string,countryCode:string,subdivisionCode:string} */
    public function context(): array {
        return [
            'timezone' => $this->timezone,
            'countryCode' => $this->countryCode,
            'subdivisionCode' => $this->subdivisionCode,
        ];
    }
    public function cacheStatus(): string { return $this->cacheStatus; }
    /** @return list<string> */
    public function publicHolidayDates(): array { return $this->publicHolidayDates; }
    /** @return list<array{startDate:string,endDate:string,name:string}> */
    public function publicHolidays(): array { return $this->publicHolidays; }

    /** @return list<array{startDate:string,endDate:string,name:string}> */
    public function schoolHolidays(): array { return $this->schoolHolidays; }
    public function fetchedAt(): ?string { return $this->fetchedAt; }
    public function isUsable(): bool { return $this->cacheStatus !== 'unavailable'; }

    /** @return array{contractVersion:string,year:int,timezone:string,context:array{timezone:string,countryCode:string,subdivisionCode:string},cacheStatus:string,publicHolidayDates:list<string>,publicHolidays:list<array{startDate:string,endDate:string,name:string}>,schoolHolidays:list<array{startDate:string,endDate:string,name:string}>,fetchedAt:?string} */
    public function toArray(): array {
        return [
            'contractVersion' => self::CONTRACT_VERSION,
            'year' => $this->year,
            'timezone' => $this->timezone,
            'context' => $this->context(),
            'cacheStatus' => $this->cacheStatus,
            'publicHolidayDates' => $this->publicHolidayDates,
            'publicHolidays' => $this->publicHolidays,
            'schoolHolidays' => $this->schoolHolidays,
            'fetchedAt' => $this->fetchedAt,
        ];
    }
}
