<?php

declare(strict_types=1);

namespace OCA\FlzOrganization\Controller;

use OCA\FlzOrganization\Service\DemoContentToggleService;
use OCA\FlzOrganization\Service\OrganizationAdminService;
use OCA\FlzOrganization\Service\OrganizationDemoPackService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IGroupManager;
use OCP\IRequest;

/**
 * Controller für die Admin-Oberfläche der flz_organization App.
 * 
 * Bietet CSRF-geschützte Endpunkte für die Konfiguration von:
 * - Organisationsdefinitionen (Rollen, Bereiche, Identitätsgruppen)
 * - Kalenderkontext (Land, Region, Zeitzone)
 * - Lesestatus der Autorisierungseinstellungen
 */
class AdminController extends Controller
{
    public function __construct(
        IRequest $request,
        private OrganizationAdminService $adminService,
        private IGroupManager $groupManager,
        private DemoContentToggleService $demoContentToggle,
        private OrganizationDemoPackService $demoPack,
    )
    {
        parent::__construct('flz_organization', $request);
    }

    /**
     * Alle Nextcloud-Gruppen als Combobox-Optionen; konfigurierte, aber nicht mehr
     * existierende Gruppen bleiben als deaktivierte Option sichtbar.
     * @param array<string,mixed> $definition
     * @return list<array{groupId:string,label:string,exists:bool}>
     */
    private function groupOptions(array $definition): array
    {
        $options = [];
        foreach ($this->groupManager->search('', 500, 0) as $group) {
            $gid = (string)$group->getGID();
            $options[$gid] = ['groupId' => $gid, 'label' => $gid, 'exists' => true];
        }
        ksort($options);
        foreach (($definition['roles'] ?? []) as $role) {
            $gid = is_array($role) ? (string)($role['groupId'] ?? '') : '';
            if ($gid !== '' && !isset($options[$gid])) {
                $options[$gid] = ['groupId' => $gid, 'label' => $gid, 'exists' => false];
            }
        }
        return array_values($options);
    }

    /**
     * Zeigt die Admin-Übersichtsseite an.
     */
    #[NoCSRFRequired]
    public function index(): TemplateResponse
    {
        $status = $this->adminService->getConfigurationStatus();
        
        return new TemplateResponse(
            'flz_organization',
            'admin/index',
            [
                'status' => $status,
                // Demo-Content (DC-01): UI-Hinweis nur — die Autorisierung erfolgt serverseitig bei jeder Aktion.
                'demoContent' => [
                    'active' => $this->demoContentToggle->isActive(),
                    'canToggle' => $this->demoContentToggle->canCurrentUserToggle(),
                    'group' => DemoContentToggleService::DPO_GROUP,
                    // true, sobald die DPO-Gruppe mindestens ein Mitglied hat (dann gilt: nur DPO).
                    'dpoExists' => $this->demoContentToggle->hasPrivacyOfficer(),
                ],
                'demoPack' => [
                    'active' => $this->demoPack->isActive(),
                ],
            ],
            TemplateResponse::RENDER_AS_GUEST
        );
    }

    /**
     * Zeigt das Formular für die Organisationsdefinition an.
     */
    #[NoCSRFRequired]
    public function organizationForm(): TemplateResponse
    {
        $definition = $this->adminService->getOrganizationDefinition();
        
        return new TemplateResponse(
            'flz_organization',
            'admin/organization-form',
            [
                'definition' => $definition->toArray(),
                'groupOptions' => $this->groupOptions($definition->toArray()),
            ],
            TemplateResponse::RENDER_AS_GUEST
        );
    }

    /**
     * Speichert die Organisationsdefinition.
     */
    public function saveOrganization(array $data): TemplateResponse
    {
        $result = $this->adminService->saveOrganizationDefinition($data);
        
        if (!$result['success'])
        {
            return new TemplateResponse(
                'flz_organization',
                'admin/organization-form',
                [
                    'definition' => $data,
                    'errors' => $result['errors'],
                    'groupOptions' => $this->groupOptions(is_array($data) ? $data : []),
                ],
                TemplateResponse::RENDER_AS_GUEST
            );
        }
        
        return new TemplateResponse(
            'flz_organization',
            'admin/organization-form',
            [
                'definition' => $result['definition']->toArray(),
                'saved' => true,
                'groupOptions' => $this->groupOptions($result['definition']->toArray()),
            ],
            TemplateResponse::RENDER_AS_GUEST
        );
    }

    /**
     * Zeigt das Formular für den Kalenderkontext an.
     */
    #[NoCSRFRequired]
    public function calendarForm(): TemplateResponse
    {
        $context = $this->adminService->getCalendarContext();
        
        return new TemplateResponse(
            'flz_organization',
            'admin/calendar-form',
            [
                'context' => $context->toArray(),
            ],
            TemplateResponse::RENDER_AS_GUEST
        );
    }

    /**
     * Speichert den Kalenderkontext.
     */
    public function saveCalendar(array $data): TemplateResponse
    {
        $result = $this->adminService->saveCalendarContext($data);
        
        if (!$result['success'])
        {
            return new TemplateResponse(
                'flz_organization',
                'admin/calendar-form',
                [
                    'context' => $data,
                    'errors' => $result['errors'],
                ],
                TemplateResponse::RENDER_AS_GUEST
            );
        }
        
        return new TemplateResponse(
            'flz_organization',
            'admin/calendar-form',
            [
                'context' => $result['context']->toArray(),
                'saved' => true,
            ],
            TemplateResponse::RENDER_AS_GUEST
        );
    }
}
