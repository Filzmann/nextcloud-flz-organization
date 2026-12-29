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
use OCP\IURLGenerator;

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
        private IURLGenerator $url,
    )
    {
        parent::__construct('flz_organization', $request);
    }

    /**
     * Interne Admin-URLs kanonisch über IURLGenerator (link_to/link_to_route sind in
     * Templates dieser NC-Version nicht als Funktions-Helper verfügbar bzw. liefern
     * kaputte Pfade — 2026-12-29, Simon).
     * @return array<string,string>
     */
    private function adminUrls(): array
    {
        return [
            'index' => $this->url->linkToRoute('flz_organization.admin.index'),
            'organizationForm' => $this->url->linkToRoute('flz_organization.admin.organizationForm'),
            'saveOrganization' => $this->url->linkToRoute('flz_organization.admin.saveOrganization'),
            'calendarForm' => $this->url->linkToRoute('flz_organization.admin.calendarForm'),
            'saveCalendar' => $this->url->linkToRoute('flz_organization.admin.saveCalendar'),
            'demoContentState' => $this->url->linkToRoute('flz_organization.demo_content_admin.setState'),
            'demoInstall' => $this->url->linkToRoute('flz_organization.demo_admin.install'),
            'demoCleanup' => $this->url->linkToRoute('flz_organization.demo_admin.cleanup'),
        ];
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
                'urls' => $this->adminUrls(),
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
            TemplateResponse::RENDER_AS_USER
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
                'urls' => $this->adminUrls(),
                'definition' => $definition->toArray(),
                'groupOptions' => $this->groupOptions($definition->toArray()),
            ],
            TemplateResponse::RENDER_AS_USER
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
                    'urls' => $this->adminUrls(),
                    'definition' => $data,
                    'errors' => $result['errors'],
                    'groupOptions' => $this->groupOptions(is_array($data) ? $data : []),
                ],
                TemplateResponse::RENDER_AS_USER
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
            TemplateResponse::RENDER_AS_USER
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
                'urls' => $this->adminUrls(),
                'context' => $context->toArray(),
            ],
            TemplateResponse::RENDER_AS_USER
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
                    'urls' => $this->adminUrls(),
                    'context' => $data,
                    'errors' => $result['errors'],
                ],
                TemplateResponse::RENDER_AS_USER
            );
        }
        
        return new TemplateResponse(
            'flz_organization',
            'admin/calendar-form',
            [
                'urls' => $this->adminUrls(),
                'context' => $result['context']->toArray(),
                'saved' => true,
            ],
            TemplateResponse::RENDER_AS_USER
        );
    }
}
