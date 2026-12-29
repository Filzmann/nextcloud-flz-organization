<?php

declare(strict_types=1);

namespace OCA\FlzOrganization\Controller;

use OCA\FlzOrganization\Service\DemoContentToggleService;
use OCA\FlzOrganization\Service\OrganizationAdminService;
use OCA\FlzOrganization\Service\OrganizationDemoPackService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\RedirectResponse;
use OCP\App\IAppManager;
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
        private IAppManager $appManager,
    )
    {
        parent::__construct('flz_organization', $request);
    }

    /**
     * App-Version aus info.xml (kanonisch über IAppManager). Die Templates hängen sie
     * als ?v= an die Asset-URLs: NC 35 liefert App-Assets ohne Versions-Query mit
     * cache-control: max-age=15778463 (~6 Monate) — ohne ?v= würde der Browser-Cache
     * trotz Code-Änderung und Versions-Bump weiterhin die alte JS/CSS ausliefern.
     */
    private function assetVersion(): string
    {
        return $this->appManager->getAppVersion('flz_organization');
    }

    /**
     * Versionierte Asset-URL (?v=<App-Version>) für das assets-Partial.
     */
    private function assetUrl(): \Closure
    {
        $query = '?v=' . rawurlencode($this->assetVersion());
        return fn (string $file): string => $this->url->linkTo('flz_organization', $file) . $query;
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
            'saveRoleField' => $this->url->linkToRoute('flz_organization.admin.saveRoleField'),
            'saveStructure' => $this->url->linkToRoute('flz_organization.admin.saveStructure'),
            'addRole' => $this->url->linkToRoute('flz_organization.admin.addRole'),
            'deleteRole' => $this->url->linkToRoute('flz_organization.admin.deleteRole'),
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
            $displayName = $group->getDisplayName();
            $options[$gid] = ['groupId' => $gid, 'label' => $displayName !== '' ? $displayName : $gid, 'exists' => true];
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
     * Anzeigenamen (GID => displayName) aller Nextcloud-Gruppen plus der konfigurierten,
     * aber fehlenden Gruppen (Fallback: GID). Zum Vorbefüllen des Umbenennen-Felds.
     * @param array<string,mixed> $definition
     * @return array<string,string>
     */
    private function groupDisplayNames(array $definition): array
    {
        $names = [];
        foreach ($this->groupManager->search('', 500, 0) as $group) {
            $gid = (string)$group->getGID();
            $displayName = $group->getDisplayName();
            $names[$gid] = $displayName !== '' ? $displayName : $gid;
        }
        foreach (($definition['roles'] ?? []) as $role) {
            $gid = is_array($role) ? (string)($role['groupId'] ?? '') : '';
            if ($gid !== '' && !isset($names[$gid])) {
                $names[$gid] = $gid;
            }
        }
        ksort($names);
        return $names;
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
                'assetVersion' => $this->assetVersion(),
                'assetUrl' => $this->assetUrl(),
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
     * Sortiert die Rollen nach sortOrder (stabil über den Rollenschlüssel), damit die
     * per Drag'n'Drop veränderte Reihenfolge in der Admin-Tabelle sichtbar bleibt.
     * @param array<string,mixed> $definition
     * @return array<string,mixed>
     */
    private function sortedDefinition(array $definition): array
    {
        if (isset($definition['roles']) && is_array($definition['roles'])) {
            $roles = $definition['roles'];
            uasort($roles, static function (mixed $a, mixed $b): int {
                $a = is_array($a) ? $a : [];
                $b = is_array($b) ? $b : [];
                return [(int)($a['sortOrder'] ?? 0), (string)($a['label'] ?? '')] <=> [(int)($b['sortOrder'] ?? 0), (string)($b['label'] ?? '')];
            });
            $definition['roles'] = $roles;
        }
        return $definition;
    }

    /**
     * Das Formular editiert nur Rollen und Grundeinstellungen; die übrigen Sektionen
     * (areas, identityGroups, hierarchy, organizationTeams, diagramOrder, diagramPositions, version)
     * werden serverseitig aus der persistierten Definition übernommen, damit ein
     * Form-Submit sie nicht stilllegt.
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    /**
     * Daten für den Organigramm-Editor (Rollen, Bereiche, Hierarchie,
     * Diagrammreihenfolge, Teams) als JSON-Insel im Template.
     */
    private function organigramData(array $definition): array
    {
        return [
            'roles' => $definition['roles'] ?? [],
            'areas' => $definition['areas'] ?? [],
            'hierarchy' => $definition['hierarchy'] ?? [],
            'diagramOrder' => $definition['diagramOrder'] ?? [],
            'diagramPositions' => $definition['diagramPositions'] ?? [],
            'organizationTeams' => $definition['organizationTeams'] ?? [],
            // Besetzung der Leitungsebene (staffBlock-Rollen) inkl. Mehrfachbesetzung
            'leadership' => $this->adminService->leadershipOccupants(),
            // Für das Rollen-Overlay in den Organigramm-Karten:
            'groupOptions' => $this->groupOptions($definition),
            'groupDisplayNames' => $this->groupDisplayNames($definition),
            'usedRoleKeys' => $this->adminService->usedRoleKeys(),
            'urls' => [
                'saveRoleField' => $this->url->linkToRoute('flz_organization.admin.saveRoleField'),
                'addRole' => $this->url->linkToRoute('flz_organization.admin.addRole'),
                'deleteRole' => $this->url->linkToRoute('flz_organization.admin.deleteRole'),
            ],
        ];
    }

    private function mergeUneditedSections(array $data): array
    {
        $current = $this->adminService->getOrganizationDefinition()->toArray();
        foreach (['version', 'roles', 'areas', 'identityGroups', 'hierarchy', 'organizationTeams', 'diagramOrder', 'diagramPositions'] as $section) {
            if (!array_key_exists($section, $data) && array_key_exists($section, $current)) {
                $data[$section] = $current[$section];
            }
        }
        return $data;
    }

    /**
     * Zeigt das Formular für die Organisationsdefinition an.
     */
    #[NoCSRFRequired]
    public function organizationForm(): TemplateResponse
    {
        $definition = $this->adminService->getOrganizationDefinition()->toArray();
        $sorted = $this->sortedDefinition($definition);

        return new TemplateResponse(
            'flz_organization',
            'admin/organization-form',
            [
                'urls' => $this->adminUrls(),
                'assetVersion' => $this->assetVersion(),
                'assetUrl' => $this->assetUrl(),
                'definition' => $sorted,
                'saved' => !empty($this->request->getParam('saved')),
                'groupOptions' => $this->groupOptions($definition),
                'groupDisplayNames' => $this->groupDisplayNames($definition),
                'usedRoleKeys' => $this->adminService->usedRoleKeys(),
                'organigram' => $this->organigramData($sorted),
            ],
            TemplateResponse::RENDER_AS_USER
        );
    }

    /**
     * Speichert die Organisationsdefinition.
     *
     * Nach erfolgreichem Speichern wird per Redirect auf die normale Org-Seite
     * (GET) zurückgeleitet: Ein Reload der Seite — z. B. nach dem Schließen des
     * Rollen-Overlays — ist dann ein GET und löst kein erneutes Speichern aus.
     */
    public function saveOrganization(array $data): TemplateResponse|RedirectResponse
    {
        $data = $this->mergeUneditedSections($data);
        $result = $this->adminService->saveOrganizationDefinition($data);
        
        if (!$result['success'])
        {
            return new TemplateResponse(
                'flz_organization',
                'admin/organization-form',
                [
                    'urls' => $this->adminUrls(),
                'assetVersion' => $this->assetVersion(),
                'assetUrl' => $this->assetUrl(),
                    'definition' => $this->sortedDefinition(is_array($data) ? $data : []),
                    'errors' => $result['errors'],
                    'groupOptions' => $this->groupOptions(is_array($data) ? $data : []),
                    'groupDisplayNames' => $this->groupDisplayNames(is_array($data) ? $data : []),
                    'usedRoleKeys' => $this->adminService->usedRoleKeys(),
                    'organigram' => $this->organigramData($this->sortedDefinition(is_array($data) ? $data : [])),
                ],
                TemplateResponse::RENDER_AS_USER
            );
        }

        $definition = $result['definition']->toArray();

        return new RedirectResponse(
            $this->url->linkToRoute('flz_organization.admin.organizationForm') . '?saved=1'
        );
    }

    /**
     * Autosave einzelner Rollenfelder (Fokus-out) bzw. der Sortierreihenfolge
     * nach Drag'n'Drop. JSON-Antwort; serverseitige Admin-Prüfung über das
     * Routen-Requirement, CSRF aktiv, Feld-Whitelist im Service.
     */
    public function saveRoleField(string $roleKey = '', string $field = '', string $value = '', array $order = []): JSONResponse
    {
        $result = $this->adminService->updateRoleField($roleKey, $field, $value, $order);
        if (!$result['success']) {
            return new JSONResponse(['success' => false, 'errors' => $result['errors']], Http::STATUS_BAD_REQUEST);
        }
        return new JSONResponse([
            'success' => true,
            'roleKey' => $result['roleKey'] ?? $roleKey,
        ]);
    }

    /**
     * Legt eine neue Rolle an (POST, admin=true, CSRF). Die Nextcloud-Gruppe
     * wird bei "new:"-Vorschlag erst beim Speichern angelegt.
     */
    /**
     * Autosave der Struktur-Sektionen (Hierarchie-Kanten, Diagrammreihenfolge,
     * Bereiche, Teams) aus dem Organigramm-Editor. JSON-Antwort; serverseitige
     * Admin-Prüfung über das Routen-Requirement, CSRF aktiv, Vollvalidierung
     * (Zyklus, Referenzen, Pflichtrollen) serverseitig im Service.
     */
    public function saveStructure(array $hierarchy = [], array $diagramOrder = [], array $areas = [], array $teams = [], array $roleOrder = [], array $diagramPositions = []): JSONResponse
    {
        $result = $this->adminService->updateStructure($hierarchy, $diagramOrder, $areas, $teams, $roleOrder, $diagramPositions);
        if (!$result['success']) {
            return new JSONResponse(['success' => false, 'errors' => $result['errors']], Http::STATUS_BAD_REQUEST);
        }
        return new JSONResponse(['success' => true]);
    }

    public function addRole(string $roleKey = '', string $label = '', string $shortLabel = '', string $groupId = ''): JSONResponse
    {
        $result = $this->adminService->addRole($roleKey, $label, $shortLabel, $groupId);
        if (!$result['success']) {
            return new JSONResponse(['success' => false, 'errors' => $result['errors']], Http::STATUS_BAD_REQUEST);
        }
        return new JSONResponse([
            'success' => true,
            'roleKey' => $result['roleKey'],
        ]);
    }

    /**
     * Löscht eine Rolle aus der Definition (POST, admin=true, CSRF). Die
     * zugeordnete Nextcloud-Gruppe bleibt dabei unverändert.
     */
    public function deleteRole(string $roleKey = ''): JSONResponse
    {
        $result = $this->adminService->deleteRole($roleKey);
        if (!$result['success']) {
            return new JSONResponse(['success' => false, 'errors' => $result['errors']], Http::STATUS_BAD_REQUEST);
        }
        return new JSONResponse(['success' => true]);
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
                'assetVersion' => $this->assetVersion(),
                'assetUrl' => $this->assetUrl(),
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
                'assetVersion' => $this->assetVersion(),
                'assetUrl' => $this->assetUrl(),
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
                'assetVersion' => $this->assetVersion(),
                'assetUrl' => $this->assetUrl(),
                'context' => $result['context']->toArray(),
                'saved' => true,
            ],
            TemplateResponse::RENDER_AS_USER
        );
    }
}
