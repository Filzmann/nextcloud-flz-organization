<?php

declare(strict_types=1);

namespace OCA\FlzOrganization\Organization;

use InvalidArgumentException;
use OCA\FlzOrganization\Vendor\Filzmann\Shared\Organization\V1\TeamGroupCodec;

/**
 * Zweck: Hält den validierten, app-übergreifenden Vertrag der FLZ-Organisation.
 * Zusammenspiel: OrganizationSettingsService persistiert die Definition; Hierarchie, Rechte und Fachapps lesen denselben Snapshot.
 * Vertrag: Technische Rollenschlüssel bleiben stabil, während Gruppen-IDs, Anzeigenamen, Bereiche, Teams und Hierarchiekanten konfigurierbar sind.
 */
final class OrganizationDefinition {
    private const DEFAULT_SINGLE_OCCUPANT_ROLES = ['gf_as', 'pdl', 'deputy_pdl', 'gf_digi', 'assistant_gf_digi', 'finance_lead', 'bl', 'deputy_bl'];

    private function __construct(private array $data) {}

    public static function get(array $data): self {
        return new self(self::validate(self::migrate($data)));
    }

    /** @return list<self> */
    public static function get_all(array $items): array {
        return array_map(static fn(array $item): self => self::get($item), $items);
    }

