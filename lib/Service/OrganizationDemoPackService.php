<?php

declare(strict_types=1);

namespace OCA\FlzOrganization\Service;

use OCA\FlzOrganization\AppInfo\Application;
use OCA\FlzOrganization\Organization\OrganizationDefinition;
use OCA\FlzOrganization\Organization\OrganizationSettingsService;
use OCA\FlzOrganization\Vendor\Filzmann\Shared\DemoContent\DemoContentPackInterface;
use OCA\FlzOrganization\Vendor\Filzmann\Shared\Service\DemoAccountProvisioningService;
use OCP\IAppConfig;

/**
 * Zweck: Eigener Demo-Content von flz_organization gemäß DC-01 — eine synthetische
 * Demo-Organisation (Rollen, Bereiche, Identitätsgruppen, Teams mit Demo-Gruppen)
 * samt weniger synthetischer Konten (flz-demo-organization-*), die über die gemeinsame
 * Suite-Demokonto-Registry (DemoAccountProvisioningService) provisioniert werden und
 * von anderen Apps wiederverwendet werden dürfen.
 *
 * Vertrag: install()/cleanup() wirken AUSSCHLIESSLICH auf app-eigene Daten (eigene
 * AppConfig-Schlüssel) und die in der Suite-Registry diesem Pack zugeordneten Demokonten;
 * eine bereits persistierte Organisationsdefinition wird vor der Installation unter dem
 * eigenen Backup-Key gesichert und beim Cleanup byte-identisch wiederhergestellt (bzw.
 * entfernt, wenn vorher keine existierte). setActive() bildet 1:1 auf den app-eigenen
 * AppConfig-Key 'demo_content_active' ab und berührt niemals fremde App-Daten.
 */
final class OrganizationDemoPackService implements DemoContentPackInterface {
    public const PACK_ID = 'flz_organization-demo';

    private const ACTIVE_KEY = 'demo_content_active';
    private const BACKUP_KEY = 'demo_pack_definition_backup';
    private const BACKUP_NONE = "\0none";
    private const DEMO_GROUP_PREFIX = 'FLZ-Demo-';

    public function __construct(
        private DemoAccountProvisioningService $accounts,
        private OrganizationSettingsService $settings,
        private IAppConfig $config,
    ) {}

    public function packId(): string
    {
        return self::PACK_ID;
    }

    /**
     * Legt die synthetischen Demokonten und die Demo-Organisationsdefinition an.
     * Sichert eine vorhandene Definition zuerst unter dem eigenen Backup-Key.
     *
     * @return array{accounts:array<string,mixed>,roles:list<string>,areas:list<string>,identityGroups:list<string>}
     */
    public function install(): array
    {
        $demo = $this->demoDefinition();

        // Die Demo-Definition trägt bereits die FLZ-Demo-Gruppen-IDs.
        $fixtures = [
            ['uid' => 'flz-demo-organization-gf', 'displayName' => 'Demo Geschäftsführung (GF-AS)', 'groups' => [(string)$demo->roleGroupId('gf_as')]],
            ['uid' => 'flz-demo-organization-bl', 'displayName' => 'Demo Büroleitung (BL, Nordost)', 'groups' => [(string)$demo->roleGroupId('bl'), (string)$demo->areaGroupId('northeast')]],
            ['uid' => 'flz-demo-organization-bo', 'displayName' => 'Demo Büromitarbeiter*in (BO, Nordost)', 'groups' => [(string)$demo->roleGroupId('office'), (string)$demo->areaGroupId('northeast')]],
            ['uid' => 'flz-demo-organization-eb', 'displayName' => 'Demo Einsatzbegleitung (EB, Nordost)', 'groups' => [(string)$demo->roleGroupId('eb'), (string)$demo->areaGroupId('northeast')]],
            ['uid' => 'flz-demo-organization-br', 'displayName' => 'Demo Betriebsratsmitglied', 'groups' => [(string)($demo->identityGroups()['works_council_member']['groupId'] ?? '')]],
        ];

        $accounts = $this->accounts->provision(self::PACK_ID, $fixtures);

        $previous = $this->config->getValueString(Application::APP_ID, OrganizationSettingsService::CONFIG_KEY, '');
        $this->config->setValueString(Application::APP_ID, self::BACKUP_KEY, $previous === '' ? self::BACKUP_NONE : $previous);

        $this->settings->save($demo->toArray());
        $this->setActive(true);

        return [
            'accounts' => $accounts,
            'roles' => array_keys($demo->roles()),
            'areas' => array_keys($demo->areas()),
            'identityGroups' => array_keys($demo->identityGroups()),
        ];
    }

    /**
     * Räumt den Demo-Content vollständig auf: stellt die gesicherte Original-Definition
     * wieder her (bzw. entfernt die Definition, wenn vorher keine existierte), entfernt
     * die registrierten Demokonten/Demo-Gruppen des Packs und deaktiviert das Pack.
     * Idempotent; Fremdkonten und nicht registrierte Gruppen werden niemals angefasst.
     *
     * @return array{deletedUsers:int,deletedGroups:int,keptGroups:list<string>,restoredDefinition:bool}
     */
    public function cleanup(): array
    {
        $backup = $this->config->getValueString(Application::APP_ID, self::BACKUP_KEY, '');
        if ($backup === self::BACKUP_NONE) {
            $this->config->deleteKey(Application::APP_ID, OrganizationSettingsService::CONFIG_KEY);
            $restored = false;
        } elseif ($backup !== '') {
            $this->config->setValueString(Application::APP_ID, OrganizationSettingsService::CONFIG_KEY, $backup);
            $restored = true;
        } else {
            $restored = false;
        }
        $this->config->deleteKey(Application::APP_ID, self::BACKUP_KEY);

        $accounts = $this->accounts->cleanup(self::PACK_ID);
        $this->setActive(false);

        return $accounts + ['restoredDefinition' => $restored];
    }

    public function isActive(): bool
    {
        return $this->config->getValueBool(Application::APP_ID, self::ACTIVE_KEY, false);
    }

    public function setActive(bool $active): void
    {
        $this->config->setValueBool(Application::APP_ID, self::ACTIVE_KEY, $active);
    }

    /**
     * Demo-Definition: die fachlichen Defaults mit auf Demo-Gruppen umbenannten
     * Gruppen-IDs (Rollen, Bereiche, Identitätsgruppen), damit ausschließlich
     * synthetische FLZ-Demo-Gruppen referenziert werden.
     */
    private function demoDefinition(): OrganizationDefinition
    {
        $data = OrganizationDefinition::defaults()->toArray();
        foreach ($data['roles'] as $key => $role) {
            $data['roles'][$key]['groupId'] = self::DEMO_GROUP_PREFIX . $role['groupId'];
        }
        foreach ($data['areas'] as $key => $area) {
            $data['areas'][$key]['groupId'] = self::DEMO_GROUP_PREFIX . $area['groupId'];
        }
        foreach ($data['identityGroups'] as $key => $identityGroup) {
            $data['identityGroups'][$key]['groupId'] = self::DEMO_GROUP_PREFIX . $identityGroup['groupId'];
        }
        return OrganizationDefinition::get($data);
    }
}
