# Store Readiness – flz_organization (Organisationsdienste)

Stand: 2026-12-07, Version 0.1.0, Branch `feat/org-store-readiness` (gepusht).

## Erledigt

- [x] App-ID `flz_organization` store-konform (Repo `Filzmann/nextcloud-flz-organization`)
- [x] Icon `img/app.svg` (Filzmann-Petrol #245b78, Organigramm-Glyph, 32×32 viewBox wie alle Filzmann-Apps) + Store-Screenshots `img/screenshots/` (synthetische Demo-Daten)
- [x] Store-Texte de/en in `appinfo/info.xml` (Summary + Description mit Funktionen, Standalone-Verhalten der Fachapps, 403-Hinweis), `<version>0.1.0</version>`
- [x] Handbuch V1 vollständig (`docs/manual/HANDBUCH.md`, `screenshots.tsv`, 5 Screenshots; `scripts/check-app-manuals` exit 0); PDF-Render im Kandidaten grün
- [x] Store-Kandidat gebaut: `dist/flz_organization-store-0.1.0.tar.gz` (Gate grün, Commit 9aa270f), SHA-256 `7e6b388e2a2152b215b7d13ee2826fb70a0c84900456acf9626f9e7aa89bc869`, Evidence `dist/flz_organization-store-0.1.0.evidence.json`
- [x] Admin-Zugriff serverseitig verifiziert (Clean-Instanz nc-compat-reserved, NC 35.0.3.2): Gast → 401, Nicht-Admin → HTTP 403 auf GET **und** POST (`{"message":"Das angemeldete Konto muss ein Administrator sein"}`), Admin → 200. Navigation ist keine Berechtigungsquelle.
- [x] Runtime-Matrix dokumentiert (`docs/runtime-matrix-test.md`): disable/enable/upgrade, remove+reinstall, Seed-Guard; Findings: Job-Row nach Fresh-Enable, app:remove-Bind-Mount-Hazard (nie `occ app:remove flz_organization` in DDEV mit Bind-Mount ausführen)
- [x] Tests grün: `php tests/run.php` (14 Dateien + isolated), `node tests/run-js.mjs`; Line-Coverage 86,20 % (918/1065)
- [x] Zertifikats-Key/CSR lokal: `~/.nextcloud/certificates/flz_organization.{key,csr}` (CN=flz_organization, RSA 2048)
- [x] Zertifikats-PR: nextcloud/app-certificate-requests#1543 (Branch `cert-flz_organization`, DCO grün). **Stand 07.12.2026:** CHANGES_REQUESTED von @mgallien (AI-Offenlegung im PR-Template) adressiert — Template-Abschnitt unverändert übernommen, DCO-Check grün, Antwort-Comment gepostet; wartet auf Re-Review/Merge durch das Nextcloud-Team (vgl. #1541, gemerged von mgallien)

## Offen (externe/manuelle Schritte)

1. **Zertifikat abholen**, sobald PR #1543 gemerged ist:
   `gh api repos/nextcloud/app-certificate-requests/contents/flz_organization/flz_organization.crt -H 'Accept: application/vnd.github.raw' -o ~/.nextcloud/certificates/flz_organization.crt`
2. **App registrieren** (manuell durch Simon): https://apps.nextcloud.com/developer/apps/new — App-ID `flz_organization`, Zertifikat `flz_organization.crt` + ID-Signatur:
   `echo -n "flz_organization" | openssl dgst -sha512 -sign ~/.nextcloud/certificates/flz_organization.key | openssl base64 -A`
   (fertige Signatur liegt nach Schritt 1 in `/tmp/flz_organization.idsig.txt`)
3. **Signieren + Releasen** (nach Schritt 1): Kandidat entpacken, auf der Clean-Instanz
   `ddev exec php html/occ integrity:sign-app --path=... --privateKey=.../flz_organization.key --certificate=.../flz_organization.crt`,
   `occ integrity:check-app` + manuelle sha512-Prüfung aller Hashes, repack als
   `dist/flz_organization-store-v0.1.0-signed.tar.gz`, Release-Signatur
   `openssl dgst -sha512 -sign <key> <tar.gz> | openssl base64 -A` (gegen crt verifizieren),
   GitHub-Release v0.1.0 (Repo Filzmann/nextcloud-flz-organization, Asset signed.tar.gz, HTTP 200 prüfen).
4. **Store-Upload**: `POST https://apps.nextcloud.com/api/v1/apps/releases` (JSON `{"download": <GitHub-Asset-URL>, "signature": <base64-sha512>}`, `Authorization: Token <Account-API-Token>`) → erwartet HTTP 201; danach Store-Seite https://apps.nextcloud.com/apps/flz_organization prüfen (listet 0.1.0).

## Evidence

- Kandidat + Evidence: `dist/flz_organization-store-0.1.0.tar.gz(.evidence.json)` im Parent
- Runtime/Sicherheit: `docs/runtime-matrix-test.md`, `docs/manual-acceptance.md`
- Nach Upload: Abschnitt hier mit HTTP-Codes, SHA-256, Signatur-Verifikation und Store-API-Antwort ergänzen (Pattern siehe `brsprechstundenbuch/docs/store-readiness.md`).

Ab Store-Release gilt ADR 0005 (Production: keine breaking changes an öffentlichen APIs, Verträgen, Schema, Berechtigungen, Metadaten).

## Stand 2026-12-06 (Kandidaten-Welle nc35-rc20261205-01)

- Store-Kandidat frisch gebaut aus aktuellem HEAD `3a319f9` (Branch `fix/browser-smoke-navigate-to`):
  `dist/flz_organization-store-nc35-rc20261205-01.tar.gz`, Gate grün, SHA-256 `74bb4a9985b24984775452ff55afd2c67dbfbd510f3d353ab797499e9c9d2022`, Evidence `dist/flz_organization-store-nc35-rc20261205-01.evidence.json`.
- Zertifikats-PR nextcloud/app-certificate-requests#1543 weiterhin OPEN (geprüft 2026-12-06); key+CSR lokal verifiziert (Pubkey-Match). Signierung sobald das Zertifikat nach Merge bereitsteht.

## Stand 2026-12-07 (Kandidaten-Welle nc35-rc20261207-01)

- Store-Kandidat frisch gebaut aus aktuellem HEAD `6049445` (Arbeitsbaum clean):
  `scripts/build-app-store-candidate.sh --app flz_organization --label nc35-rc20261207-01`
  Gate exit 0 → `dist/flz_organization-store-nc35-rc20261207-01.tar.gz`, SHA-256
  `7034ffffaf73833648f4b5624c17a0e10f74fd7751ef803c99462b0addd780da`, Evidence
  `dist/flz_organization-store-nc35-rc20261207-01.evidence.json` (inkl. gerendertem Handbuch-PDF) — signierfertig.
- Nach Merge von PR #1543: `flz_organization.crt` aus upstream master holen (siehe Offen-Schritt 1), Kandidaten entpacken, in DDEV signieren (`occ integrity:sign-app --privateKey=…/flz_organization.key --certificate=…/flz_organization.crt --path=<stage>`), sha512-Hashes in `appinfo/signature.json` verifizieren (inkl. Negativtest), als `dist/flz_organization-store-nc35-rc20261207-01-signed.tar.gz` repacken. Registrierung + Store-Upload bleiben menschlich freizugebende Delivery-Ereignisse (Simon).

## Stand 2026-12-08 (Signierung nc35-rc20261208-01)

- Zertifikats-PR nextcloud/app-certificate-requests#1543 **gemerged** 2026-12-08T13:28:53Z. `flz_organization.crt` aus upstream master geholt und gegen die lokale Kopie verifiziert (identisch, SHA-256 `99ccabe57682c1dd22cf471a1dac00150e3bcc1bbe2ee681f1ff738beec2c60f`; CN=flz_organization, Issuer NC Code Signing Intermediate, gültig bis 2037-03-15; key↔cert-Pubkey-Match bestanden).
- Store-Kandidat frisch gebaut aus HEAD `38dfd87` (Arbeitsbaum clean): `dist/flz_organization-store-nc35-rc20261208-01.tar.gz`, SHA-256 `d9e7544a1a75b0764e83e1bd863221f9cef1fb51f10603a2719902e480985556`, Evidence `dist/flz_organization-store-nc35-rc20261208-01.evidence.json`.
- Signierung in DDEV (NC 35.0.3.2) mit `occ integrity:sign-app` (key+crt): signiertes Archiv `dist/flz_organization-store-nc35-rc20261208-01-signed.tar.gz`, SHA-256 `f9808dadfd5deb2f5afd203defefb4c368e6e6310d28f6b985a932da734ff8ff`, 98 Dateien, Evidence `dist/flz_organization-store-nc35-rc20261208-01-signed.tar.gz.evidence.json`, signiert 2026-12-08T13:51:38Z (reproduzierbar, SOURCE_DATE_EPOCH=1796663415 = Commit-Epoche).
- Verifikation: alle 72 Hashes aus `appinfo/signature.json` sha512-match (mismatches=0); Negativtest (Tamper an `appinfo/info.xml`) erkannt (mismatches=1), nach Restore wieder 0. Log: `/home/filzmann/br-compat-gate/work/sign-20261208.log`.
- Verbleibend (manuell, Simon): App-Registrierung auf apps.nextcloud.com (crt + ID-Signatur aus key), Store-Upload (`POST /api/v1/apps/releases`), Store-Seite + GitHub-Release prüfen. Ab erstem Store-Release: ADR 0005 (Production).

## Stand 2026-12-08 (Registrierung + Store-Release 0.1.0 — LIVE)

- Registrierung `POST /api/v1/apps` (`id` + `certificate` PEM + `signature` = ID-Signatur aus `flz_organization.key`): **HTTP 201** am 2026-12-08.
- Erster Release-POST: **HTTP 400** — Store-XSD-Verstoß in `appinfo/info.xml` (`navigations` erwartete `navigation`-Kinder; `scripts`/`styles` sind im Store-Schema nicht vorgesehen). Fix in Commit `5154c26` (`<navigation role="admin">`; `scripts`/`styles` entfernt — die Admin-Templates laden `js/admin.js`/`css/admin.css` bereits selbst via `script()`/`style()`); lokal gegen `https://apps.nextcloud.com/schema/apps/info.xsd` validiert, `php tests/run.php` + JS-Verhaltenstests grün.
- Kandidat neu gebaut aus `5154c26` (`dist/flz_organization-store-nc35-rc20261208-01.tar.gz`, SHA-256 `2d146136fb9218ca31d47878440a910c44df3c2ba57d2266bb17e81ec3a49783`), in DDEV neu signiert: `dist/flz_organization-store-nc35-rc20261208-01-signed.tar.gz`, SHA-256 `ab100b4113af2e2073a9303125051c43057b7509adad8ad4f3d2a78fb856a978`, 72/72 Hashes match, Tamper-Negativtest bestanden, Evidence `…-signed.tar.gz.evidence.json`.
- GitHub-Release v0.1.0: Asset ersetzt (alte Asset-ID gelöscht, neu hochgeladen; Download-SHA256 = lokal `ab100b41…`, HTTP 200). Neue Release-Signatur (SHA512 mit `flz_organization.key`) gegen crt verifiziert (Verified OK).
- Erneuter Release-POST `POST /api/v1/apps/releases`: **HTTP 201** am 2026-12-08.
- Store-Seite `https://apps.nextcloud.com/apps/flz_organization` listet **0.1.0** (geprüft 2026-12-08).
- Ab diesem Release: ADR 0005 Production.
