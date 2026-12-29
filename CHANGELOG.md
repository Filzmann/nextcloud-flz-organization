# Changelog

## Unreleased

- Admin-Seiten repariert (2026-12-29, Simon: „Hintergrund stimmt nicht, Configure-Organisation-Link führt ins nichts“): `AdminController` rendert die Admin-Seiten nicht mehr als RENDER_AS_GUEST (das malt den blauen Theming-Hintergrund hinter die Seite), sondern im normalen App-Shell (RENDER_AS_USER); alle internen Admin-Links/-Endpunkte in den Templates und Demo-Partials laufen jetzt über `$_['urls']` aus `IURLGenerator::linkToRoute()` im `AdminController` statt `link_to` (link_to lieferte URLs ohne `/apps/`-Präfix → 404; `link_to_route` ist in NC 35 kein verfügbarer Template-Helper). Vertrag: AdminRouteSecurityContractTest erweitert (kein RENDER_AS_GUEST, keine link_to-Admin-Links); `php tests/run.php` grün; per DDEV-Browser-Smoke verifiziert (Seite 200 mit App-Shell, Configure-Links auf /apps/flz_organization/admin/organization → 200).

- Deutsche Kataloge ergänzt (2026-12-29, Simon: „es fehlt die deutsche Übersetzung“): flz_organization lieferte nur `l10n/en.*` + `l10n/en_GB.*` — damit fehlten `l10n/de.json`/`de.js` und `l10n/de_DE.json`/`de_DE.js` (Identitätsabbildung der deutschen Quelltexte), die alle übrigen Suite-Apps pflegen. L10nCatalogContractTest prüft jetzt alle vier Locales (en, en_GB, de, de_DE); `php tests/run.php` grün (79 Keys × 4 Locales); per DDEV verifiziert (Admin-Sprache de → „Organisationsdienste-Verwaltung“ statt „Organization Services Administration“).

- Globale UI-Regeln umgesetzt (2026-12-29, Simon: „globale UI-Regeln nutzen, Scrollbars beachten“): Der Admin-App-Root `.app-flz_organization.admin-settings` ist jetzt selbst der vertikale Scrollcontainer mit opakem Hintergrund (`height: 100%`, `min-height: 0`, `overflow-y: auto`, `background: var(--color-main-background)`) und `scrollbar-gutter: stable` gegen Layout-Sprung beim Erscheinen der Scrollbar — statt des zuvor nötigen Core-Selektors `#content:has(...)`, den der globale Vertrag (docs/architecture.md, UI und Accessibility: Apps überschreiben weder `body` noch Core-Selektoren) verbietet. `max-width: 1200px` bleibt als begründete Ausnahme für die Admin-Formulare. Vertrag: AdminRouteSecurityContractTest prüft jetzt comment-bereinigt, dass css/admin.css keine `#content`/`body`-Overrides enthält und der Shell-Vertrag am App-Root steht; `php tests/run.php` grün.

- Eine Admin-Oberfläche (2026-12-29, Simon: „Hub, OrgSuite und Organisation im Admin zusammenführen“): flz_organization registriert bewusst KEIN eigenes `<settings>`-Section mehr — bei aktiver OrgSuite ist der Filzmann Hub der einzige Admin-Einstieg und bettet die Organisationsverwaltung ein; im Standalone bleibt der Admin-Einstieg über den bestehenden `<navigations role="admin">`-Eintrag („Organisationsdienste“) erreichbar. Test: AdminEntryContractTest (Navigations-Eintrag vorhanden, kein settings-Block); `php tests/run.php` grün.

- Rollen-Kürzel (shortLabel) im öffentlichen V1-Snapshot veröffentlicht (2026-12-29, Simon): `OrganizationSnapshotService` liefert `shortLabel` jetzt für Rollen, Bereiche und Identitätsgruppen; `OrganizationSnapshot::normalizeMappings` reicht es validiert durch (Default = label, additive Änderung des V1-Payloads, contractVersion bleibt 1.0). Identitätsgruppen unterstützen shortLabel in Validierung und Defaults (`works_council_member` → BR, `works_council_chair` → BR-Vors., `works_council_deputy` → BR-Stv., neu `privacy_officer` → DSB). Definitionsversion 5 → 6: Migration ergänzt `privacy_officer` additiv und trägt neue Rollen-Kürzel (GF-AS, PDL, stv. PDL, GF-Digi, AsdGF-Digi, BL, stv. BL) nur nach, wenn das bestehende Kürzel noch dem Anzeigenamen entspricht. Rollen-Kürzel bleiben im Admin-Formular („Kurzbezeichnung“) anpassbar. Tests: OrganizationSnapshotV1ContractTest (shortLabel in roles/areas/identityGroups), OrganizationDefinitionContractTest (Migration v5→v6 additiv, kein Überschreiben angepasster Kürzel); `php tests/run.php` grün.

