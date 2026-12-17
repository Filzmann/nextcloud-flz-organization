<?php

declare(strict_types=1);

namespace OCA\FlzOrganization\Tests\Service;

use OCA\FlzOrganization\Calendar\CalendarContext;
use OCA\FlzOrganization\Calendar\CalendarContextSettingsService;
use OCA\FlzOrganization\Organization\AuthorizationSettingsService;
use OCA\FlzOrganization\Organization\OrganizationDefinition;
use OCA\FlzOrganization\Organization\OrganizationSettingsService;
use OCA\FlzOrganization\Service\OrganizationAdminService;
use OCA\FlzOrganization\Tests\FakeAppConfig;
use OCA\FlzOrganization\Tests\FakeSystemConfig;

// Fachliche Invariante: Fehlerpfade des Admin-Services liefern strukturierte
// Fehlerergebnisse (success=false bzw. valid=false, null-Payload, nicht-leere errors)
// und verändern den persistierten Stand nie partiell. Eine Fresh-Instanz ohne
// gespeicherte Organisation meldet getConfigurationStatus().valid === false.
// Ebene: Execution-Test gegen OrganizationAdminService mit FakeAppConfig.
// Beweist: Fehlerverträge und Nicht-Mutation. Beweist nicht: HTTP/Controller-Schicht.

$errConfig = new FakeAppConfig();
$errOrganization = new OrganizationSettingsService($errConfig);
$errCalendar = new CalendarContextSettingsService($errConfig, new FakeSystemConfig());
$errAuthorization = new AuthorizationSettingsService($errConfig, $errOrganization);
$errAdmin = new OrganizationAdminService($errOrganization, $errCalendar, $errAuthorization);

// Test 1: Fresh-Instanz ist nicht valide konfiguriert (weder Organisation persistiert noch Autorisierung gesetzt).
$statusFresh = $errAdmin->getConfigurationStatus();
assertSame(false, $statusFresh['organization']['persisted'], 'A fresh instance must not report a persisted organization.');
assertSame(false, $statusFresh['valid'], 'A fresh instance must report overall status invalid.');

// Test 2 (negativ): saveOrganizationDefinition mit doppelter Gruppen-ID schlägt fehl und persistiert nichts.
$invalidOrg = OrganizationDefinition::defaults()->toArray();
$invalidOrg['roles'] = [
    'office' => ['groupId' => 'doppelt', 'label' => 'Erste', 'order' => 10],
    'reception' => ['groupId' => 'doppelt', 'label' => 'Zweite', 'order' => 20],
];
$failedSave = $errAdmin->saveOrganizationDefinition($invalidOrg);
assertSame(false, $failedSave['success'], 'Saving an invalid definition must fail.');
assertSame(null, $failedSave['definition'], 'A failed save must return a null definition.');
assertSame(1, count($failedSave['errors']), 'A failed save must report exactly the validation error.');
assertSame(false, $errOrganization->state()['persisted'], 'A failed save must not persist anything.');

// Test 3 (negativ): validateOrganizationDefinition mit fehlendem Pflichtfeld liefert Defaults und Fehlerliste.
$missingFields = ['version' => 1];
$invalidValidation = $errAdmin->validateOrganizationDefinition($missingFields);
assertSame(false, $invalidValidation['valid'], 'Missing required fields must be rejected.');
assertSame(OrganizationDefinition::defaults()->toArray(), $invalidValidation['definition']->toArray(), 'Invalid validation must fall back to defaults.');
assertTrue(count($invalidValidation['errors']) >= 1, 'Invalid validation must report at least one error.');

// Test 4 (positiv): Gültiges Speichern persistiert; ein danach fehlgeschlagenes Speichern überschreibt nichts.
$validOrg = OrganizationDefinition::defaults()->toArray();
$validOrg['staffBlockLabel'] = 'Team';
$okSave = $errAdmin->saveOrganizationDefinition($validOrg);
assertSame(true, $okSave['success'], 'Saving a valid definition must succeed.');
$againFailed = $errAdmin->saveOrganizationDefinition($invalidOrg);
assertSame(false, $againFailed['success'], 'A later invalid save must fail.');
assertSame('Team', $errAdmin->getOrganizationDefinition()->toArray()['staffBlockLabel'], 'A failed save must not overwrite the persisted definition.');

// Test 5 (negativ): saveCalendarContext mit ungültigem Ländercode schlägt fehl und lässt den Stand unverändert.
$failedCalendar = $errAdmin->saveCalendarContext([
    'version' => CalendarContext::VERSION,
    'countryCode' => 'D1',
    'subdivisionCode' => 'DE-BY',
    'timezone' => 'Europe/Berlin',
]);
assertSame(false, $failedCalendar['success'], 'Saving an invalid calendar context must fail.');
assertSame(null, $failedCalendar['context'], 'A failed calendar save must return a null context.');
assertSame('DE-BE', $errAdmin->getCalendarContext()->subdivisionCode(), 'A failed calendar save must not change the persisted context.');

// Test 6 (negativ): validateCalendarContext mit unbekanntem Feld wird abgewiesen.
$unknownField = $errAdmin->validateCalendarContext([
    'version' => CalendarContext::VERSION,
    'countryCode' => 'DE',
    'subdivisionCode' => 'DE-BY',
    'timezone' => 'Europe/Berlin',
    'unexpected' => true,
]);
assertSame(false, $unknownField['valid'], 'Unknown fields must be rejected.');
assertSame(null, $unknownField['context'], 'Invalid calendar validation must return a null context.');
assertSame(1, count($unknownField['errors']), 'Unknown-field rejection must report exactly one error.');

// Test 7 (positiv): Gültiger Kalenderkontext wird persistiert und ist über den Service lesbar.
$okCalendar = $errAdmin->saveCalendarContext([
    'version' => CalendarContext::VERSION,
    'countryCode' => 'DE',
    'subdivisionCode' => 'DE-BY',
    'timezone' => 'Europe/Berlin',
]);
assertSame(true, $okCalendar['success'], 'Saving a valid calendar context must succeed.');
assertSame('DE-BY', $errAdmin->getCalendarContext()->subdivisionCode(), 'The persisted calendar context must be readable.');
assertSame('DE-BY', $errAdmin->getConfigurationStatus()['calendar']['subdivisionCode'], 'The status must reflect the persisted calendar context.');
