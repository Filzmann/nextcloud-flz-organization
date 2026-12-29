<?php

declare(strict_types=1);

namespace OCA\FlzOrganization\Service;

use OCA\FlzOrganization\Calendar\CalendarContext;
use OCA\FlzOrganization\Calendar\CalendarContextSettingsService;
use OCA\FlzOrganization\Organization\AuthorizationSettingsService;
use OCA\FlzOrganization\Organization\OrganizationDefinition;
use OCA\FlzOrganization\Organization\OrganizationSettingsService;
use OCA\FlzOrganization\PublicApi\V1\OrganizationRoleUsageQueryEvent;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IGroupManager;
use OCP\IL10N;

/**
 * Bereitstellt Admin-spezifische Lese- und Validierungsmethoden für die
 * Organisationskonfiguration.
 * 
 * Dieser Service ist als Vorarbeit für die Admin-Oberfläche gedacht und
 * bietet eine zentrale Schnittstelle für die Verwaltung der Organisations-
 * einstellungen, Kalenderkontexte und Autorisierungsregeln.
 */
final class OrganizationAdminService {
    public function __construct(
        private OrganizationSettingsService $organizationSettings,
        private CalendarContextSettingsService $calendarSettings,
        private AuthorizationSettingsService $authorizationSettings,
        private ?IGroupManager $groupManager = null,
        private ?IL10N $l10n = null,
        private ?IEventDispatcher $eventDispatcher = null,
    ) {}

    /** Lokalisierung der fachlichen Fehlertexte; im Test ohne IL10N identity. */
    private function t(string $text): string
    {
        return $this->l10n?->t($text) ?? $text;
    }

    /**
     * Fragt aktivierte Fachapps per OrganizationRoleUsageQueryEvent, welche
     * Rollenschlüssel ihre App-Logik persistiert verwendet. Fail-closed: ohne
     * Dispatcher/Listener ist die Menge leer.
     * @return array<string,list<string>> roleKey => Provider-App-IDs
     */
    public function usedRoleKeys(): array {
        if ($this->eventDispatcher === null || !class_exists(OrganizationRoleUsageQueryEvent::class)) {
            return [];
        }
        $event = new OrganizationRoleUsageQueryEvent();
        $this->eventDispatcher->dispatchTyped($event);
        return $event->usedRoleKeys();
    }

    /**
     * Sperre: Ein Rollenschlüssel, den Fachapp-Logik verwendet, darf nicht
     * umbenannt werden. Prüft gegen die gemeldeten usedRoleKeys.
     * @param array<string,list<string>> $usedRoleKeys
     */
    private function assertRoleKeyEditable(string $oldKey, string $newKey, array $usedRoleKeys): void {
        if ($oldKey === $newKey) {
            return;
        }
        $providers = $usedRoleKeys[$oldKey] ?? [];
        if ($providers !== []) {
            throw new \InvalidArgumentException("Der Rollenschlüssel {$oldKey} wird von App-Logik verwendet (" . implode(', ', $providers) . ') und darf nicht geändert werden.');
        }
    }

    /**
     * Gibt die aktuelle Organisationsdefinition zurück.
     */
    public function getOrganizationDefinition(): OrganizationDefinition {
        return $this->organizationSettings->definition();
    }

