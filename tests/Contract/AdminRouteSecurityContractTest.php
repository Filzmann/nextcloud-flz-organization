<?php

declare(strict_types=1);

$routeConfig = require dirname(__DIR__, 2) . '/appinfo/routes.php';
$controllerSource = file_get_contents(dirname(__DIR__, 2) . '/lib/Controller/AdminController.php');

assertTrue(is_string($controllerSource), 'The admin controller source must be readable.');

$expectedRoutes = [
    'admin#index' => 'GET',
    'admin#organizationForm' => 'GET',
    'admin#saveOrganization' => 'POST',
    'admin#saveRoleField' => 'POST',
    'admin#saveStructure' => 'POST',
    'admin#addRole' => 'POST',
    'admin#deleteRole' => 'POST',
    'admin#calendarForm' => 'GET',
    'admin#saveCalendar' => 'POST',
];

$routesByName = [];
foreach ($routeConfig['routes'] ?? [] as $route)
{
    if (isset($route['name']))
    {
        $routesByName[$route['name']] = $route;
    }
}

foreach ($expectedRoutes as $routeName => $verb)
{
    assertTrue(isset($routesByName[$routeName]), sprintf('The protected admin route %s must remain registered.', $routeName));
    assertSame($verb, $routesByName[$routeName]['verb'] ?? null, sprintf('The admin route %s must keep its expected HTTP verb.', $routeName));
    assertSame('true', $routesByName[$routeName]['requirements']['admin'] ?? null, sprintf('The admin route %s must remain projected as an admin route.', $routeName));

    $methodName = substr($routeName, strpos($routeName, '#') + 1);
    $methodPosition = strpos($controllerSource, 'public function ' . $methodName . '(');
    assertTrue($methodPosition !== false, sprintf('The admin route %s must resolve to its controller method.', $routeName));

    $sourceBeforeMethod = substr($controllerSource, 0, $methodPosition);
    $docblockPosition = strrpos($sourceBeforeMethod, '/**');
    assertTrue($docblockPosition !== false, sprintf('The controller method %s must retain auditable security metadata.', $methodName));
    $methodMetadata = substr($controllerSource, $docblockPosition, $methodPosition - $docblockPosition);

    assertTrue(
        !str_contains($methodMetadata, 'NoAdminRequired'),
        sprintf('The admin route %s must not bypass Nextcloud administrator authentication.', $routeName),
    );

    if ($verb === 'POST')
    {
        assertTrue(
            !str_contains($methodMetadata, 'NoCSRFRequired'),
            sprintf('The writing admin route %s must keep Nextcloud CSRF protection enabled.', $routeName),
        );
    }
}

// Admin-Seiten müssen im normalen App-Shell rendern (RENDER_AS_USER): RENDER_AS_GUEST
// malt den Theming-Hintergrund (blau) hinter die Admin-Seite (2026-12-29, Simon).
assertTrue(
    !str_contains($controllerSource, 'RENDER_AS_GUEST'),
    'AdminController darf nicht RENDER_AS_GUEST nutzen — die Admin-Seiten brauchen den normalen App-Shell mit korrektem Hintergrund.'
);

// Interne Admin-Links müssen über \OCP\Util::linkToRoute auf die registrierten Routen zeigen;
// link_to('flz_organization', 'admin/...') erzeugt kaputte URLs ohne /apps/-Prefix (404).
$routeNamesByUrl = [];
foreach ($routeConfig['routes'] ?? [] as $route) {
    if (str_starts_with($route['name'] ?? '', 'admin#') || str_starts_with($route['name'] ?? '', 'demo_')) {
        $routeNamesByUrl['/apps/flz_organization' . $route['url']] = 'flz_organization.' . $route['name'];
    }
}
foreach (glob(dirname(__DIR__, 2) . '/templates/admin/*.php') ?: [] as $templateFile) {
    $templateSource = file_get_contents($templateFile);
    assertTrue(is_string($templateSource), "Template {$templateFile} must be readable.");
    assertTrue(
        !str_contains($templateSource, "link_to('flz_organization', 'admin"),
        basename($templateFile) . ' muss interne Admin-Links über \OCP\Util::linkToRoute erzeugen (link_to ohne /apps/-Prefix liefert 404).'
    );
}
foreach (glob(dirname(__DIR__, 2) . '/templates/partials/backend/*.php') ?: [] as $partialFile) {
    $partialSource = file_get_contents($partialFile);
    assertTrue(is_string($partialSource), "Partial {$partialFile} must be readable.");
    assertTrue(
        !str_contains($partialSource, "link_to('flz_organization', 'admin"),
        basename($partialFile) . ' muss data-url-Admin-Endpunkte über \OCP\Util::linkToRoute erzeugen.'
    );
}
// Globaler UI-Vertrag (docs/architecture.md): Apps überschreiben weder body noch
// globale Nextcloud-Core-Selektoren wie #content — der App-Root selbst trägt den
// opaken Hintergrund und ist der vertikale Scrollcontainer (2026-12-29, Simon).
$adminCss = file_get_contents(dirname(__DIR__, 2) . '/css/admin.css');
assertTrue(is_string($adminCss), 'css/admin.css must be readable.');
$adminCssRules = preg_replace('/\/\*.*?\*\//s', '', $adminCss) ?? '';
assertTrue(
    !str_contains($adminCssRules, '#content') && !preg_match('/(^|[^.\w-])body\s*[{,]/m', $adminCssRules),
    'css/admin.css darf keine globalen Core-Selektoren (#content, body) überschreiben — der App-Root trägt Hintergrund und Scrollcontainer.'
);
foreach (['height: 100%', 'min-height: 0', 'overflow-y: auto', 'scrollbar-gutter: stable', 'background: var(--color-main-background)'] as $shellContract) {
    assertTrue(
        str_contains($adminCss, $shellContract),
        "App-Root .app-flz_organization.admin-settings fehlt der Shell-Vertrag: {$shellContract}"
    );
}
echo 'AdminRouteSecurityContractTest extended: OK' . PHP_EOL;
