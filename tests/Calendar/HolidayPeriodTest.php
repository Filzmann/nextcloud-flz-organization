<?php

declare(strict_types=1);

use OCA\FlzOrganization\Calendar\HolidayPeriod;

// Fachliche Invariante: HolidayPeriod ist read-only, validiert Typ/Name/Daten
// (inkl. Grenzfaellen) und inklusive Datumsgrenzen. Ungueltige Eingaben duerfen
// nie ein Objekt liefern.

$period = HolidayPeriod::get(['type' => 'school', 'name' => ' Osterferien ', 'startDate' => '2026-04-02', 'endDate' => '2026-04-17']);
assertSame('school', $period->type(), 'Typ muss uebernommen werden.');
assertSame(['type' => 'school', 'name' => 'Osterferien', 'startDate' => '2026-04-02', 'endDate' => '2026-04-17'], $period->toArray(), 'toArray muss getrimmten Namen und validierte Daten liefern.');

// Grenzfaelle: eintaegiger Zeitraum (start == end) ist inklusive und gueltig
$single = HolidayPeriod::get(['type' => 'public', 'name' => 'Tag der Arbeit', 'startDate' => '2026-05-01', 'endDate' => '2026-05-01']);
assertSame('2026-05-01', $single->toArray()['endDate'], 'Eintaegiger Zeitraum muss erlaubt sein.');

// Negativfaelle
assertThrows(static fn() => HolidayPeriod::get(['type' => 'school', 'name' => 'x', 'startDate' => '2026-04-17', 'endDate' => '2026-04-02']), InvalidArgumentException::class, 'Ende vor Beginn darf nicht akzeptiert werden.');
assertThrows(static fn() => HolidayPeriod::get(['type' => 'holiday', 'name' => 'x', 'startDate' => '2026-04-02', 'endDate' => '2026-04-17']), InvalidArgumentException::class, 'Unbekannter Typ darf nicht akzeptiert werden.');
assertThrows(static fn() => HolidayPeriod::get(['type' => 'school', 'name' => '  ', 'startDate' => '2026-04-02', 'endDate' => '2026-04-17']), InvalidArgumentException::class, 'Leerer Name darf nicht akzeptiert werden.');
assertThrows(static fn() => HolidayPeriod::get(['type' => 'school', 'name' => 'x', 'startDate' => '2026-04-02', 'endDate' => '2026-04-17', 'extra' => 1]), InvalidArgumentException::class, 'Unbekannte Felder duerfen nicht akzeptiert werden.');
assertThrows(static fn() => HolidayPeriod::get(['type' => 'school', 'name' => 'x', 'startDate' => '02.04.2026', 'endDate' => '2026-04-17']), InvalidArgumentException::class, 'Nicht-ISO-Datum darf nicht akzeptiert werden.');
assertThrows(static fn() => $period->save(), LogicException::class, 'save() muss read-only werfen.');

fwrite(STDOUT, "HolidayPeriodTest: OK\n");
