<?php

declare(strict_types=1);

namespace OCA\FlzOrganization\Service;

use OCA\FlzOrganization\Calendar\CalendarContext;
use OCA\FlzOrganization\Calendar\CalendarContextSettingsService;
use OCA\FlzOrganization\Organization\AuthorizationSettingsService;
use OCA\FlzOrganization\Organization\OrganizationDefinition;
use OCA\FlzOrganization\Organization\OrganizationSettingsService;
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
    ) {}

    /** Lokalisierung der fachlichen Fehlertexte; im Test ohne IL10N identity. */
    private function t(string $text): string
    {
        return $this->l10n?->t($text) ?? $text;
    }

    /**
     * Gibt die aktuelle Organisationsdefinition zurück.
     */
    public function getOrganizationDefinition(): OrganizationDefinition {
        return $this->organizationSettings->definition();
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
        $data = $this->resolveNewGroups($data);
        $validation = $this->validateOrganizationDefinition($data);
        
        if (!$validation['valid']) {
            return ['success' => false, 'definition' => null, 'errors' => $validation['errors']];
        }
        
        try {
            $definition = $this->organizationSettings->save($data);
            return ['success' => true, 'definition' => $definition, 'errors' => []];
        } catch (\Throwable $e) {
            return ['success' => false, 'definition' => null, 'errors' => [$this->t('Speichern fehlgeschlagen: ') . $this->t($e->getMessage())]];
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