    /**
     * Besetzung der Leitungsebene (Rollen mit staffBlock): Personen in der
     * Rollengruppe; bei bereichsbezogenen Rollen zusätzlich je Bereich die
     * Schnittmenge aus Rollengruppe und Bereichsgruppe (analog CalendarGroupProfile).
     * multiPersons listet Personen mit mehr als einer Leitungszuordnung
     * (z. B. BL Nordost und West in einer Person oder zwei Leitungsrollen).
     * Nur Admin-Kontext; datensparsam begrenzt (max. $limit Personen je Zuordnung).
     * Fehlende Gruppen liefern eine leere Besetzung, keinen Fehler.
     *
     * @return array{roles: array<string, array{occupants: list<array{uid: string, displayName: string}>, areas: array<string, list<array{uid: string, displayName: string}>>}>, multiPersons: list<array{uid: string, displayName: string, assignments: list<string>}>}
     */
    public function leadershipOccupants(int $limit = 10): array {
        $definition = $this->organizationSettings->definition();
        $roles = [];
        $assignments = [];
        foreach ($definition->roles() as $roleKey => $role) {
            if (!($role['staffBlock'] ?? false)) {
                continue;
            }
            $groupId = (string)($role['groupId'] ?? '');
            $roleUsers = [];
            if ($groupId !== '' && $this->groupManager !== null) {
                $group = $this->groupManager->get($groupId);
                if ($group !== null) {
                    foreach (array_slice($group->getUsers(), 0, $limit) as $user) {
                        $uid = $user->getUID();
                        $roleUsers[$uid] = [
                            'uid' => $uid,
                            'displayName' => $user->getDisplayName() !== '' ? $user->getDisplayName() : $uid,
                        ];
                    }
                }
            }
            $areas = [];
            if (!empty($role['areaScoped'])) {
                foreach ($definition->areas() as $areaKey => $area) {
                    $areaGroupId = (string)($area['groupId'] ?? '');
                    $areaGroup = $areaGroupId !== '' && $this->groupManager !== null ? $this->groupManager->get($areaGroupId) : null;
                    if ($areaGroup === null) {
                        continue;
                    }
                    $areaUsers = [];
                    foreach (array_slice($areaGroup->getUsers(), 0, $limit) as $user) {
                        $uid = $user->getUID();
                        if (!isset($roleUsers[$uid])) {
                            continue; // nur Personen, die auch die Rolle innehaben
                        }
                        $areaUsers[] = $roleUsers[$uid];
                    }
                    if ($areaUsers !== []) {
                        $areas[$areaKey] = array_values($areaUsers);
                        foreach ($areaUsers as $u) {
                            $this->noteAssignment($assignments, $u, $roleKey . '::' . $areaKey);
                        }
                    }
                }
            }
            $roles[$roleKey] = ['occupants' => array_values($roleUsers), 'areas' => $areas];
            if (empty($role['areaScoped'])) {
                foreach ($roleUsers as $u) {
                    $this->noteAssignment($assignments, $u, $roleKey);
                }
            }
        }
        $multiPersons = [];
        foreach ($assignments as $uid => $data) {
            if (count($data['assignments']) > 1) {
                sort($data['assignments']);
                $multiPersons[] = ['uid' => $uid, 'displayName' => $data['displayName'], 'assignments' => $data['assignments']];
            }
        }
        return ['roles' => $roles, 'multiPersons' => $multiPersons];
    }

    /**
     * Merkt eine Leitungszuordnung (Rolle bzw. Rolle::Bereich) pro Person für die
     * Mehrfachbesetzungs-Prüfung.
     *
     * @param array<string, array{displayName: string, assignments: list<string>}> $assignments
     * @param array{uid: string, displayName: string} $user
     */
    private function noteAssignment(array &$assignments, array $user, string $assignment): void {
        $uid = $user['uid'];
        if (!isset($assignments[$uid])) {
            $assignments[$uid] = ['displayName' => $user['displayName'], 'assignments' => []];
        }
        if (!in_array($assignment, $assignments[$uid]['assignments'], true)) {
            $assignments[$uid]['assignments'][] = $assignment;
        }
    }

    /**
     * Gibt den aktuellen Kalenderkontext zurück.
     */
    public function getCalendarContext(): CalendarContext {
        return $this->calendarSettings->context();
    }

    /**
     * Gibt die aktuellen Autorisierungseinstellungen zurück.
     */
    public function getAuthorizationSettings(): array {
        return [
            'valid' => $this->authorizationSettings->isValid(),
            'calendarPeerEditing' => $this->authorizationSettings->calendarPeerEditing(),
            'vacationPeerEditing' => $this->authorizationSettings->vacationPeerEditing(),
            'vacationPeerApproval' => $this->authorizationSettings->vacationPeerApproval(),
        ];
    }

