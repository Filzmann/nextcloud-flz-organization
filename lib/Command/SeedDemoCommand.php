<?php

declare(strict_types=1);

namespace OCA\FlzOrganization\Command;

use OCA\FlzOrganization\Service\OrganizationDemoPackService;
use OCP\IL10N;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/** Zweck: Stellt den sicheren Organisations-Demo-Pack (DC-01) über occ für automatisierte Staging-Setups bereit. */
final class SeedDemoCommand extends Command {
    public function __construct(private OrganizationDemoPackService $demoPack, private ?IL10N $l10n = null) { parent::__construct(); }

    /** Lokalisierung fachlicher Texte; im Test ohne IL10N identity. */
    private function t(string $text): string
    {
        return $this->l10n?->t($text) ?? $text;
    }

    protected function configure(): void {
        $this->setName('flz_organization:demo:seed')
            ->setDescription($this->t('Erzeugt die synthetische Demo-Organisation mit den Demokonten flz-demo-organization-*.'));
    }

    protected function execute(InputInterface $input, OutputInterface $output): int {
        $result = $this->demoPack->install();
        $output->writeln('<info>' . count($result['roles']) . ' ' . $this->t('Demo-Rollen,') . ' ' . count($result['areas']) . ' ' . $this->t('Demo-Bereiche und') . ' ' . ($result['accounts']['createdUsers'] ?? 0) . ' ' . $this->t('Demokonten wurden angelegt.') . '</info>');
        return self::SUCCESS;
    }
}
