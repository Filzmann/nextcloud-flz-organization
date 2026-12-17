# Organisationsdienste (flz_organization)

Zentrale Organisationskonfiguration für Filzmann-Apps: Organisationsdefinition
(Rollen, Bereiche, Identitätsgruppen, Teams, Hierarchie), Kalenderkontext
(Land/Region für Ferien und Feiertage) und die Autorisierungsregeln, die andere
Filzmann-Apps (z. B. Filzmann Kalender, Filzmann Urlaubsplanung) für ihre
rollen- und bereichsbasierten Sichtbarkeiten auswerten.

## Für Anwenderinnen und Anwender

Organisationsdienste hat keine eigene Anwender-Oberfläche: Die App erscheint
nicht im App-Menü normaler Konten und ist rein administrativ. Sie entfaltet ihre
Wirkung in den anderen Filzmann-Apps, sobald eine Administratorin oder ein
Administrator die Organisation eingerichtet hat.

![App-Menü eines normalen Kontos mit synthetischen Demo-Daten](screenshots/hauptansicht.png)

Der direkte Aufruf des Admin-Bereichs ist für normale Konten serverseitig
untersagt (HTTP 403) – Sichtbarkeit und Zugriff richten sich ausschließlich
nach den serverseitigen Administrator-Rechten, nicht nach der Navigation.

![Zugriff verweigert (HTTP 403) für ein normales Konto mit synthetischen Demo-Daten](screenshots/bedienung.png)

## Für Administratorinnen und Administratoren

Die App wird über die App-Verwaltung von Nextcloud aktiviert. Anschließend steht
unter „Organisationsdienste" im Admin-Bereich (Einstellungen → Administration)
ein eigener Verwaltungsbereich zur Verfügung.

![Admin-Übersicht mit Konfigurationsstatus und synthetischen Demo-Daten](screenshots/admin.png)

Dort richten Sie die Organisationsdefinition ein: Rollen mit ihren
Nextcloud-Gruppen, Bereiche, Identitätsgruppen (z. B. Betriebsrat), die
Hierarchie und die Organisationseinheiten (Teams).

![Formular für die Organisationsdefinition mit synthetischen Demo-Daten](screenshots/admin-organisation.png)

Außerdem legen Sie den Kalenderkontext fest (Land und Region), über den die
Ferien- und Feiertage für alle angebundenen Apps geladen werden.

![Formular für den Kalenderkontext mit synthetischen Demo-Daten](screenshots/admin-kalender.png)

Alle Screenshots in diesem Handbuch zeigen ausschließlich synthetische Demo-Daten.