    /**
     * Validiert eine neue Organisationsdefinition vor dem Speichern.
     * 
     * @param array $data Die zu validierenden Daten
     * @return array{valid:bool, definition:OrganizationDefinition, errors:array}
     */
    public function validateOrganizationDefinition(array $data): array {
        $errors = [];
        
        try {
            $definition = OrganizationDefinition::get($data);
            return ['valid' => true, 'definition' => $definition, 'errors' => []];
        } catch (\InvalidArgumentException $e) {
            $errors[] = $this->t($e->getMessage());
            return ['valid' => false, 'definition' => OrganizationDefinition::defaults(), 'errors' => $errors];
        } catch (\Throwable $e) {
            $errors[] = $this->t('Ungültige Organisationsdefinition: ') . $this->t($e->getMessage());
            return ['valid' => false, 'definition' => OrganizationDefinition::defaults(), 'errors' => $errors];
        }
    }

    /**
     * Speichert eine neue Organisationsdefinition.
     * 
     * @param array $data Die zu speichernden Daten
     * @return array{success:bool, definition:OrganizationDefinition|null, errors:array}
     */
    public function saveOrganizationDefinition(array $data): array {
        try {
            $data = $this->resolveNewGroups($data);
            $data = $this->normalizeRoleKeys($data);
        } catch (\InvalidArgumentException $e) {
            return ['success' => false, 'definition' => null, 'errors' => [$this->t($e->getMessage())]];
        }
        $validation = $this->validateOrganizationDefinition($data);

        if (!$validation['valid']) {
            return ['success' => false, 'definition' => null, 'errors' => $validation['errors']];
        }

        // Gruppen umbenennen erst nach erfolgreicher Validierung und vor dem
        // Persistieren: Fehlerhafte Anzeigenamen dürfen weder Gruppe noch
        // Definition verändern.
        try {
            $this->applyGroupRenames($data);
        } catch (\InvalidArgumentException $e) {
            return ['success' => false, 'definition' => null, 'errors' => [$this->t($e->getMessage())]];
        }

        try {
            $definition = $this->organizationSettings->save($data);
            return ['success' => true, 'definition' => $definition, 'errors' => []];
        } catch (\Throwable $e) {
            return ['success' => false, 'definition' => null, 'errors' => [$this->t('Speichern fehlgeschlagen: ') . $this->t($e->getMessage())]];
        }
    }

    /**
     * Benennt Nextcloud-Gruppen anhand des Admin-Formularfelds groupDisplayName um.
     * Nur der Anzeigename wird geändert (setDisplayName) — die GID und damit alle
     * Rollen-/Bereichs-/Identitäts-Referenzen bleiben stabil. Gruppen-IDs sind in
     * einer validen Definition eindeutig, daher kann kein Namenskonflikt auftreten.
     * Nicht existierende Gruppen und leere Namen werden abgelehnt.
     */
    private function applyGroupRenames(array $data): void {
        if ($this->groupManager === null) {
            return;
        }
        foreach (['roles', 'areas', 'identityGroups'] as $section) {
            if (!is_array($data[$section] ?? null)) {
                continue;
            }
            foreach ($data[$section] as $entry) {
                if (!is_array($entry)) {
                    continue;
                }
                $gid = isset($entry['groupId']) && is_string($entry['groupId']) ? $entry['groupId'] : '';
                $name = isset($entry['groupDisplayName']) && is_string($entry['groupDisplayName']) ? trim($entry['groupDisplayName']) : null;
                if ($gid === '' || $name === null) {
                    continue;
                }
                if ($name === '') {
                    throw new \InvalidArgumentException("Der Gruppenname für {$gid} darf nicht leer sein.");
                }
                $length = preg_match_all('/./us', $name);
                if ($length === false || $length > 255) {
                    throw new \InvalidArgumentException("Der Gruppenname für {$gid} ist ungültig kodiert oder zu lang.");
                }
                $group = $this->groupManager->get($gid);
                if ($group === null) {
                    throw new \InvalidArgumentException("Die Gruppe {$gid} existiert nicht in Nextcloud.");
                }
                if ($group->getDisplayName() === $name) {
                    continue;
                }
                if (!$group->setDisplayName($name)) {
                    throw new \InvalidArgumentException("Der Anzeigename der Gruppe {$gid} konnte nicht geändert werden.");
                }
            }
        }
    }

