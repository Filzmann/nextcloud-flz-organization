<?php

declare(strict_types=1);

namespace OCA\FlzOrganization\Controller;

use OCA\FlzOrganization\AppInfo\Application;
use OCA\FlzOrganization\Service\DemoContentToggleService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IL10N;
use OCP\IRequest;

/**
 * Zentrale kollektive Demo-Content-Steuerung (DC-01) im Adminbereich von flz_organization.
 *
 * Autorisierung läuft serverseitig bei JEDER Aktion über DemoContentToggleService::canToggle()
 * (DPO-Mitglied ODER — solange die Gruppe 'Datenschutzbeauftragte' fehlt/leer ist — nativer
 * Nextcloud-Admin; deny by default, fail-closed — siehe DemoContentToggleService);
 * die Routen tragen daher bewusst kein admin-Requirement. Schreibend ist nur setState();
 * CSRF-Schutz bleibt aktiv (kein NoCSRFRequired). Die Umschaltung erfolgt ausschließlich
 * über das gemeinsame DemoContentStateChangedEvent.
 */
final class DemoContentAdminController extends Controller
{
    public function __construct(
        IRequest $request,
        private DemoContentToggleService $toggleService,
        private ?IL10N $l10n = null,
    )
    {
        parent::__construct(Application::APP_ID, $request);
    }

    /** Lokalisierung fachlicher Texte; im Test ohne IL10N identity. */
    private function t(string $text): string
    {
        return $this->l10n?->t($text) ?? $text;
    }

    /**
     * Liefert den aktuellen systemweiten Demo-Content-Status (nur für umschaltberechtigte
     * User: DPO-Mitglieder ODER Admin, solange kein DPO existiert).
     */
    public function state(): JSONResponse
    {
        if (!$this->toggleService->canCurrentUserToggle()) {
            return new JSONResponse(['error' => $this->t('Keine Berechtigung.')], Http::STATUS_FORBIDDEN);
        }
        return new JSONResponse([
            'active' => $this->toggleService->isActive(),
            'group' => DemoContentToggleService::DPO_GROUP,
        ]);
    }

    /**
     * Schaltet den Demo-Content systemweit um. Nur echte Booleans sind zulässig;
     * manipulierte Werte werden mit 400 abgelehnt, bevor irgendein Zustand geändert wird.
     */
    public function setState(mixed $active = null): JSONResponse
    {
        if (!is_bool($active)) {
            return new JSONResponse(
                ['error' => $this->t('Der Zielzustand muss ein Boolean sein (true oder false).')],
                Http::STATUS_BAD_REQUEST,
            );
        }
        $result = $this->toggleService->setActive($active);
        if ($result['status'] === Http::STATUS_OK) {
            return new JSONResponse(['active' => $result['active'], 'group' => DemoContentToggleService::DPO_GROUP]);
        }
        return new JSONResponse(
            ['error' => $result['error'] ?? $this->t('Der Demo-Content konnte nicht umgeschaltet werden.'), 'active' => $result['active']],
            $result['status'],
        );
    }
}
