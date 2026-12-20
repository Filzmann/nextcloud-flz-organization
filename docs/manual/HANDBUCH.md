# Filzmann Organisationsdienste

`flz_organization` ist die Laufzeitbasis der FLZ-Fach-Apps: Organisations-Snapshot,
Kalenderkontext (Region, Feiertage, Zeitzone), Absenz-Abfragen, Sperrzeiten und
die zentrale Autorisierung — alles über öffentliche V1-Verträge. Die App hält
keine eigenen Fachdaten der anderen Apps.

## Für Anwenderinnen und Anwender

### Organisationsübersicht (Hauptansicht)

Die App erscheint als Organisationsdienste in der Navigation und zeigt den
organisationsweiten Kontext: Bereiche, Teams, Gremien und Kalenderkontext, die die
Fach-Apps über die V1-Verträge konsumieren.

![Hauptansicht mit synthetischen Demo-Daten](screenshots/hauptansicht.png)

### Bedienung

In der Bedienansicht sehen berechtigte Nutzerinnen und Nutzer die
Organisationsstruktur und können die eigenen Kontexte einsehen. Schreibende Aktionen
erfolgen ausschließlich im Admin-Bereich.

![Bedienung mit synthetischen Demo-Daten](screenshots/bedienung.png)

## Für Administratorinnen und Administratoren

### Einrichtung

Aktivieren Sie `flz_organization` als erste FLZ-Laufzeit-App; alle FLZ-Fach-Apps
erwarten ihren öffentlichen V1-Vertrag. Im Admin-Bereich konfigurieren Sie:

- **Organisation**: Gremienname, Ausstellungsort, Anschrift, Ausschusskatalog,
  Bereiche und die native Gremien-/Gruppen-Zuordnung (`admin-organisation`).
- **Kalender**: Kalenderregion (z. B. `DE-BE`), Zeitzone (`Europe/Berlin`) und
  Feiertage über die OpenHolidays API (ODbL), gecacht als AppConfig mit täglichem
  Refresh (`admin-kalender`).

![Admin-Bereich Organisation mit synthetischen Demo-Daten](screenshots/admin-organisation.png)

![Admin-Bereich Kalender mit synthetischen Demo-Daten](screenshots/admin-kalender.png)

![Admin-Übersicht mit synthetischen Demo-Daten](screenshots/admin.png)

### Demo-Content-Zentrale

Der Admin-Bereich von `flz_organization` ist die zentrale Stelle, an der der
Datenschutzbeauftragte den Demo-Content aller Fach-Apps gesammelt (de-)aktivieren
kann. Pro App: `occ <app>:demo:seed` legt synthetische Daten an, `occ <app>:demo:cleanup`
räumt sie wieder auf (nur synthetische Konten/Gruppen, nie Fremddaten).

### Querverträge zu anderen Apps

Nahezu jede FLZ-Fach-App konsumiert diesen V1-Vertrag: Kalenderkontext und Feiertage
(flzcalendar, flzurlaub), Absenzen (flzurlaub als Provider, flzcalendar als
Consumer), Organisations-Snapshot und Autorisierung (flzrecruitment, flzplaner,
flzroom, …). Ohne `flz_organization` laufen die Fach-Apps fail-closed im
Standalone-Zustand — es ist daher ratsam, diese App immer zuerst zu aktivieren.

## Anhang für Entwicklerinnen und Entwickler: offene Verträge (V1)

Öffentliche V1-Grenze (kanonisch: `lib/PublicApi/V1/Contract.php`, Vertragsdoku
`docs/public-api-v1.md` in der App):

- `OrganizationSnapshot`, `HolidayCalendarSnapshot`/`HolidayCalendarProvider`,
  `CalendarContextSnapshot`/`CalendarContextProvider` (Region, Feiertage, Zeitzone).
- Events: `AbsenceQueryEvent`, `AbsenceEmployeeDiscoveryEvent`,
  `ScheduleConflictQueryEvent`, `IntegrationCapabilityQueryEvent` — fail-closed
  ohne Listener.
- `ProductFamilyCapability` (Version 1.0).
- Demo-Content-Vertrag DC-01: `flz_organization:demo:seed` / `:demo:cleanup`.
- Zentrale Regeln: `docs/contracts/public-v1-registry.md` (Parent).

Alle Screenshots in diesem Handbuch zeigen ausschließlich synthetische Demo-Daten.
