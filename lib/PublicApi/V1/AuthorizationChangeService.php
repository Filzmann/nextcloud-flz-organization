<?php

declare(strict_types=1);

namespace OCA\FlzOrganization\PublicApi\V1;

use InvalidArgumentException;
use OCA\FlzOrganization\Organization\AuthorizationSettingsService;
use OCA\FlzOrganization\Organization\OrganizationSettingsService;
use OCP\IGroupManager;
use OCP\IL10N;

/**
 * Kanonische Schreib-Schnittstelle für Autorisierungsumfänge (V1, additiv).
 *
 * Die Berechtigungsmatrix reicht Detail-Rechte hierher durch; die einzige
 * Ablage bleibt AuthorizationSettingsService (AppConfig authorization_settings).
 * Erlaubt sind ausschließlich Gruppen, die einer peer-fähigen Rolle des
 * aktuellen Organigramms zugeordnet sind; unbekannte Scopes, unbekannte
 * Gruppen und ungültige Organisationen werden kontrolliert abgelehnt.
 */
final class AuthorizationChangeService {
    private const SCOPE_SETTINGS = [
        OrganizationAuthorizationService::SCOPE_CALENDAR_EDIT => 'calendarPeerEditing',
        OrganizationAuthorizationService::SCOPE_VACATION_EDIT => 'vacationPeerEditing',
        OrganizationAuthorizationService::SCOPE_VACATION_APPROVE => 'vacationPeerApproval',
        OrganizationAuthorizationService::SCOPE_PLANER_TEAM_READ => 'planerTeamRead',
        OrganizationAuthorizationService::SCOPE_PLANER_TEAM_MANAGE_OWN => 'planerTeamManageOwn',
        OrganizationAuthorizationService::SCOPE_PLANER_TEAM_MANAGE_TEAM => 'planerTeamManageTeam',
        OrganizationAuthorizationService::SCOPE_SUITE_MENU => 'suiteMenuVisibility',
        OrganizationAuthorizationService::SCOPE_SUITE_PREVIEW => 'suitePreviewVisibility',
    ];

    public function __construct(
        private OrganizationSettingsService $organization,
        private AuthorizationSettingsService $settings,
        private IGroupManager $groups,
        private ?IL10N $l10n = null,
    ) {}

    /**
     * @return array{before: string, after: string} JSON der Peer-Gruppen des Scopes vor/nach der Änderung
     */
    public function grantPeerGroup(string $scope, string $groupId): array {
        return $this->change($scope, $groupId, true);
    }

    /**
     * @return array{before: string, after: string} JSON der Peer-Gruppen des Scopes vor/nach der Änderung
     */
    public function revokePeerGroup(string $scope, string $groupId): array {
        return $this->change($scope, $groupId, false);
    }

    /**
     * @return array{before: string, after: string}
     */
    private function change(string $scope, string $groupId, bool $enabled): array {
        $settingsKey = self::SCOPE_SETTINGS[$scope] ?? null;
        if ($settingsKey === null) {
            throw new InvalidArgumentException($this->t('Unbekannter Autorisierungsumfang der Organisation.'));
        }
        if ($groupId === '' || !$this->groups->groupExists($groupId)) {
            throw new InvalidArgumentException($this->t('Die Gruppe existiert nicht in Nextcloud.'));
        }
        $state = $this->organization->state();
        if (!$state['valid'] || !$this->settings->isValid()) {
            throw new InvalidArgumentException($this->t('Die Organisation ist nicht gültig konfiguriert; Änderungen sind gesperrt.'));
        }
        $roleKey = $this->peerRoleKeyForGroup($state['definition'], $groupId);
        if ($roleKey === null) {
            throw new InvalidArgumentException($this->t('Die Gruppe ist keiner peer-fähigen Rolle des Organigramms zugeordnet.'));
        }

        $authorization = new OrganizationAuthorizationService($this->organization, $this->settings);
        $before = json_encode($authorization->peerGroups($scope), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        $values = $this->settings->roleValuesForWrite($settingsKey);
        $values[$groupId] = $enabled;
        $this->save($settingsKey, $values);

        $after = json_encode($authorization->peerGroups($scope), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        return ['before' => $before, 'after' => $after];
    }

    /** @param array<string,mixed> $definition */
    private function peerRoleKeyForGroup(array $definition, string $groupId): ?string {
        foreach (($definition['roles'] ?? []) as $roleKey => $role) {
            if (($role['groupId'] ?? null) === $groupId && ($role['peerEnabled'] ?? false) === true) {
                return (string)$roleKey;
            }
        }
        return null;
    }

    /** @param array<string,bool> $values */
    private function save(string $settingsKey, array $values): void {
        match ($settingsKey) {
            'calendarPeerEditing' => $this->settings->saveCalendarPeerEditing($values),
            'vacationPeerEditing' => $this->settings->saveVacationPeerEditing($values),
            'vacationPeerApproval' => $this->settings->saveVacationPeerApproval($values),
            'planerTeamRead' => $this->settings->savePlanerTeamRead($values),
            'planerTeamManageOwn' => $this->settings->savePlanerTeamManageOwn($values),
            'planerTeamManageTeam' => $this->settings->savePlanerTeamManageTeam($values),
            'suiteMenuVisibility' => $this->settings->saveSuiteMenuVisibility($values),
            'suitePreviewVisibility' => $this->settings->saveSuitePreviewVisibility($values),
            default => throw new InvalidArgumentException($this->t('Unbekannter Autorisierungsumfang der Organisation.')),
        };
    }

    private function t(string $text): string {
        return $this->l10n?->t($text) ?? $text;
    }
}
