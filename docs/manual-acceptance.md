# Manual acceptance

Field | Entry
--- | ---
App version | 
Nextcloud version | 
Source commit | 

ID | Check | Result | Why/Beleg/Abweichung
--- | --- | --- | ---
ORG-01 | Fresh install exposes an invalid empty organization snapshot until explicit configuration. | [ ] PASS [ ] FAIL | 
ORG-02 | Compatible V1 consumers load without LocalBase enabled. | [ ] PASS [ ] FAIL | 
ORG-03 | Missing, disabled, and incompatible provider states do not cause a fatal error. | [ ] PASS [ ] FAIL | 
ORG-04 | A malformed organization definition denies authorization and changes no state. | [ ] PASS [ ] FAIL | 
ORG-05 | Holiday success, stale-cache fallback, and unavailable first fetch are distinguishable. | [ ] PASS [ ] FAIL | 
ORG-06 | The current and next two holiday years are registered/refreshed by the background job. | [ ] PASS [ ] FAIL | 
ORG-07 | Deactivation, removal, and reinstall follow the documented development lifecycle. | [ ] PASS [ ] FAIL | 

This file is an unfilled repeatable instruction. Local entries are not release evidence.

## Bedienungsregression (Release-Gate)

Verbindliches Prinzip ab 2026-12-04: „Was funktioniert, darf bleiben“. Vor
jedem Release ist eine nachvollziehbare Auswirkungsanalyse des erlernten
Bedienablaufs zu dokumentieren; unbegründete Bedienungsregressionen oder
fehlende verpflichtende Nachweise blockieren die reguläre Freigabe. Details
stehen im lokalen Skill `work-in-nextcloud-app` (Abschnitt „UI and
accessibility contract“).

Dokumentierter Referenzstand bei Einführung (2026-12-04): kein freigegebener Tag vorhanden; Entwicklungsreferenzstand `9aa270f` (HEAD), Nextcloud 35.0.3.2 (lokale DDEV-Runtime nc-compat-reserved) – als Entwicklungsstand, nicht als freigegeben, kennzeichnen.

