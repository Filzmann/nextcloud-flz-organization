<?php

declare(strict_types=1);

// Test: Beim Erststart (nicht persistierte Definition) sollen vorhandene
// passende BR-Rollen-Gruppen (z. B. „Betriebsrat*“) als Identitätsgruppen-Defaults
// erkannt werden, statt Duplikate wie „BR-*“ vorzuschlagen.

namespace OCP {
    if (!interface_exists(IUser::class)) {
        interface IUser {
            public function getUID(): string;
        }
    }
    if (!interface_exists(IGroup::class)) {
        interface IGroup {
            public function getGID(): string;
        }
    }
    if (!interface_exists(IGroupManager::class)) {
        interface IGroupManager {
            /** @return list<IGroup> */
            public function search(string $search = '', ?int $limit = null, ?int $offset = null): array;
            public function groupExists(string $gid): bool;
            /** @return list<string> */
            public function getUserGroupIds(IUser $user): array;
        }
    }
}

namespace {
    use OCA\FlzOrganization\Organization\OrganizationDefinition;
    use OCA\FlzOrganization\Organization\OrganizationSettingsService;
    use OCA\FlzOrganization\Tests\FakeAppConfig;
    use OCA\FlzOrganization\Vendor\Filzmann\Shared\Service\BrRoleGroupDetector;
    use OCP\IGroup;
    use OCP\IGroupManager;

    final class DetectionFakeGroup implements IGroup {
        public function __construct(private string $gid) {}
        public function getGID(): string {
            return $this->gid;
        }
    }

    final class DetectionFakeGroupManager implements IGroupManager {
        /** @param list<string> $groups */
        public function __construct(private array $groups) {}
        public function search(string $search = '', ?int $limit = null, ?int $offset = null): array {
            return array_map(static fn(string $gid): IGroup => new DetectionFakeGroup($gid), $this->groups);
        }
        public function groupExists(string $gid): bool {
            return in_array($gid, $this->groups, true);
        }
        public function getUserGroupIds(\OCP\IUser $user): array {
            return [];
        }
    }

    // Vorhandene „Betriebsrat*“-Gruppen gewinnen vor den „BR-*“-Defaults.
    $config = new FakeAppConfig();
    $detector = new BrRoleGroupDetector(new DetectionFakeGroupManager([
        'Betriebsrat', 'Betriebsrat-Vorsitzende', 'Betriebsrat-Stellvertreter', 'ASN-C',
    ]));
    $service = new OrganizationSettingsService($config, $detector);
    $state = $service->state();
    assertSame(false, $state['persisted'], 'Empty config must stay unpersisted.');
    $identity = $state['definition']->identityGroups();
    assertSame('Betriebsrat', $identity['works_council_member']['groupId'], 'Detected member group must win over the BR-* default.');
    assertSame('Betriebsrat-Vorsitzende', $identity['works_council_chair']['groupId'], 'Detected chair group must win over the BR-* default.');
    assertSame('Betriebsrat-Stellvertreter', $identity['works_council_deputy']['groupId'], 'Detected deputy group must win over the BR-* default.');

    // Ohne vorhandene Treffer bleiben die Default-Namen erhalten.
    $configEmpty = new FakeAppConfig();
    $detectorEmpty = new BrRoleGroupDetector(new DetectionFakeGroupManager(['ASN-C']));
    $serviceEmpty = new OrganizationSettingsService($configEmpty, $detectorEmpty);
    $identityEmpty = $serviceEmpty->state()['definition']->identityGroups();
    assertSame('BR-Mitglieder', $identityEmpty['works_council_member']['groupId'], 'Default member group must stay without detection.');
    assertSame('BR-Vorsitzende', $identityEmpty['works_council_chair']['groupId'], 'Default chair group must stay without detection.');

    // Persistierte Definitionen werden nicht durch Detection überschrieben.
    $configPersisted = new FakeAppConfig();
    $seed = new OrganizationSettingsService($configPersisted);
    $data = OrganizationDefinition::defaults()->toArray();
    $data['identityGroups']['works_council_member']['groupId'] = 'Custom-BR';
    $seed->save($data);
    $servicePersisted = new OrganizationSettingsService($configPersisted, $detector);
    $identityPersisted = $servicePersisted->state()['definition']->identityGroups();
    assertSame('Custom-BR', $identityPersisted['works_council_member']['groupId'], 'Persisted identity groups must not be overridden by detection.');

    echo "IdentityGroupDetection tests passed\n";
}