    /**
     * Löst Neuanlage-Vorschläge "new:<name>" in Rollen-, Bereichs- und
     * Identitätsgruppen auf: die Gruppe wird erst beim expliziten Speichern
     * angelegt, nie automatisch.
     */
    private function resolveNewGroups(array $data): array {
        if ($this->groupManager === null) {
            return $data;
        }
        foreach (['roles', 'areas', 'identityGroups'] as $section) {
            if (!is_array($data[$section] ?? null)) {
                continue;
            }
            foreach ($data[$section] as $key => $entry) {
                if (!is_array($entry) || !is_string($entry['groupId'] ?? null)) {
                    continue;
                }
                $gid = $entry['groupId'];
                if (str_starts_with($gid, 'new:')) {
                    $name = substr($gid, 4);
                    if ($name !== '' && !$this->groupManager->groupExists($name)) {
                        $this->groupManager->createGroup($name);
                    }
                    $data[$section][$key]['groupId'] = $name;
                }
            }
        }
        return $data;
    }

    /**
     * Benennt Rollenschlüssel aus dem Admin-Formular um: Das Formular indiziert die
     * Zeilen über den bisherigen Array-Schlüssel und liefert den (editierbaren)
     * neuen Schlüssel als roleKey. Der neue Schlüssel muss dem Schlüsselformat
     * entsprechen und eindeutig sein; Hierarchie-, Team- und Diagramm-Referenzen
     * werden auf den neuen Schlüssel umgeschrieben, bevor die Definition validiert wird.
     */
    private function normalizeRoleKeys(array $data): array {
        if (!is_array($data['roles'] ?? null)) {
            return $data;
        }
        $map = [];
        $seen = [];
        $usedRoleKeys = $this->usedRoleKeys();
        foreach ($data['roles'] as $key => $role) {
            $newKey = is_array($role) && isset($role['roleKey']) && is_string($role['roleKey']) ? trim($role['roleKey']) : (string)$key;
            if (!preg_match('/^[a-z][a-z0-9_-]*$/', $newKey)) {
                throw new \InvalidArgumentException("Rollenschlüssel {$newKey} ist ungültig.");
            }
            $this->assertRoleKeyEditable((string)$key, $newKey, $usedRoleKeys);
            if (isset($seen[$newKey])) {
                throw new \InvalidArgumentException("Der Rollenschlüssel {$newKey} ist mehrfach vergeben.");
            }
            $seen[$newKey] = true;
            if ($newKey !== (string)$key) {
                $map[(string)$key] = $newKey;
            }
        }
        if ($map === []) {
            return $data;
        }
        $roles = [];
        foreach ($data['roles'] as $key => $role) {
            $roles[$map[(string)$key] ?? (string)$key] = $role;
        }
        $data['roles'] = $roles;
        if (isset($data['hierarchy']) && is_array($data['hierarchy'])) {
            $hierarchy = [];
            foreach ($data['hierarchy'] as $manager => $targets) {
                $newManager = $map[(string)$manager] ?? (string)$manager;
                $hierarchy[$newManager] = is_array($targets)
                    ? array_map(static fn($target): string => $map[(string)$target] ?? (string)$target, $targets)
                    : $targets;
            }
            $data['hierarchy'] = $hierarchy;
        }
        if (isset($data['organizationTeams']) && is_array($data['organizationTeams'])) {
            foreach ($data['organizationTeams'] as $i => $team) {
                if (is_array($team) && isset($team['roles']) && is_array($team['roles'])) {
                    $data['organizationTeams'][$i]['roles'] = array_map(static fn($roleKey): string => $map[(string)$roleKey] ?? (string)$roleKey, $team['roles']);
                }
            }
        }
        if (isset($data['diagramOrder']) && is_array($data['diagramOrder'])) {
            $data['diagramOrder'] = array_map(static function ($node) use ($map): string {
                $node = (string)$node;
                if (str_contains($node, '::')) {
                    [$roleKey, $areaKey] = explode('::', $node, 2);
                    return ($map[$roleKey] ?? $roleKey) . '::' . $areaKey;
                }
                return $map[$node] ?? $node;
            }, $data['diagramOrder']);
        }
        if (isset($data['diagramPositions']) && is_array($data['diagramPositions'])) {
            $positions = [];
            foreach ($data['diagramPositions'] as $node => $position) {
                $node = (string)$node;
                if (str_contains($node, '::')) {
                    [$roleKey, $areaKey] = explode('::', $node, 2);
                    $node = ($map[$roleKey] ?? $roleKey) . '::' . $areaKey;
                } else {
                    $node = $map[$node] ?? $node;
                }
                $positions[$node] = $position;
            }
            $data['diagramPositions'] = $positions;
        }
        return $data;
    }

