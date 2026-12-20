<?php

declare(strict_types=1);

// Fachliche Invariante (DC-01): Die occ-Commands flz_organization:demo:seed und
// flz_organization:demo:cleanup lösen install()/cleanup() des eigenen Demo-Packs aus
// und liefern Erfolgs-/Fehlermeldungen ohne interne Details.
// Ebene: Command-Test mit minimalen Symfony-Stubs und echtem Demo-Pack.

namespace Symfony\Component\Console\Input {
    if (!interface_exists(InputInterface::class)) {
        interface InputInterface {}
    }
}

namespace Symfony\Component\Console\Output {
    if (!interface_exists(OutputInterface::class)) {
        interface OutputInterface {
            public function writeln(string|array $messages, int $options = 0): void;
        }
    }
}

namespace Symfony\Component\Console\Command {
    if (!class_exists(Command::class)) {
        class Command {
            public const SUCCESS = 0;
            public const FAILURE = 1;
            private string $name = '';
            private string $description = '';
            public function __construct() { $this->configure(); }
            protected function configure(): void {}
            public function setName(string $name): static { $this->name = $name; return $this; }
            public function getName(): string { return $this->name; }
            public function setDescription(string $description): static { $this->description = $description; return $this; }
            public function getDescription(): string { return $this->description; }
            protected function execute(\Symfony\Component\Console\Input\InputInterface $input, \Symfony\Component\Console\Output\OutputInterface $output): int { return self::SUCCESS; }
            public function run(\Symfony\Component\Console\Input\InputInterface $input, \Symfony\Component\Console\Output\OutputInterface $output): int {
                return $this->execute($input, $output);
            }
        }
    }
}

namespace {
    use OCA\FlzOrganization\Command\CleanupDemoCommand;
    use OCA\FlzOrganization\Command\SeedDemoCommand;
    use OCA\FlzOrganization\Organization\OrganizationSettingsService;
    use OCA\FlzOrganization\Service\OrganizationDemoPackService;
    use OCA\FlzOrganization\Tests\FakeAppConfig;
    use OCA\FlzOrganization\Tests\FakeGroupManager;
    use OCA\FlzOrganization\Tests\FakeUserManager;
    use OCA\FlzOrganization\Vendor\Filzmann\Shared\Service\DemoAccountProvisioningService;
    use Symfony\Component\Console\Input\InputInterface;
    use Symfony\Component\Console\Output\OutputInterface;

    $input = new class implements InputInterface {};
    $output = new class implements OutputInterface {
        /** @var list<string> */
        public array $lines = [];
        public function writeln(string|array $messages, int $options = 0): void {
            foreach ((array)$messages as $message) {
                $this->lines[] = (string)$message;
            }
        }
    };

    $config = new FakeAppConfig();
    $users = new FakeUserManager();
    $groups = new FakeGroupManager();
    $pack = new OrganizationDemoPackService(
        new DemoAccountProvisioningService($users, $groups, $config),
        new OrganizationSettingsService($config),
        $config,
    );

    $seed = new SeedDemoCommand($pack);
    assertSame('flz_organization:demo:seed', $seed->getName(), 'occ-Command-Name für seed.');
    assertSame(0, $seed->run($input, $output), 'demo:seed muss mit SUCCESS enden.');
    assertSame(5, $users->countActive(), 'demo:seed muss die Demokonten anlegen.');
    assertTrue($pack->isActive(), 'demo:seed muss das Pack aktiv setzen.');

    $cleanup = new CleanupDemoCommand($pack);
    assertSame('flz_organization:demo:cleanup', $cleanup->getName(), 'occ-Command-Name für cleanup.');
    assertSame(0, $cleanup->run($input, $output), 'demo:cleanup muss mit SUCCESS enden.');
    assertSame(0, $users->countActive(), 'demo:cleanup muss die Demokonten entfernen.');
    assertSame(false, $pack->isActive(), 'demo:cleanup muss das Pack deaktivieren.');

    echo "DemoCommandsTest: OK\n";
}