Automatisierter semantischer Browser-Smoke (lokale DDEV-Clean-Instanz, 2026-12-04, Stand `9aa270f`, Nextcloud 35.0.3.2, synthetische Demo-Daten, keine Pixelvergleiche): BESTANDEN – Admin sieht Admin-Bereich (HTTP 200, „Organisationsdienste-Verwaltung" sichtbar); normaler Demo-Nutzer `flz-demo-it` erhält auf `/apps/flz_organization/admin` serverseitig HTTP 403 (GET und POST), Gast 401; App-Menü des normalen Kontos enthält keinen Eintrag. Flow: `tests/js/browser-ddev-smoke.mjs` über `scripts/browser-ddev-smoke.sh` (Parent).

| Feld | Eintrag |
|---|---|
| Referenzstand (Release/Tag/Commit) | |
| Plattformversion (Nextcloud) | |
| Referenzstand freigegeben? | [ ] ja [ ] nein – dann eindeutig als Entwicklungsreferenzstand kennzeichnen, nicht als freigegeben ausgeben |
| Betroffene Rollen | |
| Betroffene Kernabläufe | |

Kernabläufe anhand stabiler semantischer Merkmale prüfen: notwendige Aktionen
auffindbar, Bezeichnungen und Reihenfolge nachvollziehbar, Navigation und
Kernabläufe erhalten, Berechtigungsgrenzen korrekt; bei relevanter Änderung
zusätzlich Tastatur/Fokus, responsive Ansicht, Fehlersituationen und fachliche
Standardwerte. Visuelle Vergleiche nur mit synthetischen Testdaten und nach
bewusster Prüfung. Ergebnis je Kernablauf dokumentieren (bestanden /
fehlgeschlagen / nicht geprüft / nicht betroffen mit Begründung); die
projektspezifischen Statusbegriffe dieses Formulars haben Vorrang.

| ID | Kernablauf | Geprüfte semantische Merkmale | Ergebnis | Warum/Beleg/Abweichung |
|---|---|---|---|---|
| R1 | Admin-Übersicht `Organisationsdienste` zeigt Konfigurationsstatus und die drei Verwaltungsbereiche. | HTTP 200 als Admin; Bezeichnung „Organisationsdienste-Verwaltung" sichtbar; Status-Karten gerendert | [ ] bestanden [ ] fehlgeschlagen [ ] nicht geprüft [ ] nicht betroffen | |
| R2 | Admin-Formulare für Organisationsdefinition und Kalenderkontext sind über die Admin-Navigation erreichbar und beschriftet. | HTTP 200 als Admin; Formulare mit Feldern (Rollen-Grid, Land/Region) sichtbar | [ ] bestanden [ ] fehlgeschlagen [ ] nicht geprüft [ ] nicht betroffen | |
| R3 | Normales Konto sieht keinen App-Menü-Eintrag und erhält direkten Aufruf des Admin-Bereichs serverseitig verweigert. | HTTP 403 (GET und POST) für Nicht-Admin; 401 für Gäste; kein App-Inhalt sichtbar | [ ] bestanden [ ] fehlgeschlagen [ ] nicht geprüft [ ] nicht betroffen | |

### Bedienungsregression Release 0.1.12 (2026-12-31)

| Feld | Eintrag |
|---|---|
| Referenzstand (Release/Tag/Commit) | freigegebener Store-Release 0.1.2 (signiert, `flz_organization-store-0.1.2-signed.tar.gz`) → Kandidat 0.1.12 aus `main` `524f93b` |
| Plattformversion (Nextcloud) | 35.0.4.3 (lokale DDEV-Runtime nextcloud-dev) |
| Referenzstand freigegeben? | [x] ja — 0.1.2 ist live im Nextcloud App Store |
| Betroffene Rollen | Nextcloud-Admin (Admin-Bereich der App) |
| Betroffene Kernabläufe | R1, R2 (Admin-Übersicht und Formulare) — verändert: grafischer Organigramm-Editor statt reiner Hierarchie-Liste; Rollentabelle als editierbare Tabelle mit Drag'n'Drop/Position, Gruppen-Umbenennung per Stift-Overlay, Rollenschlüssel-Sperre bei Nutzung durch andere Apps |

Wesentliche Änderung am erlernten Bedienablauf (Organigramm-Editor: Karten frei positionierbar, Verbindungen per Drag'n'Drop anlegbar/markierbar/löschbar, Bearbeitung pro Kasten über Edit-Overlay, Speichern bei Fokus-out, Hinzufügen/Löschen von Zeilen ohne Entfernung der Nextcloud-Gruppe, LDAP-Sicherheitsabfrage beim Gruppen-Umbenennen) wurde von Simon am 2026-12-31 ausdrücklich freigegeben („freigabe für organisation hiermit erteilt. die änderung ist gewollt“).

Ergebnis: R1/R2 bestanden — DDEV nextcloud-dev (NC 35.0.4.3), Stand `main` `524f93b`, CDP-Browser-Tests im echten Chrome (Drag-Matrix: Kartenmitte/Zonen/freie Fläche, Kanten anlegen + Duplikat ablehnen, Löschen markierter Kanten ohne Reset), Versions-Bumps 0.1.7–0.1.12 jeweils mit `occ upgrade` in DDEV, aria-hidden-A11y-Fix verifiziert; PHP (`php tests/run.php`) und JS (`node tests/run-js.mjs`) grün. R3 bestanden (Admin-Grenze unverändert: 403/401 für Nicht-Admin/Gast). Bekannte Kosmetik: Stoppschild-Cursor trotz erlaubtem Drop in manchen Browsern — als Learning Candidate 2026-12-29 erfasst, kein Bedienungsregress.

## Staging-Pass 2026-12-08 (DDEV nextcloud-dev, NC 35.0.3.2, nach `occ upgrade`)

- Admin-Route `/index.php/apps/flz_organization/admin` als admin HTTP 200 (Navigation `role=admin`; `/settings/admin/...` ist 403, da keine Settings-Section registriert — erwartet).

## DDEV-Abnahmelauf 2026-12-19 (maschinell prüfbarer Anteil)

Maschinell geprüft in diesem Lauf (DDEV `nextcloud-dev`, Nextcloud 35.0.3.2, `occ status`: maintenance false, needsDbUpgrade false):

- App ist enabled (`occ config:app:get flz_organization enabled` = yes).
- PHP-Suite `php tests/run.php`: OK. JS-Suite `node tests/run-js.mjs`: OK.
- Browser (headless Chrome, synthetischer Account `brwcheck`): `GET /index.php/apps/flz_organization/` → HTTP 200, App-Root vorhanden; keine JS-Konsolenfehler außer den umgebungsbedingten Theming-Favicon-500ern (appdata-Theming in DDEV nicht schreibbar) und fachlich erwarteten 403s (fehlende Berechtigung des synthetischen Accounts).

- Keine app-spezifischen DDEV-Smoke-Skripte vorhanden; Abdeckung über PHP-/JS-Suiten und Browser-Pass.


Manuelle Browser-Feinschritte (Tastatur/Fokus im Detail, reale Smartphone-Ansicht) bleiben außerhalb dieses Laufs und sind — soweit nicht oben als bestanden belegt — als „nicht geprüft“ zu werten.