    /**
     * Autosave-Whitelist für einzelne Rollenfelder (Fokus-out) bzw. die
     * Sortierreihenfolge (Drag'n'Drop). Alles andere wird abgelehnt.
     */
    private const ROLE_FIELDS = ['label', 'shortLabel', 'roleKey', 'groupId', 'groupDisplayName'];

    /** Boolesche Rollen-Flags, die per Autosave aus dem Organigramm-Karten-Overlay änderbar sind. */
    private const ROLE_BOOL_FIELDS = ['areaScoped', 'managementAreaScoped', 'peerEnabled', 'staffBlock', 'singleOccupant', 'calendarVisible'];

    /**
     * Autosave der Struktur-Sektionen (Hierarchie-Kanten, visuelle
     * Diagrammreihenfolge, Bereiche, Organisationsteams) aus dem
     * Organigramm-Editor. Die vier Sektionen ersetzen den bisherigen Stand;
     * Rollen und Grundeinstellungen bleiben unangetastet — Ausnahme: eine übergebene
     * $roleOrder (visuelle Lesefolge) setzt ausschließlich die Rollen-sortOrder. Validierung und
     * Persistenz laufen über denselben Pfad wie der Formular-Submit
     * (saveOrganizationDefinition inkl. Zyklus- und Referenzprüfung), ungültige
     * Eingaben ändern nichts am persistierten Stand.
     *
     * @param array<string, list<string>> $hierarchy Leitungsrolle => unterstellte Rollenschlüssel
     * @param list<string> $diagramOrder visuelle Knoten-IDs (Rolle bzw. rolle::bereich)
     * @param array<string, array> $areas Bereichsschlüssel => Bereichsdaten
     * @param list<array> $teams Organisationsteams
     * @param list<string> $roleOrder visuelle Lesefolge (links oben zeilenweise nach rechts unten)
     * @param array<string, array{x:int, y:int}> $diagramPositions freie Canvas-Positionen der Knoten;
     *        ein leeres Array erhält den bisherigen Stand (urlencoded-POSTs können leere Maps nicht übertragen)
     * @return array{success:bool, errors:array, definition?:array}
     */
    public function updateStructure(array $hierarchy, array $diagramOrder, array $areas, array $teams, array $roleOrder = [], array $diagramPositions = []): array
    {
        $data = $this->organizationSettings->definition()->toArray();
        $data['hierarchy'] = $hierarchy;
        $data['diagramOrder'] = array_values(array_map('strval', $diagramOrder));
        if ($diagramPositions !== []) {
            $data['diagramPositions'] = $diagramPositions;
        }
        $data['areas'] = $areas;
        // Die visuelle Lesefolge des Organigramms (links oben zeilenweise nach rechts unten)
        // bestimmt die Rollen-sortOrder; alle übrigen Rollenfelder bleiben unangetastet.
        if ($roleOrder !== []) {
            try {
                $data = $this->applyOrder($data, $roleOrder);
            } catch (\InvalidArgumentException $e) {
                return ['success' => false, 'errors' => [$this->t($e->getMessage())]];
            }
        }
        // urlencoded-POSTs können leere Listen nicht übertragen (fehlende Params);
        // ein absentier roles/areas-Schlüssel an einem Team bedeutet daher leere Liste.
        foreach ($teams as $index => $team) {
            if (is_array($team)) {
                if (!array_key_exists('roles', $team)) $teams[$index]['roles'] = [];
                if (!array_key_exists('areas', $team)) $teams[$index]['areas'] = [];
            }
        }
        $data['organizationTeams'] = array_values($teams);
        $result = $this->saveOrganizationDefinition($data);
        if (!$result['success']) {
            return ['success' => false, 'errors' => $result['errors']];
        }
        return ['success' => true, 'errors' => [], 'definition' => $result['definition']->toArray()];
    }

