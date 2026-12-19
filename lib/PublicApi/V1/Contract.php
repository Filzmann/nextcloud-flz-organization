<?php

declare(strict_types=1);

namespace OCA\FlzOrganization\PublicApi\V1;

/**
 * Öffentlicher V1-Handshake für flz_organization (FR-02).
 * Consumer prüfen zuerst die native App-Aktivierung, dann class_exists(Contract::class),
 * dann Contract::supports(<angeforderte Version>); erst danach lösen sie andere öffentliche
 * Dienste auf. Fehlender, deaktivierter oder inkompatibler Provider ist ein kontrollierter
 * Zustand: fail-closed leere Ergebnisse bzw. UNKNOWN, niemals Rechte, kein Fallback und
 * keine zweite Datenquelle. V1 bleibt additiv; ein Bruch erfordert ein neues Major-Namespace.
 */
final class Contract {
    public const APP_ID = 'flz_organization';
    public const VERSION = '1.0';

    public static function supports(string $requestedVersion): bool {
        return $requestedVersion === self::VERSION;
    }
}

