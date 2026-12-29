<?php

declare(strict_types=1);

require_once __DIR__ . '/stubs.php';
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/Fakes.php';

$tests =
[
    __DIR__ . '/Contract/PhpCoverageRunnerContractTest.php',
    __DIR__ . '/Contract/PublicApiV1ContractTest.php',
    __DIR__ . '/Contract/PublicApiV1HandshakeContractTest.php',
    __DIR__ . '/Contract/OrganizationSnapshotV1ContractTest.php',
    __DIR__ . '/Contract/OrganizationAuthorizationV1ContractTest.php',
    __DIR__ . '/Contract/CalendarContextV1ContractTest.php',
    __DIR__ . '/Contract/HolidayCalendarProviderV1ContractTest.php',
    __DIR__ . '/Contract/AbsenceEventV1ContractTest.php',
    __DIR__ . '/Contract/ScheduleConflictEventV1ContractTest.php',
    __DIR__ . '/Contract/IntegrationCapabilityEventV1ContractTest.php',
    __DIR__ . '/Contract/OrganizationRoleUsageEventV1ContractTest.php',
    __DIR__ . '/Contract/AdminRouteSecurityContractTest.php',
    __DIR__ . '/Contract/AdminEntryContractTest.php',
    __DIR__ . '/Organization/OrganizationDefinitionContractTest.php',
    __DIR__ . '/Service/OrganizationRuntimeTest.php',
    __DIR__ . '/Service/CalendarRuntimeTest.php',
    __DIR__ . '/Service/OrganizationAdminServiceTest.php',
    __DIR__ . '/Service/OrganizationAdminServiceErrorPathsTest.php',
    __DIR__ . '/Service/OrganizationGroupRenameTest.php',
    __DIR__ . '/Service/OrganizationRoleFieldAutosaveTest.php',
    __DIR__ . '/Service/OrganizationRoleAddDeleteTest.php',
    __DIR__ . '/Service/OrganizationRoleKeyLockTest.php',
    __DIR__ . '/Service/OrganizationStructureAutosaveTest.php',
    __DIR__ . '/Calendar/HolidayCalendarServiceExecutionTest.php',
    __DIR__ . '/Service/AssistantContextListenerTest.php',
    __DIR__ . '/Integration/ApplicationIntegrationTest.php',
    __DIR__ . '/Permission/PermissionProviderTest.php',
    __DIR__ . '/Controller/AdminControllerTest.php',
    __DIR__ . '/Contract/DemoContentVendorContractTest.php',
    __DIR__ . '/Contract/DemoContentRoutesContractTest.php',
    __DIR__ . '/Service/DemoContentToggleServiceTest.php',
    __DIR__ . '/Controller/DemoContentAdminControllerTest.php',
    __DIR__ . '/Service/OrganizationDemoPackServiceTest.php',
    __DIR__ . '/Controller/DemoAdminControllerTest.php',
    __DIR__ . '/Listener/DemoContentStateChangedListenerTest.php',
    __DIR__ . '/Command/DemoCommandsTest.php',
    __DIR__ . '/Organization/OrganizationPermissionPolicyTest.php',
    __DIR__ . '/Calendar/HolidayPeriodTest.php',
    __DIR__ . '/BackgroundJob/RefreshHolidayCalendarJobTest.php',
    // Nach den Service-Tests: diese definieren den IGroupManager-Stub (nur getUserGroupIds).
    __DIR__ . '/Organization/IdentityGroupDetectionTest.php',
];

foreach ($tests as $test)
{
    require $test;
}

fwrite(STDOUT, sprintf("OK (%d main-suite test files)\n", count($tests)));