- FR-02 Teil 1 (öffentliche V1-Verträge, nur additive Änderungen, ADR 0005): Contract-Handshake testbar gemacht — `Contract` dokumentiert den Aktivierungs-/Versionshandshake (Aktivierung → `class_exists` → `supports('1.0')`, fail-closed bei allem anderen); `AbsenceQueryEvent`, `AbsenceEmployeeDiscoveryEvent` und `IntegrationCapabilityQueryEvent` melden neu additiv `CONTRACT_VERSION = '1.0'` + `contractVersion()` (wie bereits `ScheduleConflictQueryEvent`). Fehlersemantik per Contract-Tests belegt: fail-closed (leere Ergebnisse ohne Listener, `unavailable` nie eine autoritative leere Liste, ungültiger Provider-Zustand leer/UNKNOWN), `InvalidArgumentException` bei Manipulation. 8 neue Provider-/Consumer-Contract-Tests unter `tests/Contract/` (Handshake, OrganizationSnapshot, OrganizationAuthorization, CalendarContext, HolidayCalendarProvider, Absence-, ScheduleConflict-, IntegrationCapability-Events), in `tests/suite.php` verankert; Doku in `docs/public-api-v1.md`. TDD: Red-Nachweis `php tests/suite.php` exit 255 („AbsenceQueryEvent must expose contractVersion() …“), danach Green. `php tests/run.php` exit 0 (33 Suite-Dateien), `node tests/run-js.mjs` exit 0; Parent-Vertragstests `tests/organization-provider-v1-contract.php` und `tests/holiday-calendar-context-v1-contract.php` exit 0. Bekannte rote Tests unverändert: `tests/Ui/L10nCatalogContractTest.php` exit 255 (bekannter Privacy-Provider-Schlüssel fehlt in en/en_GB).