    /**
     * @param array<string,string>|null $detectedIdentityGroupIds works_council_*-Schlüssel => erkannte vorhandene Gruppen-ID
     */
    public static function defaults(?array $detectedIdentityGroupIds = null): self {
        return self::get([
            'version' => 7,
            'teamGroupPrefix' => 'ASN-',
            'teamLabelPrefix' => 'Assistenzteam',
            'teamCodeMaxLength' => 16,
            'staffBlockLabel' => 'Geschäftsführung, Leitungen und Stabsstellen',
            'roles' => [
                'gf_as' => self::role('GF-AS', 'Geschäftsführung Assistenz', 10, staffBlock: true, singleOccupant: true, shortLabel: 'GF-AS'),
                'pdl' => self::role('PDL', 'Pflegedienstleitung', 20, staffBlock: true, singleOccupant: true, shortLabel: 'PDL'),
                'staff_hr' => self::role('Stab-HR', 'Stabsstelle HR', 30, peerEnabled: true, staffBlock: true),
                'staff_qmb' => self::role('Stab-QMB', 'Stabsstelle Qualitätsmanagement', 40, peerEnabled: true, staffBlock: true),
                'gf_digi' => self::role('GF-Digi', 'Geschäftsführung Digitales und Finanzen', 50, staffBlock: true, singleOccupant: true, shortLabel: 'GF-Digi'),
                'assistant_gf_digi' => self::role('AsdGF-Digi', 'Assistenz der Geschäftsführung Digitalisierung', 60, staffBlock: true, singleOccupant: true, shortLabel: 'AsdGF-Digi'),
                'finance_lead' => self::role('Leitung-Finanzen-Lohn', 'Leitung Finanzen und Lohn', 70, staffBlock: true, singleOccupant: true),
                'finance' => self::role('Finanzen', 'Finanzen', 80, peerEnabled: true, staffBlock: true),
                'payroll' => self::role('Lohn', 'Lohn', 85, peerEnabled: true, staffBlock: true),
                'it' => self::role('IT', 'IT', 90, peerEnabled: true, staffBlock: true, shortLabel: 'IT'),
                'fleet_management' => self::role('Fahrzeugverwaltung', 'Fahrzeugverwaltung', 95),
                'secretariat' => self::role('Sekretariat', 'Sekretariat', 100, peerEnabled: true, staffBlock: true),
                'reception' => self::role('Empfang', 'Empfang', 105),
                'bl' => self::role('BL', 'Büroleitung', 200, areaScoped: true, managementAreaScoped: true, singleOccupant: true, shortLabel: 'BL'),
                'deputy_bl' => self::role('StvBL', 'Stellvertretende Büroleitung', 210, areaScoped: true, managementAreaScoped: true, singleOccupant: true, shortLabel: 'stv. BL'),
                'office' => self::role('Buero', 'Büromitarbeiter*innen', 230, areaScoped: true, peerEnabled: true, shortLabel: 'BO'),
                'deputy_pdl' => self::role('StvPDL', 'Stellvertretende Pflegedienstleitung', 235, singleOccupant: true, shortLabel: 'stv. PDL'),
                'care_office' => self::role('Bueroorganisation-Pflege', 'Büroorganisation Pflege', 237, shortLabel: 'BO-Pflege'),
                'eb' => self::role('EB', 'Einsatzbegleitung', 220, areaScoped: true, peerEnabled: true, shortLabel: 'EB'),
                'pfk' => self::role('PFK', 'Pflegefachkraft', 240, peerEnabled: true, shortLabel: 'PFK'),
            ],
            'areas' => [
                'northeast' => ['groupId' => 'Bereich-Nordost', 'label' => 'Nordost', 'shortLabel' => 'NO', 'sortOrder' => 10],
                'west' => ['groupId' => 'Bereich-West', 'label' => 'West', 'shortLabel' => 'W', 'sortOrder' => 20],
                'south' => ['groupId' => 'Bereich-Sued', 'label' => 'Süd', 'shortLabel' => 'S', 'sortOrder' => 30],
            ],
            'identityGroups' => self::defaultIdentityGroups($detectedIdentityGroupIds),
            'hierarchy' => [
                'gf_as' => ['pdl', 'bl', 'staff_hr', 'staff_qmb', 'secretariat'],
                'gf_digi' => ['assistant_gf_digi', 'finance_lead', 'fleet_management', 'secretariat'],
                'assistant_gf_digi' => ['it'],
                'finance_lead' => ['finance', 'payroll'],
                'pdl' => ['deputy_pdl', 'care_office', 'pfk'],
                'deputy_pdl' => ['care_office', 'pfk'],
                'secretariat' => ['reception'],
                'bl' => ['deputy_bl', 'office', 'eb'],
                'deputy_bl' => ['office', 'eb'],
            ],
            'diagramOrder' => [],
            'diagramPositions' => [],
            'organizationTeams' => [
                ['id' => 'office-northeast', 'label' => 'Büro Nordost', 'roles' => ['office', 'bl', 'deputy_bl'], 'areas' => ['northeast'], 'sortOrder' => 10],
                ['id' => 'office-west', 'label' => 'Büro West', 'roles' => ['office', 'bl', 'deputy_bl'], 'areas' => ['west'], 'sortOrder' => 20],
                ['id' => 'office-south', 'label' => 'Büro Süd', 'roles' => ['office', 'bl', 'deputy_bl'], 'areas' => ['south'], 'sortOrder' => 30],
                ['id' => 'eb', 'label' => 'Einsatzbegleitungen', 'roles' => ['eb'], 'areas' => [], 'sortOrder' => 40],
                ['id' => 'pfk', 'label' => 'Pflegefachkräfte', 'roles' => ['deputy_pdl', 'care_office', 'pfk'], 'areas' => [], 'sortOrder' => 50],
                ['id' => 'staff', 'label' => 'Geschäftsführung, Leitungen und Stabsstellen', 'roles' => ['gf_as', 'pdl', 'staff_hr', 'staff_qmb', 'gf_digi', 'assistant_gf_digi', 'finance_lead', 'finance', 'payroll', 'it', 'secretariat'], 'areas' => [], 'sortOrder' => 60],
                ['id' => 'fleet-management', 'label' => 'Fahrzeugverwaltung', 'roles' => ['fleet_management'], 'areas' => [], 'sortOrder' => 70],
                ['id' => 'reception', 'label' => 'Empfang', 'roles' => ['reception'], 'areas' => [], 'sortOrder' => 80],
            ],
        ]);
    }

    public function toArray(): array { return $this->data; }

    public function save(): never {
        throw new \LogicException('Organisationsdefinitionen werden über den Einstellungsservice gespeichert.');
    }

