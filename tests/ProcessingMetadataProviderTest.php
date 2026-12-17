<?php

declare(strict_types=1);

namespace OCP\EventDispatcher {
    if (!class_exists(Event::class)) {
        class Event { public function __construct() {} }
        interface IEventListener { public function handle(Event $event): void; }
    }
}

namespace {
    require_once __DIR__ . '/bootstrap.php';

    use OCA\FlzOrganization\Privacy\FlzOrganizationProcessingMetadataProvider;
    use OCA\FlzOrganization\Privacy\FlzOrganizationProcessingMetadataProviderListener;
    use OCA\FlzDataProtection\PublicApi\V1\RegisterProcessingMetadataProvidersEvent;
    use OCP\EventDispatcher\Event;

    $provider = new FlzOrganizationProcessingMetadataProvider();
    $catalog = $provider->catalog();
    $descriptor = $provider->descriptor();
    if ($descriptor->appId() !== 'flz_organization' || $descriptor->displayName() !== 'Filzmann Organisation' || $descriptor->contractVersion() !== '1.0') {
        throw new RuntimeException('Der Processing-Metadata-Provider beschreibt Filzmann Organisation nicht korrekt.');
    }
    if ($catalog->appId() !== 'flz_organization') {
        throw new RuntimeException('Processing-Metadata-Provider und Katalog verwenden nicht die kanonische App-ID.');
    }
    if ($catalog->processingIds() !== ["organization_definition", "calendar_context", "holiday_calendar_cache", "authorization_settings"]) {
        throw new RuntimeException('Der app-lokale Processing-Katalog ist unvollständig.');
    }
    if (array_key_exists('personal_runtime_data', $catalog->toArray())) {
        throw new RuntimeException('Der Processing-Katalog enthält personenbezogene Laufzeitdaten.');
    }
    foreach ($catalog->toArray()['processings'] as $processing)
    {
        foreach ($processing['access_roles'] as $role)
        {
            if (str_contains($role, 'app-lokaler Freigabe'))
            {
                throw new RuntimeException('Technische Organisationsadministration erfordert keine fachliche app-lokale Freigabe.');
            }
        }
    }

    $missing = new FlzOrganizationProcessingMetadataProvider('/nicht/vorhanden.json');
    try {
        $missing->catalog();
        throw new RuntimeException('Ein fehlender Katalog muss eine DomainException werfen.');
    } catch (DomainException $e) {
        if (!str_contains($e->getMessage(), 'nicht verfügbar')) throw $e;
    }

    $tmpInvalid = tempnam(sys_get_temp_dir(), 'catalog');
    file_put_contents($tmpInvalid, '{ungültig');
    try {
        (new FlzOrganizationProcessingMetadataProvider($tmpInvalid))->catalog();
        throw new RuntimeException('Ungültiges JSON muss eine DomainException werfen.');
    } catch (DomainException $e) {
        if (!str_contains($e->getMessage(), 'ungültig')) throw $e;
    } finally {
        unlink($tmpInvalid);
    }

    $tmpScalar = tempnam(sys_get_temp_dir(), 'catalog');
    file_put_contents($tmpScalar, '"nur text"');
    try {
        (new FlzOrganizationProcessingMetadataProvider($tmpScalar))->catalog();
        throw new RuntimeException('Eine nicht-objektartige Wurzel muss eine DomainException werfen.');
    } catch (DomainException $e) {
        if (!str_contains($e->getMessage(), 'ungültig')) throw $e;
    } finally {
        unlink($tmpScalar);
    }

    $registration = new RegisterProcessingMetadataProvidersEvent();
    $listener = new FlzOrganizationProcessingMetadataProviderListener($provider);
    $listener->handle(new Event());
    if ($registration->providers() !== []) {
        throw new RuntimeException('Ein fremdes Event registriert den Processing-Metadata-Provider.');
    }
    $listener->handle($registration);
    if (($registration->providers()['flz_organization'] ?? null) !== $provider) {
        throw new RuntimeException('Der Processing-Metadata-Provider wird nicht lazy registriert.');
    }

    $application = (string)file_get_contents(dirname(__DIR__) . '/lib/AppInfo/Application.php');
    if (!str_contains($application, 'RegisterProcessingMetadataProvidersEvent::class')) {
        throw new RuntimeException('Der Processing-Metadata-Provider ist nicht im App-Bootstrap registriert.');
    }

    echo "FlzOrganizationProcessingMetadataProviderTest: OK\n";
}
