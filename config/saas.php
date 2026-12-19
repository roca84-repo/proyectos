<?php
/** Catálogo de características configurables de los planes SaaS. Valor -1 = ilimitado. */
return [
    'features' => [
        'max_members'          => ['Socios activos', 'limit'],
        'max_branches'         => ['Sucursales', 'limit'],
        'max_users'            => ['Usuarios del personal', 'limit'],
        'module.qr_access'     => ['Accesos QR', 'bool'],
        'module.classes'       => ['Clases y reservaciones', 'bool'],
        'module.reports_advanced' => ['Reportes avanzados', 'bool'],
        'module.pos'           => ['Punto de venta', 'bool'],
        'module.inventory'     => ['Inventario', 'bool'],
        'module.automations'   => ['Automatizaciones', 'bool'],
        'module.loyalty'       => ['Fidelización', 'bool'],
        'module.whatsapp'      => ['WhatsApp', 'bool'],
        'module.competitions'  => ['Competencias CrossFit', 'bool'],
        'support.priority'     => ['Atención prioritaria', 'bool'],
    ],
    // Días de tolerancia tras el vencimiento antes de suspender el acceso.
    'grace_days' => 7,
    'expiring_soon_days' => 15,
];