    public function roles(): array { return $this->data['roles']; }
    public function areas(): array { return $this->data['areas']; }
    public function identityGroups(): array { return $this->data['identityGroups']; }
    public function hierarchy(): array { return $this->data['hierarchy']; }
    public function diagramOrder(): array { return $this->data['diagramOrder']; }
    public function diagramPositions(): array { return $this->data['diagramPositions']; }
    public function organizationTeams(): array { return $this->data['organizationTeams']; }
    public function teamGroupPrefix(): string { return $this->data['teamGroupPrefix']; }
    public function teamLabelPrefix(): string { return $this->data['teamLabelPrefix']; }
    public function teamCodeMaxLength(): int { return $this->data['teamCodeMaxLength']; }
    public function staffBlockLabel(): string { return $this->data['staffBlockLabel']; }

    /**
     * Vertrag: Ein Assistenzteam-Kürzel besteht nur aus Unicode-Buchstaben und Ziffern.
     * Dadurch werden ähnlich benannte technische oder frühere Suffix-Gruppen nicht versehentlich als eigene Teams behandelt.
     */
    public function normalizeTeamCode(string $teamCode): string {
        $teamCode = trim($teamCode);
        $maxLength = $this->teamCodeMaxLength();
        if (!TeamGroupCodec::isValidTeamCode($teamCode, $maxLength)) {
            throw new InvalidArgumentException("Teamkürzel dürfen höchstens {$maxLength} Buchstaben oder Ziffern enthalten; Umlaute sind erlaubt.");
        }
        return $teamCode;
    }

    /** @return list<string> */
    public function roleGroupIds(?callable $filter = null): array {
        $result = [];
        foreach ($this->roles() as $role) if ($filter === null || $filter($role)) $result[] = $role['groupId'];
        return $result;
    }

    /** @return list<string> */
    public function areaGroupIds(): array { return array_values(array_column($this->areas(), 'groupId')); }

    /** @return list<string> */
    public function roleKeysForGroups(array $groupIds): array {
        $lookup = array_fill_keys(array_map('strval', $groupIds), true);
        $result = [];
        foreach ($this->roles() as $key => $role) if (isset($lookup[$role['groupId']])) $result[] = $key;
        return array_values(array_unique($result));
    }

    /** @return list<string> */
    public function areaKeysForGroups(array $groupIds): array {
        $lookup = array_fill_keys(array_map('strval', $groupIds), true);
        $result = [];
        foreach ($this->areas() as $key => $area) if (isset($lookup[$area['groupId']])) $result[] = $key;
        return $result;
    }

    public function roleGroupId(string $key): ?string { return $this->roles()[$key]['groupId'] ?? null; }
    public function roleLabel(string $key): string { return $this->roles()[$key]['label'] ?? $key; }
    public function areaGroupId(string $key): ?string { return $this->areas()[$key]['groupId'] ?? null; }
    public function areaLabel(string $key): string { return $this->areas()[$key]['label'] ?? $key; }

    public function roleLabelForGroup(string $groupId): string {
        foreach ($this->roles() as $role) if ($role['groupId'] === $groupId) return $role['label'];
        return $groupId;
    }

    public function areaLabelForGroup(string $groupId): string {
        foreach ($this->areas() as $area) if ($area['groupId'] === $groupId) return $area['label'];
        return $groupId;
    }

    public function roleShortLabelForGroup(string $groupId): string {
        foreach ($this->roles() as $role) if ($role['groupId'] === $groupId) return $role['shortLabel'];
        return $groupId;
    }

    public function areaShortLabelForGroup(string $groupId): string {
        foreach ($this->areas() as $area) if ($area['groupId'] === $groupId) return $area['shortLabel'];
        return $groupId;
    }

    public function roleIsAreaScopedByGroup(string $groupId): bool {
        foreach ($this->roles() as $role) if ($role['groupId'] === $groupId) return $role['areaScoped'];
        return false;
    }

    public function roleManagementIsAreaScoped(string $key): bool { return (bool)($this->roles()[$key]['managementAreaScoped'] ?? false); }

