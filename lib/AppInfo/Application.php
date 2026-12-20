<?php

declare(strict_types=1);

namespace OCA\FlzOrganization\AppInfo;

use OCA\FlzDataProtection\PublicApi\V1\RegisterProcessingMetadataProvidersEvent;
use OCA\FlzOrganization\Privacy\FlzOrganizationProcessingMetadataProviderListener;

use OCA\FlzKapazitaet\PublicApi\V1\AssistantContextQueryEvent;
use OCA\FlzOrganization\Listener\AssistantContextListener;
use OCA\FlzOrganization\Listener\DemoContentStateChangedListener;
use OCA\FlzOrganization\Permission\PermissionProviderListener;
use OCA\FlzOrganization\Vendor\Filzmann\Shared\Event\DemoContentStateChangedEvent;
use OCA\FlzPermissionMatrix\PublicApi\V1\RegisterPermissionProvidersEvent;
use OCP\AppFramework\App;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\AppFramework\Bootstrap\IBootstrap;
use OCP\AppFramework\Bootstrap\IRegistrationContext;

final class Application extends App implements IBootstrap
{
    public const APP_ID = 'flz_organization';

    public function __construct(array $urlParams = [])
    {
        $vendorAutoload = dirname(__DIR__, 2) . '/vendor/flz-shared/php/vendor/autoload.php';
        if (is_file($vendorAutoload)) {
            require_once $vendorAutoload;
        }
        parent::__construct(self::APP_ID, $urlParams);
    }

    public function register(IRegistrationContext $context): void
    {
        $context->registerCapability(\OCA\FlzOrganization\Capability\ProductFamilyCapability::class);
        $context->registerEventListener(RegisterProcessingMetadataProvidersEvent::class, FlzOrganizationProcessingMetadataProviderListener::class);
        $context->registerEventListener(
            RegisterPermissionProvidersEvent::class,
            PermissionProviderListener::class,
        );
        // Provider für Kontext-Hinweise (Team im Büro) des flz_kapazitaet-V1-Vertrags; ohne installierte App feuert das Event nie.
        $context->registerEventListener(
            AssistantContextQueryEvent::class,
            AssistantContextListener::class,
        );
        // Gemeinsamer Demo-Content-Vertrag V1 (DC-01): zentraler Aktiv-/Deaktivierungs-Status
        // (z. B. über die Gruppe 'Datenschutzbeauftragte') wird 1:1 auf den app-eigenen Status abgebildet.
        $context->registerEventListener(
            DemoContentStateChangedEvent::class,
            DemoContentStateChangedListener::class,
        );
    }

    public function boot(IBootContext $context): void
    {
    }
}