    /**
     * Fachlich erforderliche Rollen (Spiegel zu OrganizationDefinition::validate):
     * Diese dürfen nicht gelöscht werden, weil die Validierung sie zwingend verlangt.
     */
    private const REQUIRED_ROLE_KEYS = ['eb', 'deputy_pdl', 'care_office', 'fleet_management', 'reception', 'finance', 'payroll'];

    /**
     * Legt eine neue Rolle an und speichert über den normalen Pfad. Die
     * Nextcloud-Gruppe wird — falls als "new:"-Vorschlag übergeben — wie beim
     * Formular-Speichern erst beim Speichern angelegt. Leerer Rollenschlüssel
     * wird generiert (rolle_1, rolle_2, ...).
     * @return array{success:bool, errors:array, roleKey?:string}
     */
    public function addRole(string $roleKey = '', string $label = '', string $shortLabel = '', string $groupId = ''): array {
        $data = $this->organizationSettings->definition()->toArray();
        if (!is_array($data['roles'] ?? null)) {
            $data['roles'] = [];
        }
        $roleKey = trim($roleKey);
        if ($roleKey === '') {
            $roleKey = $this->generateRoleKey($data['roles']);
        }
        if (!preg_match('/^[a-z][a-z0-9_-]*$/', $roleKey)) {
            return ['success' => false, 'errors' => [$this->t("Rollenschlüssel {$roleKey} ist ungültig.")]];
        }
        if (isset($data['roles'][$roleKey])) {
            return ['success' => false, 'errors' => [$this->t("Der Rollenschlüssel {$roleKey} ist bereits vergeben.")]];
        }
        $usedProviders = $this->usedRoleKeys()[$roleKey] ?? [];
        if ($usedProviders !== []) {
            return ['success' => false, 'errors' => [$this->t("Der Rollenschlüssel {$roleKey} wird von App-Logik verwendet (" . implode(', ', $usedProviders) . ') und darf nicht neu vergeben werden.')]];
        }
        $label = trim($label);
        $shortLabel = trim($shortLabel);
        $sortOrder = 10;
        foreach ($data['roles'] as $role) {
            if (is_array($role)) {
                $sortOrder = max($sortOrder, (int)($role['sortOrder'] ?? 0) + 10);
            }
        }
        $data['roles'][$roleKey] = [
            'groupId' => trim($groupId),
            'label' => $label,
            'shortLabel' => $shortLabel !== '' ? $shortLabel : $label,
            'sortOrder' => $sortOrder,
            'roleKey' => $roleKey,
        ];
        $result = $this->saveOrganizationDefinition($data);
        if (!$result['success']) {
            return ['success' => false, 'errors' => $result['errors']];
        }
        return ['success' => true, 'errors' => [], 'roleKey' => $roleKey, 'definition' => $result['definition']->toArray()];
    }