- Demo-Content DC-01 Berechtigungsregel ergänzt (ausdrücklich beauftragt von Simon, 19.12.2026): Solange KEIN DPO existiert, darf der Admin nicht ausgesperrt werden. Neue öffentliche Methode `DemoContentToggleService::canToggle(string $uid): bool` — true genau dann, wenn uid Mitglied der nativen Gruppe „Datenschutzbeauftragte“ ist ODER die Gruppe fehlt/leer ist UND uid nativer Nextcloud-Admin ist (`IGroupManager->isAdmin`); sobald die DPO-Gruppe mindestens ein Mitglied hat, genügt Admin allein nicht mehr (deny by default). Fail-closed bei Backend-Fehlern (`Throwable` → false). `setActive()` prüft serverseitig bei jeder Aktion weiterhin die Session-UID über `canToggle()`; `state()` und die Admin-UI (`canToggle`/`dpoExists`) nutzen dieselbe Regel serverseitig. Fehler-/Hinweistext ohne DPO: „Solange die Gruppe „Datenschutzbeauftragte“ kein Mitglied hat, darf nur der Nextcloud-Admin den Demo-Content umschalten.“ (l10n-Kataloge ergänzt); mit DPO bleibt „nur DPO“. Doku: `docs/architecture.md` Abschnitt DC-01. TDD: Service-/Controller-Tests um die Fallback-Fälle erweitert (DPO-Mitglied, Admin mit/ohne DPO, leere/fehlende Gruppe, Nicht-Admin, Backend-Fehler); `php tests/run.php` und `node tests/run-js.mjs` exit 0.
- Demo-Content gemäß DC-01 (Systemweiter Auftrag, Korrektur Simon 19.12.2026: zentrale Steuerung liegt im Adminbereich von flz_organization): Zentrale kollektive Steuerung im Adminbereich (Sektion „Demo-Content“, Schalter `role="switch"` mit aria-live-Status). `DemoContentToggleService` prüft serverseitig bei jeder Aktion erneut die Mitgliedschaft in der nativen Gruppe „Datenschutzbeauftragte“ (deny by default, fail-closed auch bei Backend-Fehlern), schaltet ausschließlich über `IEventDispatcher->dispatchTyped(new DemoContentStateChangedEvent($active))` (Vendor-Bundle flz_shared neu gerollt, Event/Interface/DemoAccountProvisioningService aus dem uncommitteten flz_shared-Vertrag) und schreibt einen Audit-Eintrag (actor, timestamp, Zielzustand) über das native LoggerInterface mit strukturiertem Kontext — ohne DB-Migration, ohne direkte Änderungen fremder App-Daten (ADR 0002). POST-Route CSRF-geschützt, manipulierte Zielzustände → 400, Nicht-DPO → 403. Eigenes Demo-Pack: `OrganizationDemoPackService` (DemoContentPackInterface, Pack-ID `flz_organization-demo`) mit synthetischer Demo-Organisation und Demokonten `flz-demo-organization-*` über die Suite-Demokonto-Registry; `DemoAdminController` (install/cleanup mit Admin-Check + `confirmed === true`), occ-Commands `flz_organization:demo:seed`/`:cleanup`, `DemoContentStateChangedListener` (setActive 1:1 auf `demo_content_active`), Backup/Wiederherstellung einer vorhandenen Organisationsdefinition beim Cleanup. UI deutsch, semantisch, Templates über `templates/partials/backend/…`. Tests: 8 neue PHP-Testdateien (u. a. Positiv/Negativ/CSRF-Metadaten, Consumer-Contract gegen das Vendor-Event) + JS-Verhaltenstests (100 % Zeilenabdeckung js/). `php tests/run.php` und `node tests/run-js.mjs` grün.
- BR-Identitätsgruppen: Beim Erststart (nicht persistierte Definition) werden vorhandene passende Gruppen über den kanonischen `BrRoleGroupDetector` (flz_shared 0.6.0) erkannt und als Default vorgeschlagen (z. B. „Betriebsrat*“ statt „BR-*“-Duplikaten). Persistierte Definitionen bleiben unberührt. Neues Vendor-Bundle `vendor/flz-shared` (0.6.0) mit Autoload in `Application`/Test-Bootstrap. Test `tests/Organization/IdentityGroupDetectionTest.php`.
- Store-Release 0.1.0 live (2026-12-08): Zertifikats-PR #1543 gemerged, App registriert (HTTP 201); erster Release-POST 400 (Store-XSD: navigations/scripts/styles) → info.xml-Fix `5154c26`, Kandidat neu signiert (SHA-256 `ab100b41…a978`), GitHub-Asset v0.1.0 ersetzt, POST HTTP 201; Store-Seite listet 0.1.0. Ab jetzt Production (ADR 0005). MKT-ORG-01 erledigt.

- Store-Readiness 2026-12-08: Zertifikats-PR #1543 gemerged (13:28:53Z), crt verifiziert; Kandidat `nc35-rc20261208-01` aus HEAD `38dfd87` in DDEV signiert und sha512-verifiziert inkl. Negativtest — signiertes Archiv `dist/flz_organization-store-nc35-rc20261208-01-signed.tar.gz` (SHA-256 `f9808dad…ff8ff`, 98 Dateien). Verbleibend: App-Registrierung + Store-Upload (Simon). Details in `docs/store-readiness.md`.
- Store-Readiness: Kandidat `nc35-rc20261207-01` aus HEAD `6049445` gebaut (Gate exit 0, SHA-256 `7034ffff…780da`, signierfertig). Zertifikats-PR #1543: angeforderte Änderungen adressiert (AI-Offenlegung im PR-Template, DCO grün) — wartet auf Merge; danach crt holen + DDEV-Signierung + Store-Upload (Delivery-Ereignis Simon). Details in `docs/store-readiness.md`.

- Clarified that the existing configuration ProcessingMetadataProvider remains
  applicable while no app-owned subject records require a PersonalDataProvider.
- Corrected its catalog's configuration-access projection to the native
  administrator boundary and included the existing processing test in the
  isolated local runner after repairing its bootstrap path.

- L10N-Migration (ZM-06): Kataloge `l10n/de.*` + `l10n/en_GB.*` (englische Quelltexte), `tests/Ui/L10nCatalogContractTest.php`, `docs/l10n-inventory.md`.

