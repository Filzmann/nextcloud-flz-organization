<?php

declare(strict_types=1);

// Contract-Test für die neuen Demo-Content-Routen und Bootstrap-Registrierungen:
//  - demo_content_admin#state (GET) und demo_content_admin#setState (POST) existieren;
//    die DPO-Routen tragen KEIN admin-Requirement, weil die Autorisierung serverseitig
//    über die Gruppe 'Datenschutzbeauftragte' läuft (deny by default im Controller).
//  - demo_admin#install/#cleanup (POST) existieren mit admin-Projektion wie die
//    bestehenden Admin-Routen; KEINE Schreibroute hat NoCSRFRequired/NoAdminRequired.
//  - info.xml registriert die occ-Commands flz_organization:demo:seed/:cleanup.
//  - Application::register registriert den Listener für das Vendor-Event.
// Ebene: statischer Vertragscheck (Routen, Controller-Metadaten, info.xml, Bootstrap).

$root = dirname(__DIR__, 2);
$routeConfig = require $root . '/appinfo/routes.php';

$routesByName = [];
foreach ($routeConfig['routes'] ?? [] as $route) {
    if (isset($route['name'])) {
        $routesByName[$route['name']] = $route;
    }
}

// --- Routen existieren mit erwartetem Verb ---
$expectedRoutes = [
    'demo_content_admin#state' => 'GET',
    'demo_content_admin#setState' => 'POST',
    'demo_admin#install' => 'POST',
    'demo_admin#cleanup' => 'POST',
];
foreach ($expectedRoutes as $routeName => $verb) {
    assertTrue(isset($routesByName[$routeName]), "Die Route {$routeName} muss registriert sein.");
    assertSame($verb, $routesByName[$routeName]['verb'] ?? null, "Die Route {$routeName} muss das Verb {$verb} behalten.");
}

// --- DPO-Routen: Autorisierung läuft über die DPO-Gruppe, nicht über das admin-Requirement ---
foreach (['demo_content_admin#state', 'demo_content_admin#setState'] as $routeName) {
    assertTrue(
        ($routesByName[$routeName]['requirements']['admin'] ?? null) !== 'true',
        "Die DPO-Route {$routeName} darf kein admin-Requirement tragen; die Prüfung erfolgt serverseitig gegen 'Datenschutzbeauftragte'.",
    );
}

// --- Demo-Pack-Routen folgen der Admin-Konvention dieser App ---
foreach (['demo_admin#install', 'demo_admin#cleanup'] as $routeName) {
    assertSame('true', $routesByName[$routeName]['requirements']['admin'] ?? null, "Die Admin-Route {$routeName} muss wie die bestehenden Admin-Routen projiziert sein.");
}

// --- Schreibmethoden ohne CSRF-/Admin-Bypass-Metadaten ---
$controllerSources = [
    'demo_content_admin' => file_get_contents($root . '/lib/Controller/DemoContentAdminController.php'),
    'demo_admin' => file_get_contents($root . '/lib/Controller/DemoAdminController.php'),
];
foreach ($controllerSources as $key => $source) {
    assertTrue(is_string($source) && $source !== '', "Der Controller {$key} muss lesbar sein.");
}

$writingMethods = [
    'lib/Controller/DemoContentAdminController.php' => ['setState'],
    'lib/Controller/DemoAdminController.php' => ['install', 'cleanup'],
];
foreach ($writingMethods as $file => $methods) {
    $source = file_get_contents($root . '/' . $file);
    foreach ($methods as $method) {
        $position = strpos($source, 'public function ' . $method . '(');
        assertTrue($position !== false, "Die Schreibmethode {$method} muss existieren.");
        $before = substr($source, 0, $position);
        $docblock = strrpos($before, '/**');
        $metadata = $docblock === false ? '' : substr($source, $docblock, $position - $docblock);
        assertTrue(!str_contains($metadata, 'NoCSRFRequired'), "Die Schreibmethode {$file}::{$method} muss den CSRF-Schutz behalten.");
        assertTrue(!str_contains($metadata, 'NoAdminRequired'), "Die Methode {$file}::{$method} darf den Admin-Check nicht umgehen.");
    }
}

// --- info.xml registriert die occ-Commands ---
$infoXml = (string)file_get_contents($root . '/appinfo/info.xml');
assertTrue(str_contains($infoXml, '<command>OCA\\FlzOrganization\\Command\\SeedDemoCommand</command>'), 'info.xml muss SeedDemoCommand registrieren.');
assertTrue(str_contains($infoXml, '<command>OCA\\FlzOrganization\\Command\\CleanupDemoCommand</command>'), 'info.xml muss CleanupDemoCommand registrieren.');

$seedSource = (string)file_get_contents($root . '/lib/Command/SeedDemoCommand.php');
$cleanupSource = (string)file_get_contents($root . '/lib/Command/CleanupDemoCommand.php');
assertTrue(str_contains($seedSource, "'flz_organization:demo:seed'"), 'SeedDemoCommand muss den Namen flz_organization:demo:seed tragen.');
assertTrue(str_contains($cleanupSource, "'flz_organization:demo:cleanup'"), 'CleanupDemoCommand muss den Namen flz_organization:demo:cleanup tragen.');

// --- Application registriert den Listener für das Vendor-Event ---
$context = new class implements \OCP\AppFramework\Bootstrap\IRegistrationContext {
    public array $capabilities = [];
    public array $aliases = [];
    public array $listeners = [];
    public function registerCapability(string $capability): void { $this->capabilities[] = $capability; }
    public function registerServiceAlias(string $alias, string $target): void { $this->aliases[$alias] = $target; }
    public function registerEventListener(string $event, string $listener, int $priority = 0): void { $this->listeners[$event] = $listener; }
};
$application = new \OCA\FlzOrganization\AppInfo\Application();
$application->register($context);
$vendorEvent = 'OCA\\FlzOrganization\\Vendor\\Filzmann\\Shared\\Event\\DemoContentStateChangedEvent';
assertSame(
    \OCA\FlzOrganization\Listener\DemoContentStateChangedListener::class,
    $context->listeners[$vendorEvent] ?? null,
    'Application muss den DemoContentStateChangedListener für das Vendor-Event registrieren.',
);

echo "DemoContentRoutesContractTest: OK\n";