    public function roleKeyForGroup(string $groupId): ?string {
        return $this->roleKeyForExactGroup($groupId);
    }

    private function roleKeyForExactGroup(string $groupId): ?string {
        foreach ($this->roles() as $key => $role) if ($role['groupId'] === $groupId) return $key;
        return null;
    }

    public function managesRole(string $actorRole, string $targetRole): bool {
        return $this->reaches($actorRole, $targetRole, []);
    }

    private function reaches(string $actorRole, string $targetRole, array $visited): bool {
        if (isset($visited[$actorRole])) return false;
        $visited[$actorRole] = true;
        foreach ($this->hierarchy()[$actorRole] ?? [] as $child) {
            if ($child === $targetRole || $this->reaches($child, $targetRole, $visited)) return true;
        }
        return false;
    }

    private static function role(string $groupId, string $label, int $sortOrder, bool $areaScoped = false, bool $managementAreaScoped = false, bool $peerEnabled = false, bool $staffBlock = false, bool $singleOccupant = false, ?string $shortLabel = null): array {
        return compact('groupId', 'label', 'sortOrder', 'areaScoped', 'managementAreaScoped', 'peerEnabled', 'staffBlock', 'singleOccupant') + ['shortLabel' => $shortLabel ?? $label, 'calendarVisible' => true];
    }

    /** Ergänzt veröffentlichte Organisationsversionen ausschließlich additiv. */
    private static function migrate(array $data): array {
        $version = (int)($data['version'] ?? 1);
        if ($version === 7) return $data;
        if (!in_array($version, [1, 2, 3, 4, 5, 6], true)) throw new InvalidArgumentException("Organisationsversion {$version} wird nicht unterstützt.");
        if (!isset($data['roles'], $data['areas'], $data['hierarchy'], $data['organizationTeams']) || !is_array($data['roles']) || !is_array($data['areas']) || !is_array($data['hierarchy']) || !is_array($data['organizationTeams'])) return $data;

        if ($version === 1) {
            foreach (self::versionTwoRoles() as $key => $role) if (!isset($data['roles'][$key])) $data['roles'][$key] = $role;
            self::appendHierarchyTargets($data['hierarchy'], [
                'pdl' => ['deputy_pdl', 'care_office', 'pfk'],
                'deputy_pdl' => ['care_office', 'pfk'],
                'gf_digi' => ['fleet_management'],
                'secretariat' => ['reception'],
            ]);

            self::migrateOrganizationTeam($data['organizationTeams'], 'pfk', 'Pflegefachkräfte', ['deputy_pdl', 'care_office', 'pfk'], 50, true);
            self::migrateOrganizationTeam($data['organizationTeams'], 'fleet-management', 'Fahrzeugverwaltung', ['fleet_management'], 70);
            self::migrateOrganizationTeam($data['organizationTeams'], 'reception', 'Empfang', ['reception'], 80);
            $version = 2;
        }

        if ($version === 2) {
            if (($data['roles']['finance']['label'] ?? null) === 'Finanzen und Lohn') {
                $data['roles']['finance']['label'] = 'Finanzen';
            }
            if (!isset($data['roles']['payroll'])) $data['roles']['payroll'] = self::role('Lohn', 'Lohn', 85, peerEnabled: true, staffBlock: true);
            self::appendHierarchyTargets($data['hierarchy'], ['finance_lead' => ['finance', 'payroll']]);
            self::migrateOrganizationTeam($data['organizationTeams'], 'staff', 'Geschäftsführung, Leitungen und Stabsstellen', ['payroll'], 60);
            $version = 3;
        }

        if ($version === 3) {
            $roleShortLabels = ['office' => 'BO', 'eb' => 'EB', 'pfk' => 'PFK', 'care_office' => 'BO-Pflege', 'it' => 'IT'];
            foreach ($data['roles'] as $key => &$role) {
                if (is_array($role) && !isset($role['shortLabel'])) $role['shortLabel'] = $roleShortLabels[(string)$key] ?? ($role['label'] ?? (string)$key);
            }
            unset($role);
            $areaShortLabels = ['northeast' => 'NO', 'west' => 'W', 'south' => 'S'];
            foreach ($data['areas'] as $key => &$area) {
                if (is_array($area) && !isset($area['shortLabel'])) $area['shortLabel'] = $areaShortLabels[(string)$key] ?? ($area['label'] ?? (string)$key);
            }
            unset($area);
            $version = 4;
        }

        if ($version === 4) {
            $data['identityGroups'] = self::defaultIdentityGroups();
            $version = 5;
        }

        if ($version === 5) {
            // Additiv: neue Identitätsgruppen (z. B. privacy_officer) in Bestandsdefinitionen ergänzen (2026-12-29).
            foreach (self::defaultIdentityGroups() as $identityKey => $identityDefault) {
                if (!isset($data['identityGroups'][$identityKey])) {
                    $data['identityGroups'][$identityKey] = $identityDefault;
                }
            }
            // Additiv: neue Rollen-Kürzel nur nachtragen, wenn das bestehende Kürzel
            // noch dem Anzeigenamen entspricht (Admin-Anpassungen bleiben erhalten).
            $newRoleShortLabels = ['gf_as' => 'GF-AS', 'pdl' => 'PDL', 'deputy_pdl' => 'stv. PDL', 'gf_digi' => 'GF-Digi', 'assistant_gf_digi' => 'AsdGF-Digi', 'bl' => 'BL', 'deputy_bl' => 'stv. BL'];
            foreach ($newRoleShortLabels as $roleKey => $shortLabel) {
                $role = $data['roles'][$roleKey] ?? null;
                if (is_array($role) && (($role['shortLabel'] ?? $role['label'] ?? '') === ($role['label'] ?? ''))) {
                    $data['roles'][$roleKey]['shortLabel'] = $shortLabel;
                }
            }
            $version = 6;
        }

        if ($version === 6) {
            // Additiv: freie 2D-Positionen der Organigramm-Knoten (v7, 2026-12-29).
            if (!isset($data['diagramPositions'])) $data['diagramPositions'] = [];
            $version = 7;
        }

        $data['version'] = $version;
        return $data;
    }