- Provider for the public flz_kapazitaet V1 contract `AssistantContextQueryEvent`: new `Listener/AssistantContextListener` answers with the ASN team in the logged-in user's office (team + assistants from the public flzplaner V1 catalog `AcuteShiftCatalogProvider::teamsForBureaux` for the user's areas via the organization definition), fail-closed without session/valid definition/area/planer. Registered in `Application::register` (fires only when flz_kapazitaet is installed). New `Service/PlanerTeamCatalogGateway` wraps the planer catalog read-only. Test: `tests/Service/AssistantContextListenerTest.php` (provider + fail-closed cases).
- Expanded the dependency-light PHP suite from eight to ten test files with
  controller and background-job coverage (68/68 and 8/8 lines). The fresh PHP
  measurement increased from 49.95% (476/953) to 67.79% (646/953); CI now
  enforces the new threshold. Overall PHP, runtime, browser, and full
  application coverage remain incomplete.
- Added executable administration JavaScript behavior tests; the measured
  `js/admin.js` line coverage is now 100.00% (51/51), enforced in CI. The
  original 0.00% measurement remains documented as the starting point.
- Added reproducible PHP/JavaScript coverage CI and initial measured regression
  thresholds of 49.95% PHP and 0.00% JavaScript, with uncovered files included.
- Instrumented both isolated bootstrap and main PHP tests through the existing
  development-only runner and made the incomplete UI coverage explicit.
- Created the standalone `flz_organization` Category-B runtime app.
- Extended the public organization snapshot with validated identity groups,
  including the canonical `works_council_member` identity consumed by the
  permission matrix.
- Added public V1 organization snapshot and authorization services, calendar
  context and holiday providers, and absence/conflict/capability events.
- Added fail-closed AppConfig ownership, holiday refresh infrastructure, and
  dependency-light provider contract tests.
- Added a CSRF-protected administration surface for organization definition
  and calendar-context configuration, with read-only authorization status.
- Added background job for daily holiday calendar cache refresh.
- Added a lazy V1 PermissionProvider integration for the permission matrix;
  the complete empty inventory documents that the app grants no app-owned
  actor permissions.
- Removed the synthetic PersonalDataProvider because the app owns no personal
  values and the provider is therefore not applicable.
- Replaced unsupported bootstrap registration calls and the invalid service
  alias factory with supported Nextcloud event-listener registration.
- Added comprehensive unit and integration tests for new components.
- Added runtime matrix test documentation for DI, background-job, deactivation,
  removal, and reinstall scenarios.

- info.xml: Marketing-Positionierung (DSGVO/Self-Hosted/AGPL, Filzmann-Brand) in name/summary/description; website/bugs-URL ergänzt; l10n-Kataloge synchronisiert.

## 0.1.0 (2026-12-04) – Erstes Store-Release

- Store-Auftritt: Version 0.1.0, Store-Texte de/en in `appinfo/info.xml`, Icon `img/app.svg` (Filzmann-Petrol #245b78 mit Organigramm-Glyph), Store-Screenshots `img/screenshots/`.
- Handbuch V1 neu aufgebaut: `docs/manual/HANDBUCH.md` + `screenshots.tsv` + Screenshots (ausschließlich synthetische Demo-Daten, aufgenommen auf der Clean-Instanz).
- Admin-Bereich serverseitig geprüft: Nicht-Admins erhalten HTTP 403 (GET und POST), Gäste 401; Navigation ist keine Berechtigungsquelle.
- Runtime-Matrix auf NC 35 dokumentiert (`docs/runtime-matrix-test.md`): disable/enable/upgrade, remove+reinstall-Zyklus, Seed-Guard; Finding: Job-Row nach Fresh-Enable sowie app:remove-Bind-Mount-Hazard.
- Test-Suite: 14 PHP-Testdateien (inkl. neuer Execution-Tests für HolidayCalendarService-Cache-Lebenszyklus und OrganizationAdminService-Fehlerpfade) + JS-Verhaltenstests grün; Line-Coverage 86,20 % (918/1065, Xdebug+phpcov).

## 0.1.0-dev.2 - 2026-11-07

- Initial administration surface implementation with CSRF protection
- Version bump to 0.1.0-dev.2 in info.xml
- Added admin navigation entry in Nextcloud admin panel

## 0.1.0-dev.1 - 2026-10-29

- Initial app structure with public API V1 contracts
- Organization snapshot, authorization, calendar, and holiday services
- Public event system for absence, conflict, and capability queries

