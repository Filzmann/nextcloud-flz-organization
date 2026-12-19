<?php

declare(strict_types=1);

// Consumer-Vertrag gegen das gerollte Vendor-Bundle (flz_shared, DC-01):
//  - OCA\FlzOrganization\Vendor\Filzmann\Shared\Event\DemoContentStateChangedEvent (bool active + isActive(), extends OCP Event)
//  - OCA\FlzOrganization\Vendor\Filzmann\Shared\DemoContent\DemoContentPackInterface (packId/install/cleanup/isActive/setActive)
//  - OCA\FlzOrganization\Vendor\Filzmann\Shared\Service\DemoAccountProvisioningService::cleanup(string $ownerAppId): array
// Ebene: Contract-Test auf der Providerseite des Bundles, konsumiert aus app-eigener Sicht.

use OCA\FlzOrganization\Vendor\Filzmann\Shared\DemoContent\DemoContentPackInterface;
use OCA\FlzOrganization\Vendor\Filzmann\Shared\Event\DemoContentStateChangedEvent;
use OCA\FlzOrganization\Vendor\Filzmann\Shared\Service\DemoAccountProvisioningService;

assertTrue(class_exists(DemoContentStateChangedEvent::class), 'Das Vendor-Bundle muss DemoContentStateChangedEvent liefern.');
assertTrue(is_subclass_of(DemoContentStateChangedEvent::class, \OCP\EventDispatcher\Event::class), 'DemoContentStateChangedEvent muss ein OCP-Event sein, damit dispatchTyped() es akzeptiert.');

$eventOn = new DemoContentStateChangedEvent(true);
assertTrue($eventOn->isActive() === true, 'DemoContentStateChangedEvent(true) muss isActive() === true liefern.');
$eventOff = new DemoContentStateChangedEvent(false);
assertTrue($eventOff->isActive() === false, 'DemoContentStateChangedEvent(false) muss isActive() === false liefern.');

assertTrue(interface_exists(DemoContentPackInterface::class), 'Das Vendor-Bundle muss DemoContentPackInterface liefern.');
foreach (['packId', 'install', 'cleanup', 'isActive', 'setActive'] as $method) {
    assertTrue(method_exists(DemoContentPackInterface::class, $method), "DemoContentPackInterface muss die Methode {$method}() deklarieren.");
}
$setActive = new ReflectionMethod(DemoContentPackInterface::class, 'setActive');
assertSame(1, $setActive->getNumberOfParameters(), 'DemoContentPackInterface::setActive muss genau einen Parameter besitzen.');
assertSame('bool', (string)$setActive->getParameters()[0]->getType(), 'DemoContentPackInterface::setActive muss einen bool-Parameter besitzen.');

assertTrue(class_exists(DemoAccountProvisioningService::class), 'Das Vendor-Bundle muss DemoAccountProvisioningService liefern.');
$cleanup = new ReflectionMethod(DemoAccountProvisioningService::class, 'cleanup');
assertSame(1, $cleanup->getNumberOfParameters(), 'DemoAccountProvisioningService::cleanup muss genau einen Parameter besitzen.');
assertSame('string', (string)$cleanup->getParameters()[0]->getType(), 'DemoAccountProvisioningService::cleanup muss den ownerAppId als string erwarten.');

echo "DemoContentVendorContractTest: OK\n";