    private static function appendHierarchyTargets(array &$hierarchy, array $requirements): void {
        foreach ($requirements as $manager => $targets) {
            if (!isset($hierarchy[$manager])) $hierarchy[$manager] = [];
            if (!is_array($hierarchy[$manager])) continue;
            foreach ($targets as $target) if (!in_array($target, $hierarchy[$manager], true)) $hierarchy[$manager][] = $target;
        }
    }

    private static function versionTwoRoles(): array {
        return [
            'deputy_pdl' => self::role('StvPDL', 'Stellvertretende Pflegedienstleitung', 235, singleOccupant: true),
            'care_office' => self::role('Bueroorganisation-Pflege', 'Büroorganisation Pflege', 237),
            'fleet_management' => self::role('Fahrzeugverwaltung', 'Fahrzeugverwaltung', 95),
            'reception' => self::role('Empfang', 'Empfang', 105),
        ];
    }

    private static function migrateOrganizationTeam(array &$teams, string $id, string $label, array $requiredRoles, int $sortOrder, bool $prepend = false): void {
        foreach ($teams as &$team) {
            if (!is_array($team) || ($team['id'] ?? null) !== $id) continue;
            if (!isset($team['roles']) || !is_array($team['roles'])) return;
            $existingRoles = array_values(array_map('strval', $team['roles']));
            $missingRoles = array_values(array_diff($requiredRoles, $existingRoles));
            $team['roles'] = $prepend ? array_values(array_unique([...$missingRoles, ...$existingRoles])) : array_values(array_unique([...$existingRoles, ...$missingRoles]));
            unset($team);
            return;
        }
        unset($team);
        $teams[] = ['id' => $id, 'label' => $label, 'roles' => $requiredRoles, 'areas' => [], 'sortOrder' => $sortOrder];
    }

