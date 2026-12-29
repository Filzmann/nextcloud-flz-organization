<?php

declare(strict_types=1);

namespace OCA\FlzOrganization\PublicApi\V1;

use InvalidArgumentException;
use OCP\EventDispatcher\Event;

/**
 * Zweck: Fragt aktivierte Fachapps synchron, welche Organisations-Rollenschlüssel
 * ihre App-Logik persistiert verwendet (z. B. in AppConfig abgelegte Rechtezuordnungen).
 * Zusammenspiel: flz_organization dispatcht das Event beim Admin-Rendering und vor
 * Rollenschlüssel-Änderungen; Provider melden nur tatsächlich gespeicherte Schlüssel.
 * Vertrag: Ohne Listener bleibt die Abfrage leer (fail-closed). Gemeldete Schlüssel
 * sperren die Bearbeitung des Rollenschlüssels in flz_organization — die Meldung
 * erweitert niemals Rechte, sondern schränkt nur ein.
 */
final class OrganizationRoleUsageQueryEvent extends Event {
    public const CONTRACT_VERSION = '1.0';

    /** @var array<string,array<string,true>> roleKey => provider app IDs */
    private array $usedBy = [];

    public function contractVersion(): string { return self::CONTRACT_VERSION; }

    /** @param list<string> $roleKeys */
    public function provideUsedRoleKeys(string $providerAppId, array $roleKeys): void {
        $providerAppId = trim($providerAppId);
        if ($providerAppId === '') {
            throw new InvalidArgumentException('Provider-App-ID darf nicht leer sein.');
        }
        foreach (array_values(array_unique(array_filter(array_map('strval', $roleKeys)))) as $roleKey) {
            if ($roleKey === '') continue;
            $this->usedBy[$roleKey][$providerAppId] = true;
        }
    }

    /** @return array<string,list<string>> roleKey => sortierte Liste der Provider-App-IDs */
    public function usedRoleKeys(): array {
        $result = [];
        foreach ($this->usedBy as $roleKey => $providers) {
            $list = array_keys($providers);
            sort($list, SORT_STRING);
            $result[$roleKey] = $list;
        }
        ksort($result, SORT_STRING);
        return $result;
    }

    public function isUsed(string $roleKey): bool {
        return isset($this->usedBy[$roleKey]);
    }

    /** @return list<string> */
    public function usedBy(string $roleKey): array {
        return $this->usedRoleKeys()[$roleKey] ?? [];
    }
}
