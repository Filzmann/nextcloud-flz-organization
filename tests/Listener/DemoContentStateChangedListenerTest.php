<?php

declare(strict_types=1);

// Fachliche Invariante (DC-01): Der Listener bildet das gemeinsame
// DemoContentStateChangedEvent 1:1 auf den app-eigenen Demo-Content-Status
// (AppConfig-Key demo_content_active der eigenen App) ab; fremde Events werden ignoriert.
// Ebene: Listener-Test mit echtem OrganizationDemoPackService und Fakes.

use OCA\FlzOrganization\AppInfo\Application;
use OCA\FlzOrganization\Listener\DemoContentStateChangedListener;
use OCA\FlzOrganization\Organization\OrganizationSettingsService;
use OCA\FlzOrganization\Service\OrganizationDemoPackService;
use OCA\FlzOrganization\Tests\FakeAppConfig;
use OCA\FlzOrganization\Tests\FakeGroupManager;
use OCA\FlzOrganization\Tests\FakeUserManager;
use OCA\FlzOrganization\Vendor\Filzmann\Shared\Event\DemoContentStateChangedEvent;
use OCA\FlzOrganization\Vendor\Filzmann\Shared\Service\DemoAccountProvisioningService;
use OCP\EventDispatcher\Event;

$config = new FakeAppConfig();
$pack = new OrganizationDemoPackService(
    new DemoAccountProvisioningService(new FakeUserManager(), new FakeGroupManager(), $config),
    new OrganizationSettingsService($config),
    $config,
);
$listener = new DemoContentStateChangedListener($pack);

assertSame(false, $config->getValueBool(Application::APP_ID, 'demo_content_active', false), 'Ausgangszustand: inaktiv.');

$listener->handle(new DemoContentStateChangedEvent(true));
assertSame(true, $pack->isActive(), 'Event active=true muss setActive(true) auslösen.');
assertSame(true, $config->getValueBool(Application::APP_ID, 'demo_content_active', false), 'Der app-eigene Key muss auf aktiv stehen.');

$listener->handle(new DemoContentStateChangedEvent(false));
assertSame(false, $pack->isActive(), 'Event active=false muss setActive(false) auslösen.');

// Fremd-Event wird ignoriert, Zustand bleibt unverändert.
$pack->setActive(true);
$listener->handle(new Event());
assertSame(true, $pack->isActive(), 'Fremde Events dürfen den Demo-Content-Status nicht ändern.');

echo "DemoContentStateChangedListenerTest: OK\n";