    /**
     * Löscht eine Rolle aus der Organisationsdefinition. Die zugeordnete
     * Nextcloud-Gruppe wird bewusst NICHT gelöscht. Referenzen auf den
     * Rollenschlüssel (Hierarchie, Organisationsteams, Diagrammreihenfolge)
     * werden entfernt; fachlich erforderliche Rollen sind löschgeschützt.
     * @return array{success:bool, errors:array}
     */
    public function deleteRole(string $roleKey): array {
        $data = $this->organizationSettings->definition()->toArray();
        if (!isset($data['roles'][$roleKey]) || !is_array($data['roles'][$roleKey])) {
            return ['success' => false, 'errors' => [$this->t("Die Rolle {$roleKey} existiert nicht.")]];
        }
        if (in_array($roleKey, self::REQUIRED_ROLE_KEYS, true)) {
            return ['success' => false, 'errors' => [$this->t("Die Rolle {$roleKey} ist fachlich erforderlich und kann nicht gelöscht werden.")]];
        }
        unset($data['roles'][$roleKey]);
        if (isset($data['hierarchy']) && is_array($data['hierarchy'])) {
            unset($data['hierarchy'][$roleKey]);
            foreach ($data['hierarchy'] as $manager => $targets) {
                if (is_array($targets)) {
                    $data['hierarchy'][$manager] = array_values(array_filter($targets, static fn($target): bool => (string)$target !== $roleKey));
                }
            }
        }
        if (isset($data['organizationTeams']) && is_array($data['organizationTeams'])) {
            foreach ($data['organizationTeams'] as $i => $team) {
                if (is_array($team) && isset($team['roles']) && is_array($team['roles'])) {
                    $data['organizationTeams'][$i]['roles'] = array_values(array_filter($team['roles'], static fn($role): bool => (string)$role !== $roleKey));
                }
            }
        }
        if (isset($data['diagramOrder']) && is_array($data['diagramOrder'])) {
            $data['diagramOrder'] = array_values(array_filter($data['diagramOrder'], static function ($node) use ($roleKey): bool {
                $node = (string)$node;
                if (str_contains($node, '::')) {
                    [$nodeRoleKey] = explode('::', $node, 2);
                    return $nodeRoleKey !== $roleKey;
                }
                return $node !== $roleKey;
            }));
        }
        if (isset($data['diagramPositions']) && is_array($data['diagramPositions'])) {
            $data['diagramPositions'] = array_filter($data['diagramPositions'], static function ($node) use ($roleKey): bool {
                $node = (string)$node;
                if (str_contains($node, '::')) {
                    [$nodeRoleKey] = explode('::', $node, 2);
                    return $nodeRoleKey !== $roleKey;
                }
                return $node !== $roleKey;
            }, ARRAY_FILTER_USE_KEY);
        }
        $result = $this->saveOrganizationDefinition($data);
        if (!$result['success']) {
            return ['success' => false, 'errors' => $result['errors']];
        }
        return ['success' => true, 'errors' => [], 'definition' => $result['definition']->toArray()];
    }

    /** Generiert einen eindeutigen, formatkonformen Rollenschlüssel (rolle_1, rolle_2, ...). */
    private function generateRoleKey(array $roles): string {
        $i = 1;
        while (isset($roles["rolle_{$i}"])) {
            $i++;
        }
        return "rolle_{$i}";
    }

    /**
     * Wendet eine einzelne Feldänderung (Autosave nach Fokus-out bzw. Drag'n'Drop)
     * auf die persistierte Definition an und speichert über den normalen Pfad
     * (resolveNewGroups, normalizeRoleKeys, Validierung, applyGroupRenames, Save).
     * @return array{success:bool, errors:array, roleKey?:string}
     */
    public function updateRoleField(string $roleKey, string $field, string $value, array $order = []): array {
        $data = $this->organizationSettings->definition()->toArray();
        if (!is_array($data['roles'] ?? null)) {
            $data['roles'] = [];
        }
        try {
            if ($field === 'order') {
                $data = $this->applyOrder($data, $order);
            } else {
                if (!in_array($field, self::ROLE_FIELDS, true) && !in_array($field, self::ROLE_BOOL_FIELDS, true)) {
                    throw new \InvalidArgumentException("Das Feld {$field} darf nicht per Autosave geändert werden.");
                }
                if (!isset($data['roles'][$roleKey]) || !is_array($data['roles'][$roleKey])) {
                    throw new \InvalidArgumentException("Die Rolle {$roleKey} existiert nicht.");
                }
                if (in_array($field, self::ROLE_BOOL_FIELDS, true)) {
                    if (!in_array($value, ['0', '1', 'true', 'false'], true)) {
                        throw new \InvalidArgumentException("Das Feld {$field} erwartet einen boolschen Wert.");
                    }
                    $data['roles'][$roleKey][$field] = in_array($value, ['1', 'true'], true);
                } else {
                    $data['roles'][$roleKey][$field] = $value;
                }
            }
        } catch (\InvalidArgumentException $e) {
            return ['success' => false, 'errors' => [$this->t($e->getMessage())]];
        }
        $result = $this->saveOrganizationDefinition($data);
        if (!$result['success']) {
            return ['success' => false, 'errors' => $result['errors']];
        }
        $returnedKey = $field === 'roleKey' ? trim($value) : $roleKey;
        return ['success' => true, 'errors' => [], 'roleKey' => $returnedKey, 'definition' => $result['definition']->toArray()];
    }

