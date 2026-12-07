# Roadmap

- Continue closing the uncovered PHP lines beyond the current 67.79% baseline
  (646/953); the new controller and background-job tests execute 68/68 and 8/8
  lines, and the dependency-light suite now contains ten test files. Overall
  PHP coverage remains below the 85% target. Runtime, browser, and full
  application coverage also remain incomplete.
- Complete the administration surface with explicit authorization-settings
  configuration and automated keyboard, focus, responsive, and scroll checks.
- Extend the empty permission inventory or add a PersonalDataProvider only if
  future app-owned actor scopes, user endpoints, or persisted personal values
  make them applicable.
- Prove the enabled-app DI, background-job, provider-failure, deactivation,
  removal, and reinstall matrix in the authorized Nextcloud runtime.
- Decide public App Store suitability and maintainer governance before any
  publication.

## Marktanalyse 2026-12-06 (Quelle: Parent docs/market-analysis/, siehe roadmap-empfehlungen.md, produkte/flz_organization.md, review-2026-12-06.md)

### MKT-ORG-01 – Zertifikats-PR #1543 mergen und Store-Upload

- Aufgabe: Zertifikats-PR #1543 mergen und den Store-Upload nach Freigabe durch Simon durchführen.
- Begründung: Store-Uploads der fertigen Kandidaten stehen als P2-Horizont H1 an erster Stelle; PR #1543 ist für flz_organization laut Review noch offen (Parent `docs/market-analysis/roadmap-empfehlungen.md`, `docs/market-analysis/review-2026-12-06.md`).
- Status: offen. Stand 07.12.2026: Store-Kandidat `nc35-rc20261207-01` aus HEAD `6049445` gebaut (Gate exit 0, SHA-256 `7034ffff…780da`, signierfertig); PR #1543 nach CHANGES_REQUESTED adressiert (AI-Offenlegung im PR-Template, DCO grün) — wartet auf Re-Review/Merge. Danach: crt holen, DDEV-Signierung, Store-Upload.
- Gate: Freigabe Simon

### MKT-ORG-02 – Suite-Pflicht-Provider weiter pflegen (FR-02)

- Aufgabe: Als Suite-Pflicht-Provider (öffentliche V1-Verträge, fail-closed) weiter pflegen; FR-02 (kleinste öffentliche V1-Grenzen, Aktivierungs-/Versionshandshake) aus dem systemweiten Zukunftsplan weiter umsetzen.
- Begründung: flz_organization ist als öffentlicher V1-Provider Kern des geplanten Compliance-Bundles für Behörden/KMU (Parent `docs/market-analysis/roadmap-empfehlungen.md`, `docs/market-analysis/produkte/flz_organization.md`).
- Status: offen