    private static function validate(array $data): array {
        foreach (['roles', 'areas', 'identityGroups', 'hierarchy', 'organizationTeams'] as $key) if (!isset($data[$key]) || !is_array($data[$key])) throw new InvalidArgumentException("Organisationsfeld {$key} fehlt.");
        $teamGroupPrefix = self::text($data['teamGroupPrefix'] ?? '', 'Team-Gruppenpräfix', 64);
        $teamLabelPrefix = self::text($data['teamLabelPrefix'] ?? '', 'Anzeigename der Assistenzteams', 64);
        $teamCodeMaxLength = (int)($data['teamCodeMaxLength'] ?? 0);
        if ($teamCodeMaxLength < 1 || $teamCodeMaxLength > 64) throw new InvalidArgumentException('Die maximale Teamkürzellänge muss zwischen 1 und 64 liegen.');
        $staffBlockLabel = self::text($data['staffBlockLabel'] ?? '', 'Titel des Leitungs- und Stabsblocks', 120);

        $roles = [];
        $groupIds = [];
        foreach ($data['roles'] as $key => $role) {
            self::key((string)$key, 'Rollenschlüssel');
            if (!is_array($role)) throw new InvalidArgumentException("Rolle {$key} ist ungültig.");
            $groupId = self::text($role['groupId'] ?? '', "Gruppen-ID der Rolle {$key}", 255);
            if (isset($groupIds[$groupId])) throw new InvalidArgumentException("Die Gruppen-ID {$groupId} ist mehrfach vergeben.");
            $groupIds[$groupId] = true;
            $roles[(string)$key] = [
                'groupId' => $groupId,
                'label' => self::text($role['label'] ?? '', "Anzeigename der Rolle {$key}", 120),
                'shortLabel' => self::text($role['shortLabel'] ?? $role['label'] ?? '', "Kürzel der Rolle {$key}", 120),
                'sortOrder' => (int)($role['sortOrder'] ?? 0),
                'areaScoped' => (bool)($role['areaScoped'] ?? false),
                'managementAreaScoped' => (bool)($role['managementAreaScoped'] ?? false),
                'peerEnabled' => (bool)($role['peerEnabled'] ?? false),
                'staffBlock' => (bool)($role['staffBlock'] ?? false),
                'singleOccupant' => (bool)($role['singleOccupant'] ?? in_array((string)$key, self::DEFAULT_SINGLE_OCCUPANT_ROLES, true)),
                'calendarVisible' => (bool)($role['calendarVisible'] ?? true),
            ];
        }
        foreach (['eb', 'deputy_pdl', 'care_office', 'fleet_management', 'reception', 'finance', 'payroll'] as $requiredRole) if (!isset($roles[$requiredRole])) throw new InvalidArgumentException("Die fachliche Rolle {$requiredRole} fehlt.");

        $areas = [];
        foreach ($data['areas'] as $key => $area) {
            self::key((string)$key, 'Bereichsschlüssel');
            if (!is_array($area)) throw new InvalidArgumentException("Bereich {$key} ist ungültig.");
            $groupId = self::text($area['groupId'] ?? '', "Gruppen-ID des Bereichs {$key}", 255);
            if (isset($groupIds[$groupId])) throw new InvalidArgumentException("Die Gruppen-ID {$groupId} ist mehrfach vergeben.");
            $groupIds[$groupId] = true;
            $areas[(string)$key] = ['groupId' => $groupId, 'label' => self::text($area['label'] ?? '', "Anzeigename des Bereichs {$key}", 120), 'shortLabel' => self::text($area['shortLabel'] ?? $area['label'] ?? '', "Kürzel des Bereichs {$key}", 120), 'sortOrder' => (int)($area['sortOrder'] ?? 0)];
        }

        $identityGroups = [];
        foreach ($data['identityGroups'] as $key => $identityGroup) {
            self::key((string)$key, 'Identitätsschlüssel');
            if (!is_array($identityGroup)) throw new InvalidArgumentException("Identitätsgruppe {$key} ist ungültig.");
            $groupId = self::text($identityGroup['groupId'] ?? '', "Gruppen-ID der Identität {$key}", 255);
            if (isset($groupIds[$groupId])) throw new InvalidArgumentException("Die Gruppen-ID {$groupId} ist mehrfach vergeben.");
            $groupIds[$groupId] = true;
            $identityGroups[(string)$key] = [
                'groupId' => $groupId,
                'label' => self::text($identityGroup['label'] ?? '', "Anzeigename der Identität {$key}", 120),
                'shortLabel' => self::text($identityGroup['shortLabel'] ?? $identityGroup['label'] ?? '', "Kürzel der Identität {$key}", 120),
            ];
        }
        if (!isset($identityGroups['works_council_member'])) throw new InvalidArgumentException('Die kanonische Betriebsratsmitgliedschaft fehlt.');

        // Spiegelvertrag: js/components/hierarchy-board.js erzeugt dieselben Rollen- bzw. Rolle::Bereich-Knoten-IDs.
        $knownDiagramNodes = [];
        foreach ($roles as $roleKey => $role) {
            if (!$role['areaScoped']) {
                $knownDiagramNodes[$roleKey] = true;
                continue;
            }
            foreach (array_keys($areas) as $areaKey) $knownDiagramNodes[$roleKey . '::' . $areaKey] = true;
        }
        $rawDiagramOrder = $data['diagramOrder'] ?? [];
        if (!is_array($rawDiagramOrder)) throw new InvalidArgumentException('Die visuelle Diagrammordnung ist ungültig.');
        $diagramOrder = [];
        $seenDiagramNodes = [];
        foreach ($rawDiagramOrder as $nodeId) {
            $nodeId = (string)$nodeId;
            if (!isset($knownDiagramNodes[$nodeId])) throw new InvalidArgumentException("Diagrammknoten {$nodeId} ist ungültig.");
            if (isset($seenDiagramNodes[$nodeId])) throw new InvalidArgumentException("Diagrammknoten {$nodeId} ist mehrfach angeordnet.");
            $seenDiagramNodes[$nodeId] = true;
            $diagramOrder[] = $nodeId;
        }

        // Freie 2D-Positionen der Organigramm-Knoten (Canvas-Koordinaten, ungeskaliert).
        $rawPositions = $data['diagramPositions'] ?? [];
        if (!is_array($rawPositions)) throw new InvalidArgumentException('Die Diagrammpositionen sind ungültig.');
        $diagramPositions = [];
        foreach ($rawPositions as $nodeId => $position) {
            $nodeId = (string)$nodeId;
            if (!isset($knownDiagramNodes[$nodeId])) throw new InvalidArgumentException("Diagrammknoten {$nodeId} ist ungültig.");
            if (!is_array($position) || !isset($position['x'], $position['y']) || !is_numeric($position['x']) || !is_numeric($position['y'])) {
                throw new InvalidArgumentException("Diagrammposition {$nodeId} ist ungültig.");
            }
            $diagramPositions[$nodeId] = [
                'x' => max(0, min(100000, (int)round((float)$position['x']))),
                'y' => max(0, min(100000, (int)round((float)$position['y']))),
            ];
        }

        $hierarchy = [];
        foreach ($data['hierarchy'] as $manager => $targets) {
            if (!isset($roles[$manager]) || !is_array($targets)) throw new InvalidArgumentException("Hierarchieeintrag {$manager} ist ungültig.");
            $normalizedTargets = [];
            foreach ($targets as $target) {
                $target = (string)$target;
                if (!isset($roles[$target]) || $target === $manager) throw new InvalidArgumentException("Hierarchieziel {$target} ist ungültig.");
                $normalizedTargets[] = $target;
            }
            $hierarchy[(string)$manager] = array_values(array_unique($normalizedTargets));
        }
        self::assertAcyclic($hierarchy, array_keys($roles));

        $teams = [];
        $teamIds = [];
        foreach ($data['organizationTeams'] as $team) {
            if (!is_array($team)) throw new InvalidArgumentException('Eine Organisationsteam-Definition ist ungültig.');
            $id = self::text($team['id'] ?? '', 'Team-ID', 64);
            self::key($id, 'Team-ID');
            if (isset($teamIds[$id])) throw new InvalidArgumentException("Die Team-ID {$id} ist mehrfach vergeben.");
            $teamIds[$id] = true;
            $roleKeys = self::references($team['roles'] ?? null, $roles, "Rollen des Teams {$id}");
            $areaKeys = self::references($team['areas'] ?? null, $areas, "Bereiche des Teams {$id}");
            $teams[] = ['id' => $id, 'label' => self::text($team['label'] ?? '', "Anzeigename des Teams {$id}", 120), 'roles' => $roleKeys, 'areas' => $areaKeys, 'sortOrder' => (int)($team['sortOrder'] ?? 0)];
        }

        return [
            'version' => 7,
            'teamGroupPrefix' => $teamGroupPrefix,
            'teamLabelPrefix' => $teamLabelPrefix,
            'teamCodeMaxLength' => $teamCodeMaxLength,
            'staffBlockLabel' => $staffBlockLabel,
            'roles' => $roles,
            'areas' => $areas,
            'identityGroups' => $identityGroups,
            'hierarchy' => $hierarchy,
            'diagramOrder' => $diagramOrder,
            'diagramPositions' => $diagramPositions,
            'organizationTeams' => $teams,
        ];
    }

