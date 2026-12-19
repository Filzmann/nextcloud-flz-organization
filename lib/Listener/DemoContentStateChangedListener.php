<?php

declare(strict_types=1);

namespace OCA\FlzOrganization\Listener;

use OCA\FlzOrganization\Service\OrganizationDemoPackService;
use OCA\FlzOrganization\Vendor\Filzmann\Shared\Event\DemoContentStateChangedEvent;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;

/**
 * Zweck: Bildet das gemeinsame DemoContentStateChangedEvent (DC-01; zentral ausgelöst
 * z. B. über die Gruppe 'Datenschutzbeauftragte' im Adminbereich von flz_organization)
 * auf den app-eigenen Demo-Content-Status ab. Der Listener setzt AUSSCHLIESSLICH den
 * eigenen AppConfig-Status über das app-eigene Pack (setActive), niemals fremde App-Daten.
 *
 * @template-implements IEventListener<DemoContentStateChangedEvent>
 */
final class DemoContentStateChangedListener implements IEventListener {
    public function __construct(private OrganizationDemoPackService $demoPack) {}

    public function handle(Event $event): void {
        if (!$event instanceof DemoContentStateChangedEvent) {
            return;
        }
        $this->demoPack->setActive($event->isActive());
    }
}
