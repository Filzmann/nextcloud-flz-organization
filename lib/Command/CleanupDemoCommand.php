<?php

declare(strict_types=1);

namespace OCA\FlzOrganization\Command;

use OCA\FlzOrganization\Service\OrganizationDemoPackService;
use OCP\IL10N;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/** Zweck: Räumt den sicheren Organisations-Demo-Pack (DC-01) vollständig wieder auf (app-eigene Demodaten, wiederhergestellte Definition und registrierte Demokonten). */
final class CleanupDemoCommand extends Command {
    public function __construct(private OrganizationDemoPackService $demoPack, private ?IL10N $l10n = null) { parent::__construct(); }

    /** Lokalisierung fachlicher Texte; im Test ohne IL10N identity. */
    private function t(string $text): string
    {
        return $this->l10n?->t($text) ?? $text;
    }

    protected function configure(): void {
        $this->setName('flz_organization:demo:cleanup')
            ->setDescription($this->t('Entfernt die synthetische Demo-Organisation samt Demokonten flz-demo-organization-* vollständig wieder und stellt eine vorhandene Organisationsdefinition wieder her.'));
    }

    protected function execute(InputInterface $input, OutputInterface $output): int {
        $result = $this->demoPack->cleanup();
        $output->writeln('<info>' . (string)$result['deletedUsers'] . ' ' . $this->t('Demokonten und') . ' ' . (string)$result['deletedGroups'] . ' ' . $this->t('Demogruppen entfernt.') . '</info>');
        return self::SUCCESS;
    }
}