    /**
     * @param array<string,string>|null $detectedIdentityGroupIds vorhandene Gruppen-IDs pro Identitätsschlüssel;
     *                                                            erkannte vorhandene Gruppen gewinnen vor den Default-Namen
     * @return array<string, array{groupId:string,label:string}>
     */
    private static function defaultIdentityGroups(?array $detectedIdentityGroupIds = null): array {
        $defaults = [
            'works_council_member' => ['groupId' => 'BR-Mitglieder', 'label' => 'Betriebsratsmitglieder', 'shortLabel' => 'BR'],
            'works_council_chair' => ['groupId' => 'BR-Vorsitzende', 'label' => 'Betriebsratsvorsitzende', 'shortLabel' => 'BR-Vors.'],
            'works_council_deputy' => ['groupId' => 'BR-Stellvertreter', 'label' => 'Stellvertretende Betriebsratsvorsitzende', 'shortLabel' => 'BR-Stv.'],
            'privacy_officer' => ['groupId' => 'Datenschutzbeauftragte', 'label' => 'Datenschutzbeauftragte', 'shortLabel' => 'DSB'],
        ];
        foreach ($defaults as $key => $entry) {
            $detected = $detectedIdentityGroupIds[$key] ?? null;
            if (is_string($detected) && $detected !== '') {
                $defaults[$key]['groupId'] = $detected;
            }
        }
        return $defaults;
    }

