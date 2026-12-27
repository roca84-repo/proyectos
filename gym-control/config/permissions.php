<?php
/**
 * Catálogo de permisos (modulo.accion) y plantillas de roles.
 * Acciones: view (consultar), create, update (editar), cancel, authorize, export, delete.
 * Los módulos de fases posteriores ya están declarados para que los roles queden completos.
 */
$actions = [
    'view' => 'Consultar', 'create' => 'Crear', 'update' => 'Editar', 'cancel' => 'Cancelar',
    'authorize' => 'Autorizar', 'export' => 'Exportar', 'delete' => 'Eliminar', 'all' => 'Todas las sucursales',
    'manage' => 'Administrar horarios y catálogos',
];

$modules = [
    // módulo => [nombre, acciones disponibles, fase]
    'dashboard'      => ['Dashboard', ['view'], 1],
    'branches'       => ['Sucursales', ['view', 'create', 'update', 'delete', 'all'], 1],
    'users'          => ['Usuarios', ['view', 'create', 'update', 'export'], 1],
    'roles'          => ['Roles y permisos', ['view', 'create', 'update', 'delete'], 1],
    'settings'       => ['Configuración de la empresa', ['view', 'update'], 1],
    'subscription'   => ['Suscripción GYM CONTROL', ['view'], 1],
    'audit'          => ['Auditoría', ['view', 'export'], 1],
    'support'        => ['Soporte', ['view', 'create'], 1],
    'members'        => ['Socios', ['view', 'create', 'update', 'export', 'delete'], 2],
    'memberships'    => ['Membresías', ['view', 'create', 'update', 'cancel', 'authorize', 'export'], 2],
    'payments'       => ['Cobranza y pagos', ['view', 'create', 'cancel', 'authorize', 'export'], 2],
    'discounts'      => ['Descuentos', ['authorize'], 2],
    'cash'           => ['Caja', ['view', 'create', 'update', 'authorize', 'export'], 2],
    'expenses'       => ['Egresos', ['view', 'create', 'update', 'cancel', 'export'], 2],
    'access'         => ['Control de acceso', ['view', 'create', 'authorize'], 3],
    'classes'        => ['Clases y reservaciones', ['view', 'create', 'update', 'cancel', 'manage', 'delete'], 4],
    'pos'            => ['Punto de venta', ['view', 'create', 'cancel', 'authorize'], 5],
    'inventory'      => ['Inventario', ['view', 'create', 'update', 'authorize', 'export'], 5],
    'loyalty'        => ['Fidelización', ['view', 'create', 'update', 'authorize'], 5],
    'recovery'       => ['Recuperación de socios', ['view', 'create', 'update', 'export'], 5],
    'communications' => ['Comunicaciones', ['view', 'create', 'update'], 5],
    'competitions'   => ['Competencias', ['view', 'create', 'update', 'authorize'], 6],
    'scores'         => ['Captura de resultados', ['view', 'create', 'update'], 6],
    'reports'        => ['Reportes', ['view', 'export'], 2],
];

return [
    'actions' => $actions,
    'modules' => $modules,
    // Plantillas: patrones con comodín. Se copian a cada empresa nueva y se pueden editar.
    'role_templates' => [
        'owner' => ['Propietario', 'Acceso total a la empresa. No se puede editar.', ['*'], true, true],
        'manager' => ['Gerente', 'Administra todas las sucursales.', ['*', '!roles.delete'], false, true],
        'branch_admin' => ['Administrador de sucursal', 'Opera y supervisa su sucursal.', [
            'dashboard.*', 'branches.view', 'users.view', 'members.*', 'memberships.*', 'payments.*', 'discounts.authorize',
            'cash.*', 'expenses.*', 'access.*', 'classes.*', 'pos.*', 'inventory.*', 'loyalty.*', 'recovery.*',
            'reports.*', 'support.*', 'audit.view', '!members.delete'], false, false],
        'receptionist' => ['Recepcionista', 'Recepción, socios y cobro.', [
            'dashboard.view', 'members.view', 'members.create', 'members.update', 'memberships.view', 'memberships.create',
            'payments.view', 'payments.create', 'access.view', 'access.create', 'classes.view', 'classes.create', 'pos.view', 'pos.create'], false, false],
        'cashier' => ['Cajero', 'Cobro, caja y punto de venta.', [
            'dashboard.view', 'members.view', 'memberships.view', 'payments.view', 'payments.create', 'cash.view', 'cash.create',
            'pos.view', 'pos.create', 'inventory.view'], false, false],
        'instructor' => ['Instructor', 'Clases y asistencia.', ['classes.view', 'classes.update', 'members.view', 'access.view'], false, false],
        'accountant' => ['Contador', 'Consulta y exporta información financiera.', [
            'dashboard.view', 'payments.view', 'payments.export', 'cash.view', 'cash.export', 'expenses.*', 'reports.*',
            'audit.view', 'audit.export', 'subscription.view'], false, false],
        'judge' => ['Juez', 'Captura resultados de competencias.', ['competitions.view', 'scores.*'], false, false],
    ],
];
