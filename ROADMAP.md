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

### MKT-ORG-02 – Suite-Pflicht-Provider weiter pflegen (FR-02)

- Aufgabe: Als Suite-Pflicht-Provider (öffentliche V1-Verträge, fail-closed) weiter pflegen; FR-02 (kleinste öffentliche V1-Grenzen, Aktivierungs-/Versionshandshake) aus dem systemweiten Zukunftsplan weiter umsetzen.
- Begründung: flz_organization ist als öffentlicher V1-Provider Kern des geplanten Compliance-Bundles für Behörden/KMU (Parent `docs/market-analysis/roadmap-empfehlungen.md`, `docs/market-analysis/produkte/flz_organization.md`).
- Status: Teil 1 (Provider-Repo) umgesetzt — Contract-Handshake + fail-closed Fehlersemantik + additive Provider-/Consumer-Contract-Tests pro Vertrag in `tests/Contract/` (siehe CHANGELOG Unreleased). Offen: Consumer-Repos (Teil 2) und die DDEV-Laufzeitmatrix (Aktivierung/Deaktivierung/Inkompatibilität im echten Container).