    private static function references(mixed $values, array $known, string $label): array {
        if (!is_array($values)) throw new InvalidArgumentException("{$label} fehlen.");
        $result = [];
        foreach ($values as $value) {
            $value = (string)$value;
            if (!isset($known[$value])) throw new InvalidArgumentException("{$label} enthalten den unbekannten Schlüssel {$value}.");
            $result[] = $value;
        }
        return array_values(array_unique($result));
    }

    private static function assertAcyclic(array $hierarchy, array $roles): void {
        $visit = static function (string $role, array $path) use (&$visit, $hierarchy): void {
            if (isset($path[$role])) throw new InvalidArgumentException('Die Organisationshierarchie enthält einen Zyklus.');
            $path[$role] = true;
            foreach ($hierarchy[$role] ?? [] as $child) $visit($child, $path);
        };
        foreach ($roles as $role) $visit($role, []);
    }

    private static function text(mixed $value, string $label, int $maxLength): string {
        $value = trim((string)$value);
        $length = preg_match_all('/./us', $value, $characters);
        if ($value === '' || $length === false || $length > $maxLength) throw new InvalidArgumentException("{$label} ist leer, ungültig kodiert oder zu lang.");
        return $value;
    }

    private static function key(string $value, string $label): void {
        if (!preg_match('/^[a-z][a-z0-9_-]*$/', $value)) throw new InvalidArgumentException("{$label} {$value} ist ungültig.");
    }
}