    /**
     * Sortierreihenfolge per Drag'n'Drop: Die übergebene Schlüsselliste bekommt
     * sortOrder 10, 20, 30, ... — alle übrigen Rollen behalten ihre Reihenfolge.
     * @param array<string,mixed> $data
     * @param list<string> $order
     * @return array<string,mixed>
     */
    private function applyOrder(array $data, array $order): array {
        $roles = $data['roles'];
        $seen = [];
        foreach ($order as $key) {
            $key = (string)$key;
            if (!isset($roles[$key])) {
                throw new \InvalidArgumentException("Die Rolle {$key} existiert nicht.");
            }
            if (isset($seen[$key])) {
                throw new \InvalidArgumentException("Die Rolle {$key} ist in der Reihenfolge mehrfach enthalten.");
            }
            $seen[$key] = true;
        }
        // Geordnete Schlüssel vorne (10, 20, ...), alle übrigen in bisheriger Reihenfolge hinten,
        // damit keine sortOrder-Kollisionen entstehen.
        $rest = array_filter(array_keys($roles), static fn($key) => !isset($seen[$key]));
        usort($rest, static fn($a, $b) => [(int)($roles[$a]['sortOrder'] ?? 0), (string)($roles[$a]['label'] ?? '')] <=> [(int)($roles[$b]['sortOrder'] ?? 0), (string)($roles[$b]['label'] ?? '')]);
        $position = 0;
        foreach ([...array_map('strval', $order), ...$rest] as $key) {
            $position += 10;
            $data['roles'][$key]['sortOrder'] = $position;
        }
        return $data;
    }

    /**
     * Validiert einen Kalenderkontext vor dem Speichern.
     * 
     * @param array $data Die zu validierenden Daten
     * @return array{valid:bool, context:CalendarContext|null, errors:array}
     */
    public function validateCalendarContext(array $data): array {
        $errors = [];
        
        try {
            $context = CalendarContext::get($data);
            return ['valid' => true, 'context' => $context, 'errors' => []];
        } catch (\InvalidArgumentException $e) {
            $errors[] = $this->t($e->getMessage());
            return ['valid' => false, 'context' => null, 'errors' => $errors];
        } catch (\Throwable $e) {
            $errors[] = $this->t('Ungültiger Kalenderkontext: ') . $this->t($e->getMessage());
            return ['valid' => false, 'context' => null, 'errors' => $errors];
        }
    }

    /**
     * Speichert einen neuen Kalenderkontext.
     * 
     * @param array $data Die zu speichernden Daten
     * @return array{success:bool, context:CalendarContext|null, errors:array}
     */
    public function saveCalendarContext(array $data): array {
        $validation = $this->validateCalendarContext($data);
        
        if (!$validation['valid']) {
            return ['success' => false, 'context' => null, 'errors' => $validation['errors']];
        }
        
        try {
            $context = $this->calendarSettings->save($data);
            return ['success' => true, 'context' => $context, 'errors' => []];
        } catch (\Throwable $e) {
            return ['success' => false, 'context' => null, 'errors' => [$this->t('Speichern fehlgeschlagen: ') . $this->t($e->getMessage())]];
        }
    }

    /**
     * Gibt einen Überblick über den aktuellen Konfigurationsstatus zurück.
     * 
     * @return array{organization:array, calendar:array, authorization:array, valid:bool}
     */
    public function getConfigurationStatus(): array {
        $orgState = $this->organizationSettings->state();
        $calendarContext = $this->calendarSettings->context();
        $authValid = $this->authorizationSettings->isValid();
        
        return [
            'organization' => [
                'valid' => $orgState['valid'],
                'persisted' => $orgState['persisted'],
                'definition' => $orgState['definition']->toArray(),
            ],
            'calendar' => [
                'countryCode' => $calendarContext->countryCode(),
                'subdivisionCode' => $calendarContext->subdivisionCode(),
                'timezone' => $calendarContext->toArray()['timezone'],
            ],
            'authorization' => [
                'valid' => $authValid,
                'calendarPeerEditing' => $this->authorizationSettings->calendarPeerEditing(),
                'vacationPeerEditing' => $this->authorizationSettings->vacationPeerEditing(),
                'vacationPeerApproval' => $this->authorizationSettings->vacationPeerApproval(),
            ],
            'valid' => $orgState['valid'] && $authValid,
        ];
    }
}
