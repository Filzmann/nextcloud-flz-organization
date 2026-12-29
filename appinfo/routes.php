<?php

return [
    'routes' => [
        // Admin routes
        [
            'name' => 'admin#index',
            'url' => '/admin',
            'verb' => 'GET',
            'requirements' => [
                'admin' => 'true',
            ],
        ],
        [
            'name' => 'admin#organizationForm',
            'url' => '/admin/organization',
            'verb' => 'GET',
            'requirements' => [
                'admin' => 'true',
            ],
        ],
        [
            'name' => 'admin#saveOrganization',
            'url' => '/admin/organization/save',
            'verb' => 'POST',
            'requirements' => [
                'admin' => 'true',
            ],
        ],
        // Autosave einzelner Rollenfelder (Fokus-out) bzw. der Sortierreihenfolge (DnD)
        [
            'name' => 'admin#saveRoleField',
            'url' => '/admin/organization/role-field',
            'verb' => 'POST',
            'requirements' => [
                'admin' => 'true',
            ],
        ],
        // Autosave der Struktur-Sektionen (Hierarchie, Diagrammreihenfolge, Bereiche, Teams)
        [
            'name' => 'admin#saveStructure',
            'url' => '/admin/organization/structure',
            'verb' => 'POST',
            'requirements' => [
                'admin' => 'true',
            ],
        ],
        // Rolle hinzufügen bzw. löschen (Löschen entfernt nicht die Nextcloud-Gruppe)
        [
            'name' => 'admin#addRole',
            'url' => '/admin/organization/role-add',
            'verb' => 'POST',
            'requirements' => [
                'admin' => 'true',
            ],
        ],
        [
            'name' => 'admin#deleteRole',
            'url' => '/admin/organization/role-delete',
            'verb' => 'POST',
            'requirements' => [
                'admin' => 'true',
            ],
        ],
        [
            'name' => 'admin#calendarForm',
            'url' => '/admin/calendar',
            'verb' => 'GET',
            'requirements' => [
                'admin' => 'true',
            ],
        ],
        [
            'name' => 'admin#saveCalendar',
            'url' => '/admin/calendar/save',
            'verb' => 'POST',
            'requirements' => [
                'admin' => 'true',
            ],
        ],
        // Demo-Content-Steuerung (DC-01): Autorisierung läuft serverseitig bei jeder
        // Aktion über canToggle() — DPO-Mitglied ODER (Gruppe 'Datenschutzbeauftragte'
        // fehlt/leer UND nativer Admin); deny by default. Die Routen tragen daher
        // bewusst KEIN admin-Requirement.
        [
            'name' => 'demo_content_admin#state',
            'url' => '/admin/demo-content',
            'verb' => 'GET',
        ],
        [
            'name' => 'demo_content_admin#setState',
            'url' => '/admin/demo-content/state',
            'verb' => 'POST',
        ],
        // Eigener Demo-Pack (DC-01): Admin-Routen wie die bestehenden Admin-Routen dieser App.
        [
            'name' => 'demo_admin#install',
            'url' => '/admin/demo-pack/install',
            'verb' => 'POST',
            'requirements' => [
                'admin' => 'true',
            ],
        ],
        [
            'name' => 'demo_admin#cleanup',
            'url' => '/admin/demo-pack/cleanup',
            'verb' => 'POST',
            'requirements' => [
                'admin' => 'true',
            ],
        ],
    ],
];
