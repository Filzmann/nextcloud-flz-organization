<?php

declare(strict_types=1);

namespace OCA\FlzOrganization\Service;

use OCA\FlzOrganization\AppInfo\Application;
use OCA\FlzOrganization\Vendor\Filzmann\Shared\Event\DemoContentStateChangedEvent;
use OCP\AppFramework\Http;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IUser;
use OCP\IUserSession;
use OCP\EventDispatcher\IEventDispatcher;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Zentrale kollektive Demo-Content-Steuerung (DC-01, Korrektur Simon 19.12.2026: Adminbereich
 * von flz_organization, nicht flz_data_protection).
 *
 * Vertrag: Jede Aktion prüft serverseitig ERNEUT, dass der schaltende User Mitglied der
 * nativen Gruppe 'Datenschutzbeauftragte' ist — deny by default, fail-closed auch bei
 * Backend-Fehlern (jede Gruppenprüfung ist gegen Throwable abgesichert). Die Umschaltung
 * erfolgt AUSSCHLIESSLICH über IEventDispatcher->dispatchTyped(new DemoContentStateChangedEvent($active));
 * dieses App verändert niemals Tabellen/AppConfig/Dateien fremder Fachapps direkt (ADR 0002).
 * Der eigene Schalterstand liegt im app-eigenen AppConfig-Key SYSTEMWIDE_ACTIVE_KEY; jeder
 * erfolgreiche Vorgang erzeugt einen Audit-Eintrag (actor, timestamp, Zielzustand) über das
 * native LoggerInterface mit strukturiertem Kontext — ohne DB-Migration.
 */
final class DemoContentToggleService {
    /** Native Nextcloud-Gruppe, die den Demo-Content aller Apps gesammelt schalten darf. */
    public const DPO_GROUP = 'Datenschutzbeauftragte';

    /** App-eigener AppConfig-Key für den systemweiten Demo-Content-Schalterstand. */
    public const SYSTEMWIDE_ACTIVE_KEY = 'demo_content_systemwide_active';

    public function __construct(
        private IUserSession $userSession,
        private IGroupManager $groupManager,
        private IEventDispatcher $eventDispatcher,
        private IAppConfig $appConfig,
        private LoggerInterface $logger,
        private ITimeFactory $timeFactory,
        private ?IL10N $l10n = null,
    ) {}

    /** Lokalisierung fachlicher Texte; im Test ohne IL10N identity. */
    private function t(string $text): string
    {
        return $this->l10n?->t($text) ?? $text;
    }

    private function timestamp(): string
    {
        return date('c', $this->timeFactory->getTime());
    }

    /**
     * Prüft die Mitgliedschaft in der nativen Gruppe 'Datenschutzbeauftragte'.
     * Fail-closed: fehlende Gruppe, fehlender User oder Backend-Fehler liefern false.
     */
    public function isPrivacyOfficer(?IUser $user): bool
    {
        if ($user === null) {
            return false;
        }
        try {
            $group = $this->groupManager->get(self::DPO_GROUP);
            if ($group === null) {
                return false;
            }
            return $group->inGroup($user);
        } catch (Throwable) {
            return false;
        }
    }

    /** Prüft den aktuell eingeloggten User gegen die DPO-Gruppe (deny by default). */
    public function isCurrentUserPrivacyOfficer(): bool
    {
        return $this->isPrivacyOfficer($this->userSession->getUser());
    }

    /** Aktueller systemweiter Schalterstand (app-eigener AppConfig-Key, Default inaktiv). */
    public function isActive(): bool
    {
        try {
            return $this->appConfig->getValueBool(Application::APP_ID, self::SYSTEMWIDE_ACTIVE_KEY, false);
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Schaltet den Demo-Content systemweit um. Autorisierung: nur Mitglieder der Gruppe
     * 'Datenschutzbeauftragte' (serverseitig bei jeder Aktion erneut geprüft).
     *
     * @return array{status:int, active:bool, error:?string}
     */
    public function setActive(bool $active): array
    {
        $user = $this->userSession->getUser();
        $actor = $user?->getUID();

        if (!$this->isPrivacyOfficer($user)) {
            $this->logger->warning(
                'Demo-Content-Umschaltung verweigert: Der schaltende User ist nicht Mitglied der Gruppe Datenschutzbeauftragte.',
                [
                    'app' => Application::APP_ID,
                    'actor' => $actor,
                    'requestedActive' => $active,
                    'timestamp' => $this->timestamp(),
                ],
            );
            return [
                'status' => Http::STATUS_FORBIDDEN,
                'active' => $this->isActive(),
                'error' => $this->t('Keine Berechtigung: Nur Mitglieder der Gruppe „Datenschutzbeauftragte“ dürfen den Demo-Content systemweit umschalten.'),
            ];
        }

        try {
            $this->eventDispatcher->dispatchTyped(new DemoContentStateChangedEvent($active));
        } catch (Throwable $error) {
            $this->logger->error(
                'DemoContentStateChangedEvent konnte nicht versendet werden; der systemweite Zustand bleibt unverändert.',
                [
                    'app' => Application::APP_ID,
                    'actor' => $actor,
                    'requestedActive' => $active,
                    'timestamp' => $this->timestamp(),
                    'exception' => $error,
                ],
            );
            return [
                'status' => Http::STATUS_INTERNAL_SERVER_ERROR,
                'active' => $this->isActive(),
                'error' => $this->t('Der Demo-Content konnte nicht umgeschaltet werden.'),
            ];
        }

        try {
            $this->appConfig->setValueBool(Application::APP_ID, self::SYSTEMWIDE_ACTIVE_KEY, $active);
        } catch (Throwable $error) {
            $this->logger->error(
                'Der systemweite Demo-Content-Status konnte nicht persistiert werden.',
                [
                    'app' => Application::APP_ID,
                    'actor' => $actor,
                    'requestedActive' => $active,
                    'timestamp' => $this->timestamp(),
                    'exception' => $error,
                ],
            );
            return [
                'status' => Http::STATUS_INTERNAL_SERVER_ERROR,
                'active' => $this->isActive(),
                'error' => $this->t('Der Demo-Content konnte nicht umgeschaltet werden.'),
            ];
        }

        // Audit-Eintrag: actor, Zeitpunkt, Zielzustand — strukturierter Kontext, kein Freitext-PII.
        $this->logger->info(
            'Demo-Content systemweit umgeschaltet.',
            [
                'app' => Application::APP_ID,
                'actor' => $actor,
                'active' => $active,
                'timestamp' => $this->timestamp(),
                'event' => DemoContentStateChangedEvent::class,
            ],
        );

        return ['status' => Http::STATUS_OK, 'active' => $active, 'error' => null];
    }
}
