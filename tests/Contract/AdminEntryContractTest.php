<?php

declare(strict_types=1);

// Vertrag „Eine Admin-Oberfläche“ (2026-12-29, Simon): Hub (orgsuite), OrgSuite und
// flz_organization erscheinen im Admin zusammengeführt. Per Suite-Vertrag besitzt
// OrgSuite den gemeinsamen Admin-Einstieg (Filzmann Hub) und bettet die
// Organisationsverwaltung ein; im Standalone (OrgSuite deaktiviert) stellt
// flz_organization den Admin-Einstieg selbst über den Navigations-Eintrag bereit.
// Deshalb darf flz_organization KEIN eigenes <settings>-Section registrieren.

$infoXml = file_get_contents(dirname(__DIR__, 2) . '/appinfo/info.xml');
assertTrue(is_string($infoXml), 'appinfo/info.xml must be readable.');

$xml = simplexml_load_string($infoXml);
assertTrue($xml !== false, 'appinfo/info.xml must be valid XML.');

$navigations = $xml->navigations ?? null;
assertTrue($navigations !== null, 'info.xml must register a <navigations> block.');
$foundAdminNavigation = false;
foreach ($navigations->navigation as $navigation) {
    if ((string)($navigation['role'] ?? '') === 'admin'
        && (string)($navigation->route ?? '') === 'flz_organization.admin.index') {
        $foundAdminNavigation = true;
    }
}
assertTrue($foundAdminNavigation, 'The admin navigation entry (flz_organization.admin.index) must stay registered for the standalone case.');

assertTrue(!isset($xml->settings), 'flz_organization must not register its own <settings> section: with active OrgSuite the single admin entry is the Filzmann Hub (orgsuite), which embeds this admin page. A second section would be confusing (2026-12-29, Simon).');

echo 'AdminEntryContractTest: OK' . PHP_EOL;
