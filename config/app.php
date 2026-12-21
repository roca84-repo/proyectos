<?php
use App\Core\Env;

return [
    'name' => Env::get('APP_NAME', 'GYM CONTROL'),
    'env' => Env::get('APP_ENV', 'production'),
    'debug' => (bool) Env::get('APP_DEBUG', false),
    'key' => Env::get('APP_KEY', ''),
    'url_base' => Env::get('APP_URL', ''),
    'testing' => false,
    'display_timezone' => 'America/Mexico_City',

    'db' => [
        'dsn' => sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
            Env::get('DB_HOST', '127.0.0.1'), Env::get('DB_PORT', '3306'), Env::get('DB_DATABASE', 'gymcontrol')),
        'user' => Env::get('DB_USERNAME', 'root'),
        'pass' => Env::get('DB_PASSWORD', ''),
    ],

    'session' => [
        'cookie' => 'gymcontrol_session',
        'lifetime' => (int) Env::get('SESSION_LIFETIME', 120), // minutos de inactividad
    ],

    'security' => [
        'login_max_per_minute' => 5,      // por correo + IP
        'lockout_after' => 10,            // fallos consecutivos
        'lockout_minutes' => 15,
        'mfa_issuer' => Env::get('APP_NAME', 'GYM CONTROL'),
        'password_reset_minutes' => 60,
    ],

    'mail' => [
        'driver' => Env::get('MAIL_DRIVER', 'log'), // log | mail | smtp
        'host' => Env::get('MAIL_HOST'),
        'port' => (int) Env::get('MAIL_PORT', 465),
        'username' => Env::get('MAIL_USERNAME'),
        'password' => Env::get('MAIL_PASSWORD'),
        'encryption' => Env::get('MAIL_ENCRYPTION', 'ssl'), // ssl | tls
        'from' => Env::get('MAIL_FROM', 'no-responder@localhost'),
        'from_name' => Env::get('MAIL_FROM_NAME', 'GYM CONTROL'),
    ],

    'uploads' => [
        'logo_max_kb' => 1024,
        'logo_mimes' => ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp'],
    ],

    'middleware' => [
        'csrf' => App\Http\Middleware\VerifyCsrf::class,
        'guest' => App\Http\Middleware\Guest::class,
        'auth' => App\Http\Middleware\Authenticate::class,
        'mfa' => App\Http\Middleware\EnsureMfa::class,
        'tenant' => App\Http\Middleware\ResolveTenant::class,
        'superadmin' => App\Http\Middleware\SuperAdmin::class,
        'can' => App\Http\Middleware\Authorize::class,
        'api' => App\Http\Middleware\ApiAuth::class,
    ],

    'labels' => [
        'org_status' => ['active' => 'Activa', 'suspended' => 'Suspendida', 'cancelled' => 'Cancelada'],
        'business_type' => ['gym' => 'Gimnasio', 'studio' => 'Estudio fitness', 'crossfit' => 'Box de CrossFit'],
        'sub_status' => ['trial' => 'Prueba', 'active' => 'Activa', 'past_due' => 'Vencida (tolerancia)', 'suspended' => 'Suspendida',
            'cancelled' => 'Cancelada', 'expired' => 'Expirada', 'replaced' => 'Sustituida'],
        'cycle' => ['monthly' => 'Mensual', 'yearly' => 'Anual'],
        'user_status' => ['active' => 'Activo', 'disabled' => 'Desactivado'],
        'branch_status' => ['active' => 'Activa', 'inactive' => 'Inactiva'],
        'ticket_status' => ['abierto' => 'Abierto', 'en_proceso' => 'En proceso', 'esperando_cliente' => 'Esperando cliente',
            'resuelto' => 'Resuelto', 'cerrado' => 'Cerrado'],
        'ticket_priority' => ['baja' => 'Baja', 'media' => 'Media', 'alta' => 'Alta', 'critica' => 'Crítica'],
        'ticket_type' => ['ticket' => 'Ticket', 'incidencia' => 'Incidencia'],
        'sub_event' => ['created' => 'Alta', 'renewed' => 'Renovación', 'plan_changed' => 'Cambio de plan', 'suspended' => 'Suspensión',
            'reactivated' => 'Reactivación', 'cancelled' => 'Cancelación', 'expired' => 'Expiración', 'past_due' => 'Vencimiento'],
        'member_status' => ['prospect' => 'Prospecto', 'active' => 'Activo', 'expired' => 'Vencido', 'suspended' => 'Suspendido', 'inactive' => 'Inactivo', 'dropped' => 'Baja'],
        'membership_status' => ['active' => 'Activa', 'frozen' => 'Congelada', 'expired' => 'Vencida', 'cancelled' => 'Cancelada', 'replaced' => 'Sustituida'],
        'receivable_status' => ['pending' => 'Pendiente', 'partial' => 'Pago parcial', 'paid' => 'Pagada', 'cancelled' => 'Cancelada'],
        'payment_status' => ['confirmed' => 'Confirmado', 'reversed' => 'Reversado'],
        'period_type' => ['initial' => 'Venta', 'renewal' => 'Renovación', 'early_renewal' => 'Renovación anticipada', 'plan_change' => 'Cambio de plan',
            'freeze_extension' => 'Extensión por congelamiento', 'reactivation' => 'Reactivación'],
        'cash_movement' => ['opening' => 'Fondo inicial', 'payment' => 'Cobro', 'reversal' => 'Reverso', 'income' => 'Entrada', 'expense' => 'Egreso', 'withdrawal' => 'Retiro', 'sale' => 'Venta', 'sale_return' => 'Devolución de venta'],
        'sale_status' => ['completed' => 'Pagada', 'partially_returned' => 'Devolución parcial', 'returned' => 'Devuelta'],
        'access_result' => ['granted' => 'Autorizado', 'authorized' => 'Autorizado manualmente', 'duplicate' => 'Entrada repetida', 'review' => 'Requiere revisión', 'denied' => 'Rechazado'],
        'access_method' => ['qr' => 'QR', 'manual' => 'Recepción', 'api' => 'Dispositivo', 'kiosk' => 'Pantalla (teléfono)', 'self' => 'Pantalla (celular)'],
        'weekday' => ['mon' => 'Lunes', 'tue' => 'Martes', 'wed' => 'Miércoles', 'thu' => 'Jueves', 'fri' => 'Viernes', 'sat' => 'Sábado', 'sun' => 'Domingo'],
    ],
];
