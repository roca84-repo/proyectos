<?php
declare(strict_types=1);

use App\Core\Router;
use App\Http\Controllers\AccountController;
use App\Http\Controllers\Api;
use App\Http\Controllers\Portal;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\Gym;
use App\Http\Controllers\Saas;

return function (Router $r): void {
    // Sin sesión ni CSRF: credencial pública del socio y API para dispositivos.
    $r->get('/privacidad', [Api\LegalController::class, 'privacy']);
    $r->get('/credencial', [Api\CredentialController::class, 'show']);
    $r->get('/credencial/code', [Api\CredentialController::class, 'code']);
    // Portal del socio (PWA): sin sesión; el socio se identifica con su enlace personal.
    $r->get('/portal', [Portal\PortalController::class, 'home']);
    $r->get('/portal/entrar', [Portal\PortalController::class, 'enter']);
    $r->post('/portal/salir', [Portal\PortalController::class, 'logout']);
    $r->get('/portal/qr', [Portal\PortalController::class, 'qr']);
    $r->get('/portal/qr/code', [Portal\PortalController::class, 'qrCode']);
    $r->get('/portal/clases', [Portal\PortalController::class, 'classes']);
    $r->post('/portal/clases/{id}/reservar', [Portal\PortalController::class, 'book']);
    $r->post('/portal/reservas/{id}/cancelar', [Portal\PortalController::class, 'cancel']);
    $r->get('/portal/pagos', [Portal\PortalController::class, 'payments']);
    $r->get('/portal/pagos/{id}/recibo', [Portal\PortalController::class, 'receipt']);
    $r->get('/portal/pagos/{id}/recibo.pdf', [Portal\PortalController::class, 'receiptPdf']);
    $r->get('/portal/asistencias', [Portal\PortalController::class, 'attendance']);
    $r->get('/portal/perfil', [Portal\PortalController::class, 'profile']);
    $r->post('/portal/renovar', [Portal\PortalController::class, 'renew']);
    $r->post('/portal/perfil', [Portal\PortalController::class, 'saveProfile']);
    $r->get('/portal/manifest', [Portal\PortalController::class, 'manifest']);
    $r->get('/portal/icon', [Portal\PortalController::class, 'icon']);
    $r->get('/portal/sw', [Portal\PortalController::class, 'serviceWorker']);
    $r->get('/portal/sin-conexion', [Portal\PortalController::class, 'offline']);
    $r->get('/registro', [Api\KioskController::class, 'show']);
    $r->get('/registro/code', [Api\KioskController::class, 'code']);
    $r->get('/registro/events', [Api\KioskController::class, 'events']);
    $r->get('/registro/media', [Api\KioskController::class, 'media']);
    $r->post('/registro/checkin', [Api\KioskController::class, 'checkin']);
    $r->get('/entrada', [Api\KioskController::class, 'entry']);
    $r->post('/entrada', [Api\KioskController::class, 'entryConfirm']);
    // Liga de pago del socio (Mercado Pago) y avisos de Mercado Pago y Meta: públicos, sin sesión.
    // Pre-registro de socios (liga pública del gimnasio).
    $r->get('/alta/{key}', [Api\SignupController::class, 'show']);
    $r->post('/alta/{key}', [Api\SignupController::class, 'store']);
    $r->get('/alta/{key}/gracias', [Api\SignupController::class, 'thanks']);
    $r->get('/alta/{key}/logo', [Api\SignupController::class, 'logo']);
    $r->get('/alta/{key}/og.png', [Api\SignupController::class, 'og']);
    $r->get('/pagar/{token}', [Api\PayController::class, 'show']);
    $r->post('/pagar/{token}', [Api\PayController::class, 'choose']);
    $r->get('/pagar/{token}/resultado', [Api\PayController::class, 'result']);
    $r->post('/webhooks/mercadopago/{key}', [Api\WebhookController::class, 'mercadopago']);
    $r->get('/webhooks/whatsapp/{key}', [Api\WebhookController::class, 'whatsappVerify']);
    $r->post('/webhooks/whatsapp/{key}', [Api\WebhookController::class, 'whatsapp']);
    // Service worker de avisos del navegador: pide el contenido pendiente de su equipo.
    $r->post('/push/pending', [Api\PushPendingController::class, 'pending']);
    $r->get('/api/docs', [Api\ApiDocsController::class, 'ui']);
    $r->get('/api/v1/openapi', [Api\ApiDocsController::class, 'spec']);
    $r->group('/api/v1', [], function (Router $r) {
        $r->post('/access/validate', [Api\AccessApiController::class, 'validateCode'], ['api:access.validate']);
        $r->get('/members/{id}/access', [Api\AccessApiController::class, 'member'], ['api:members.read']);
        $r->get('/attendances', [Api\AccessApiController::class, 'attendances'], ['api:attendance.read']);
    });

    $r->group('', ['csrf'], function (Router $r) {
        $r->get('/', [AuthController::class, 'home']);

        $r->group('', ['guest'], function (Router $r) {
            $r->get('/login', [AuthController::class, 'showLogin']);
            $r->post('/login', [AuthController::class, 'login']);
            $r->get('/mfa/challenge', [AuthController::class, 'showChallenge']);
            $r->post('/mfa/challenge', [AuthController::class, 'challenge']);
            $r->get('/forgot-password', [AuthController::class, 'showForgot']);
            $r->post('/forgot-password', [AuthController::class, 'forgot']);
            $r->get('/reset-password', [AuthController::class, 'showReset']);
            $r->post('/reset-password', [AuthController::class, 'reset']);
        });

        $r->group('', ['auth'], function (Router $r) {
            $r->post('/logout', [AuthController::class, 'logout']);
            $r->get('/account', [AccountController::class, 'show']);
            $r->post('/account/password', [AccountController::class, 'password']);
            $r->get('/account/mfa', [AccountController::class, 'mfa']);
            $r->post('/account/mfa/confirm', [AccountController::class, 'confirmMfa']);
            $r->post('/account/mfa/disable', [AccountController::class, 'disableMfa']);
            $r->post('/account/sessions/revoke', [AccountController::class, 'revokeSession']);
            $r->post('/account/sessions/revoke-others', [AccountController::class, 'revokeOthers']);
        });

        // ---------------- Panel del gimnasio ----------------
        $r->group('/app', ['auth', 'mfa', 'tenant'], function (Router $r) {
            $r->get('', [Gym\DashboardController::class, 'index'], ['can:dashboard.view']);
            $r->post('/branch-switch', [Gym\DashboardController::class, 'switchBranch']);
            $r->get('/search', [Gym\DashboardController::class, 'search']);

            $r->get('/branches', [Gym\BranchController::class, 'index'], ['can:branches.view']);
            $r->get('/branches/create', [Gym\BranchController::class, 'create'], ['can:branches.create']);
            $r->post('/branches', [Gym\BranchController::class, 'store'], ['can:branches.create']);
            $r->get('/branches/{id}/edit', [Gym\BranchController::class, 'edit'], ['can:branches.update']);
            $r->post('/branches/{id}', [Gym\BranchController::class, 'update'], ['can:branches.update']);
            $r->post('/branches/{id}/deactivate', [Gym\BranchController::class, 'deactivate'], ['can:branches.delete']);

            $r->get('/users', [Gym\UserController::class, 'index'], ['can:users.view']);
            $r->get('/users/export', [Gym\UserController::class, 'export'], ['can:users.export']);
            $r->get('/users/create', [Gym\UserController::class, 'create'], ['can:users.create']);
            $r->post('/users', [Gym\UserController::class, 'store'], ['can:users.create']);
            $r->get('/users/{id}/edit', [Gym\UserController::class, 'edit'], ['can:users.update']);
            $r->post('/users/{id}', [Gym\UserController::class, 'update'], ['can:users.update']);
            $r->post('/users/{id}/status', [Gym\UserController::class, 'status'], ['can:users.update']);
            $r->post('/users/{id}/reset-mfa', [Gym\UserController::class, 'resetMfa'], ['can:users.update']);
            $r->post('/users/{id}/revoke-sessions', [Gym\UserController::class, 'revokeSessions'], ['can:users.update']);

            $r->get('/roles', [Gym\RoleController::class, 'index'], ['can:roles.view']);
            $r->get('/roles/create', [Gym\RoleController::class, 'create'], ['can:roles.create']);
            $r->post('/roles', [Gym\RoleController::class, 'store'], ['can:roles.create']);
            $r->get('/roles/{id}/edit', [Gym\RoleController::class, 'edit'], ['can:roles.view']);
            $r->post('/roles/{id}', [Gym\RoleController::class, 'update'], ['can:roles.update']);
            $r->post('/roles/{id}/delete', [Gym\RoleController::class, 'destroy'], ['can:roles.delete']);

            $r->get('/settings', [Gym\SettingsController::class, 'show'], ['can:settings.view']);
            $r->post('/settings', [Gym\SettingsController::class, 'update'], ['can:settings.update']);
            $r->post('/settings/logo', [Gym\SettingsController::class, 'uploadLogo'], ['can:settings.update']);
            $r->get('/settings/logo', [Gym\SettingsController::class, 'logo']);

            $r->get('/subscription', [Gym\SubscriptionController::class, 'show'], ['can:subscription.view']);

            $r->get('/audit', [Gym\AuditController::class, 'index'], ['can:audit.view']);
            $r->get('/audit/export', [Gym\AuditController::class, 'export'], ['can:audit.export']);

            // ---- Fase 2: socios, membresías, cobranza, caja, egresos, reportes ----
            $r->get('/members', [Gym\MemberController::class, 'index'], ['can:members.view']);
            $r->get('/members/create', [Gym\MemberController::class, 'create'], ['can:members.create']);
            $r->post('/members', [Gym\MemberController::class, 'store'], ['can:members.create']);
            $r->get('/signups', [Gym\SignupAdminController::class, 'index'], ['can:members.create']);
            $r->get('/signups/{id}', [Gym\SignupAdminController::class, 'show'], ['can:members.create']);
            $r->get('/signups/{id}/archivo', [Gym\SignupAdminController::class, 'file'], ['can:members.create']);
            $r->post('/signups/{id}/approve', [Gym\SignupAdminController::class, 'approve'], ['can:members.create']);
            $r->post('/signups/{id}/reject', [Gym\SignupAdminController::class, 'reject'], ['can:members.create']);
            $r->post('/signups/{id}/delete', [Gym\SignupAdminController::class, 'delete'], ['can:members.delete']);
            $r->post('/signups/settings', [Gym\SignupAdminController::class, 'settings'], ['can:settings.update']);
            $r->get('/members/import', [Gym\MemberController::class, 'importForm'], ['can:members.create']);
            $r->post('/members/import', [Gym\MemberController::class, 'import'], ['can:members.create']);
            $r->get('/members/import/template', [Gym\MemberController::class, 'template'], ['can:members.create']);
            $r->get('/members/export', [Gym\MemberController::class, 'export'], ['can:members.export']);
            $r->get('/members/{id}', [Gym\MemberController::class, 'show'], ['can:members.view']);
            $r->get('/members/{id}/edit', [Gym\MemberController::class, 'edit'], ['can:members.update']);
            $r->post('/members/{id}', [Gym\MemberController::class, 'update'], ['can:members.update']);
            $r->post('/members/{id}/status', [Gym\MemberController::class, 'status'], ['can:members.update']);
            $r->post('/members/{id}/photo', [Gym\MemberController::class, 'photo'], ['can:members.update']);
            $r->get('/members/{id}/photo', [Gym\MemberController::class, 'photoShow'], ['can:members.view']);
            $r->post('/members/{id}/notes', [Gym\MemberController::class, 'note'], ['can:members.update']);
            $r->post('/members/{id}/documents', [Gym\MemberController::class, 'document'], ['can:members.update']);
            $r->get('/members/{id}/documents/{doc}', [Gym\MemberController::class, 'documentShow'], ['can:members.view']);
            $r->post('/members/{id}/memberships', [Gym\MembershipController::class, 'sell'], ['can:memberships.create']);
            $r->post('/members/{id}/charges', [Gym\ReceivableController::class, 'charge'], ['can:payments.create']);
            $r->post('/members/{id}/apply-credit', [Gym\PaymentController::class, 'applyCredit'], ['can:payments.create']);

            $r->get('/membership-plans', [Gym\MembershipPlanController::class, 'index'], ['can:memberships.view']);
            $r->get('/membership-plans/create', [Gym\MembershipPlanController::class, 'create'], ['can:memberships.update']);
            $r->post('/membership-plans', [Gym\MembershipPlanController::class, 'store'], ['can:memberships.update']);
            $r->get('/membership-plans/{id}/edit', [Gym\MembershipPlanController::class, 'edit'], ['can:memberships.update']);
            $r->post('/membership-plans/{id}', [Gym\MembershipPlanController::class, 'update'], ['can:memberships.update']);

            $r->post('/memberships/{id}/renew', [Gym\MembershipController::class, 'renew'], ['can:memberships.create']);
            $r->post('/memberships/{id}/change-plan', [Gym\MembershipController::class, 'changePlan'], ['can:memberships.update']);
            $r->post('/memberships/{id}/freeze', [Gym\MembershipController::class, 'freeze'], ['can:memberships.update']);
            $r->post('/memberships/{id}/unfreeze', [Gym\MembershipController::class, 'unfreeze'], ['can:memberships.update']);
            $r->post('/memberships/{id}/cancel', [Gym\MembershipController::class, 'cancel'], ['can:memberships.cancel']);

            $r->get('/payments', [Gym\PaymentController::class, 'index'], ['can:payments.view']);
            $r->get('/payments/create', [Gym\PaymentController::class, 'create'], ['can:payments.create']);
            $r->post('/payments', [Gym\PaymentController::class, 'store'], ['can:payments.create']);
            $r->get('/payments/{id}', [Gym\PaymentController::class, 'show'], ['can:payments.view']);
            $r->get('/payments/{id}/receipt', [Gym\PaymentController::class, 'receipt'], ['can:payments.view']);
            $r->get('/payments/{id}/recibo', [Gym\PaymentController::class, 'receiptView'], ['can:payments.view']);
            $r->post('/payments/{id}/reverse', [Gym\PaymentController::class, 'reverse'], ['can:payments.authorize']);
            $r->get('/receivables', [Gym\ReceivableController::class, 'index'], ['can:payments.view']);
            $r->post('/receivables/{id}/cancel', [Gym\ReceivableController::class, 'cancel'], ['can:payments.cancel']);

            $r->get('/cash', [Gym\CashController::class, 'index'], ['can:cash.view']);
            $r->post('/cash/open', [Gym\CashController::class, 'open'], ['can:cash.create']);
            $r->post('/cash/movement', [Gym\CashController::class, 'movement'], ['can:cash.create']);
            $r->post('/cash/count', [Gym\CashController::class, 'count'], ['can:cash.create']);
            $r->post('/cash/sessions/{id}/close', [Gym\CashController::class, 'close'], ['can:cash.create']);
            $r->get('/cash/sessions/{id}', [Gym\CashController::class, 'show'], ['can:cash.view']);

            $r->get('/expenses', [Gym\ExpenseController::class, 'index'], ['can:expenses.view']);
            $r->post('/expenses', [Gym\ExpenseController::class, 'store'], ['can:expenses.create']);
            $r->post('/expenses/catalog', [Gym\ExpenseController::class, 'catalog'], ['can:expenses.create']);
            $r->post('/expenses/{id}/cancel', [Gym\ExpenseController::class, 'cancel'], ['can:expenses.cancel']);
            $r->get('/expenses/{id}/receipt', [Gym\ExpenseController::class, 'receipt'], ['can:expenses.view']);

            // Punto de venta e inventario (Fase 5)
            $r->get('/pos', [Gym\PosController::class, 'index'], ['can:pos.create']);
            $r->post('/pos', [Gym\PosController::class, 'store'], ['can:pos.create']);
            $r->get('/pos/lookup', [Gym\PosController::class, 'lookup'], ['can:pos.create']);
            $r->get('/pos/sales', [Gym\PosController::class, 'sales'], ['can:pos.view']);
            $r->get('/pos/sales/{id}', [Gym\PosController::class, 'show'], ['can:pos.view']);
            $r->get('/pos/sales/{id}/ticket', [Gym\PosController::class, 'ticket'], ['can:pos.view']);
            $r->post('/pos/sales/{id}/return', [Gym\PosController::class, 'refund'], ['can:pos.cancel']);
            $r->get('/products', [Gym\ProductController::class, 'index'], ['can:inventory.view']);
            $r->get('/catalogs/import', [Gym\CatalogController::class, 'importForm']);
            $r->post('/catalogs/import', [Gym\CatalogController::class, 'import']);
            $r->get('/catalogs/import/template', [Gym\CatalogController::class, 'template']);
            $r->get('/products/import', [Gym\ProductController::class, 'importForm'], ['can:inventory.create']);
            $r->post('/products/import', [Gym\ProductController::class, 'import'], ['can:inventory.create']);
            $r->get('/products/import/template', [Gym\ProductController::class, 'template'], ['can:inventory.create']);
            $r->get('/products/create', [Gym\ProductController::class, 'create'], ['can:inventory.create']);
            $r->post('/products', [Gym\ProductController::class, 'store'], ['can:inventory.create']);
            $r->post('/products/categories', [Gym\ProductController::class, 'category'], ['can:inventory.update']);
            $r->get('/products/{id}', [Gym\ProductController::class, 'show'], ['can:inventory.view']);
            $r->get('/products/{id}/edit', [Gym\ProductController::class, 'edit'], ['can:inventory.update']);
            $r->post('/products/{id}', [Gym\ProductController::class, 'update'], ['can:inventory.update']);
            $r->post('/products/{id}/movement', [Gym\ProductController::class, 'movement'], ['can:inventory.create']);
            $r->post('/products/{id}/branch-min', [Gym\ProductController::class, 'branchMin'], ['can:inventory.update']);
            $r->get('/inventory', [Gym\InventoryController::class, 'index'], ['can:inventory.view']);
            $r->get('/inventory/purchases/create', [Gym\InventoryController::class, 'purchaseForm'], ['can:inventory.create']);
            $r->post('/inventory/purchases', [Gym\InventoryController::class, 'purchase'], ['can:inventory.create']);
            $r->get('/inventory/purchases/{id}', [Gym\InventoryController::class, 'purchaseShow'], ['can:inventory.view']);
            $r->get('/inventory/transfers/create', [Gym\InventoryController::class, 'transferForm'], ['can:inventory.create']);
            $r->post('/inventory/transfers', [Gym\InventoryController::class, 'transfer'], ['can:inventory.create']);
            $r->post('/inventory/counts', [Gym\InventoryController::class, 'openCount'], ['can:inventory.create']);
            $r->get('/inventory/counts/{id}', [Gym\InventoryController::class, 'count'], ['can:inventory.view']);
            $r->post('/inventory/counts/{id}', [Gym\InventoryController::class, 'saveCount'], ['can:inventory.create']);
            $r->post('/inventory/counts/{id}/cancel', [Gym\InventoryController::class, 'cancelCount'], ['can:inventory.create']);

            // Fidelización y recuperación (Fase 5)
            $r->get('/loyalty', [Gym\LoyaltyController::class, 'index'], ['can:loyalty.view']);
            $r->post('/loyalty/rules', [Gym\LoyaltyController::class, 'rules'], ['can:loyalty.update']);
            $r->post('/loyalty/rewards', [Gym\LoyaltyController::class, 'reward'], ['can:loyalty.update']);
            $r->post('/loyalty/coupons', [Gym\LoyaltyController::class, 'coupon'], ['can:loyalty.update']);
            $r->post('/loyalty/coupons/{id}/toggle', [Gym\LoyaltyController::class, 'toggleCoupon'], ['can:loyalty.update']);
            $r->post('/loyalty/redemptions/{id}', [Gym\LoyaltyController::class, 'closeRedemption'], ['can:loyalty.create']);
            $r->post('/members/{id}/redeem', [Gym\LoyaltyController::class, 'redeem'], ['can:loyalty.create']);
            $r->post('/members/{id}/points', [Gym\LoyaltyController::class, 'adjust'], ['can:loyalty.authorize']);
            $r->post('/members/{id}/referral', [Gym\LoyaltyController::class, 'referral'], ['can:members.update']);
            $r->get('/notices', [Gym\NoticeController::class, 'index'], ['can:members.view']);
            $r->post('/notices/send', [Gym\NoticeController::class, 'send'], ['can:members.view']);
            $r->post('/notices/templates', [Gym\NoticeController::class, 'templates'], ['can:settings.update']);
            $r->get('/recovery', [Gym\RecoveryController::class, 'index'], ['can:recovery.view']);
            $r->post('/recovery/tasks', [Gym\RecoveryController::class, 'create'], ['can:recovery.create']);
            $r->post('/recovery/tasks/{id}/contact', [Gym\RecoveryController::class, 'contact'], ['can:recovery.update']);
            $r->post('/recovery/tasks/{id}/close', [Gym\RecoveryController::class, 'close'], ['can:recovery.update']);
            $r->post('/recovery/tasks/{id}/whatsapp', [Gym\RecoveryController::class, 'sendWhatsApp'], ['can:recovery.update']);

            $r->get('/reports', [Gym\ReportController::class, 'index'], ['can:reports.view']);
            $r->get('/reports/view', [Gym\ReportController::class, 'show'], ['can:reports.view']);
            $r->get('/reports/export', [Gym\ReportController::class, 'export'], ['can:reports.export']);

            // Fase 4: clases y reservaciones
            $r->get('/classes', [Gym\ClassController::class, 'index'], ['can:classes.view']);
            $r->post('/classes/sessions', [Gym\ClassController::class, 'store'], ['can:classes.manage']);
            $r->get('/classes/sessions/{id}', [Gym\ClassController::class, 'show'], ['can:classes.view']);
            $r->post('/classes/sessions/{id}', [Gym\ClassController::class, 'update'], ['can:classes.manage']);
            $r->post('/classes/sessions/{id}/cancel', [Gym\ClassController::class, 'cancel'], ['can:classes.cancel']);
            $r->post('/classes/sessions/{id}/book', [Gym\ClassController::class, 'book'], ['can:classes.create']);
            $r->post('/classes/sessions/{id}/bookings/{booking}/cancel', [Gym\ClassController::class, 'cancelBooking'], ['can:classes.cancel']);
            $r->post('/classes/sessions/{id}/bookings/{booking}/attendance', [Gym\ClassController::class, 'attendance'], ['can:classes.update']);
            $r->post('/classes/members/{member}/unblock', [Gym\ClassController::class, 'unblock'], ['can:classes.manage']);
            $r->get('/classes/setup', [Gym\ClassSetupController::class, 'index'], ['can:classes.manage']);
            $r->post('/classes/activities', [Gym\ClassSetupController::class, 'saveActivity'], ['can:classes.manage']);
            $r->post('/classes/activities/{id}', [Gym\ClassSetupController::class, 'updateActivity'], ['can:classes.manage']);
            $r->post('/classes/instructors', [Gym\ClassSetupController::class, 'saveInstructor'], ['can:classes.manage']);
            $r->post('/classes/instructors/{id}', [Gym\ClassSetupController::class, 'updateInstructor'], ['can:classes.manage']);
            $r->post('/classes/activities/{id}/delete', [Gym\ClassSetupController::class, 'deleteActivity'], ['can:classes.delete']);
            $r->post('/classes/instructors/{id}/delete', [Gym\ClassSetupController::class, 'deleteInstructor'], ['can:classes.delete']);
            $r->post('/classes/rules', [Gym\ClassSetupController::class, 'saveRules'], ['can:classes.manage']);
            $r->get('/classes/schedules', [Gym\ScheduleController::class, 'index'], ['can:classes.manage']);
            $r->post('/classes/schedules', [Gym\ScheduleController::class, 'store'], ['can:classes.manage']);
            $r->post('/classes/schedules/{id}', [Gym\ScheduleController::class, 'update'], ['can:classes.manage']);

            // Fase 3: control de acceso
            $r->get('/reception', [Gym\ReceptionController::class, 'index'], ['can:access.view']);
            $r->post('/reception/scan', [Gym\ReceptionController::class, 'scan'], ['can:access.create']);
            $r->get('/reception/search', [Gym\ReceptionController::class, 'search'], ['can:access.view']);
            $r->get('/reception/members/{id}', [Gym\ReceptionController::class, 'preview'], ['can:access.view']);
            $r->post('/reception/members/{id}/checkin', [Gym\ReceptionController::class, 'checkin'], ['can:access.create']);
            $r->post('/reception/members/{id}/authorize', [Gym\ReceptionController::class, 'authorize'], ['can:access.authorize']);
            $r->get('/attendance', [Gym\AttendanceController::class, 'index'], ['can:access.view']);
            $r->get('/attendance/export', [Gym\AttendanceController::class, 'export'], ['can:reports.export']);
            $r->post('/members/{id}/credential', [Gym\MemberCredentialController::class, 'create'], ['can:members.update']);
            $r->post('/members/{id}/devices/{device}/revoke', [Gym\MemberCredentialController::class, 'revokeDevice'], ['can:members.update']);
            $r->post('/members/{id}/credential/revoke', [Gym\MemberCredentialController::class, 'revoke'], ['can:members.update']);
            $r->get('/settings/kiosks', [Gym\KioskAdminController::class, 'index'], ['can:settings.update']);
            $r->post('/settings/kiosks', [Gym\KioskAdminController::class, 'store'], ['can:settings.update']);
            $r->post('/settings/kiosks/{id}', [Gym\KioskAdminController::class, 'update'], ['can:settings.update']);
            $r->post('/settings/kiosks/{id}/background', [Gym\KioskAdminController::class, 'background'], ['can:settings.update']);
            $r->post('/settings/kiosks/{id}/revoke', [Gym\KioskAdminController::class, 'revoke'], ['can:settings.update']);
            $r->get('/reception/kiosk', [Gym\KioskAdminController::class, 'open'], ['can:access.view']);
            $r->get('/settings/integrations', [Gym\IntegrationController::class, 'index'], ['can:settings.update']);
            $r->post('/settings/integrations/mercadopago', [Gym\IntegrationController::class, 'saveMercadoPago'], ['can:settings.update']);
            $r->post('/settings/integrations/whatsapp', [Gym\IntegrationController::class, 'saveWhatsApp'], ['can:settings.update']);
            $r->post('/settings/integrations/test', [Gym\IntegrationController::class, 'retest'], ['can:settings.update']);
            $r->post('/settings/integrations/whatsapp/send-test', [Gym\IntegrationController::class, 'sendTest'], ['can:settings.update']);
            $r->post('/settings/integrations/templates', [Gym\IntegrationController::class, 'templates'], ['can:settings.update']);
            $r->get('/push', [Gym\PushController::class, 'index'], ['can:members.view']);
            $r->post('/push/subscribe', [Gym\PushController::class, 'subscribe'], ['can:members.view']);
            $r->post('/push/unsubscribe', [Gym\PushController::class, 'unsubscribe'], ['can:members.view']);
            $r->post('/push/test', [Gym\PushController::class, 'test'], ['can:members.view']);
            $r->post('/push/settings', [Gym\PushController::class, 'settings'], ['can:settings.update']);
            $r->post('/push/devices/{id}/delete', [Gym\PushController::class, 'removeDevice'], ['can:members.view']);
            $r->get('/inbox', [Gym\InboxController::class, 'index'], ['can:communications.view']);
            $r->get('/inbox/stamp', [Gym\InboxController::class, 'stamp'], ['can:communications.view']);
            $r->get('/inbox/media/{id}', [Gym\InboxController::class, 'media'], ['can:communications.view']);
            $r->post('/inbox/{id}/reply', [Gym\InboxController::class, 'reply'], ['can:communications.create']);
            $r->post('/inbox/{id}/delete', [Gym\InboxController::class, 'destroy'], ['can:communications.update']);
            $r->get('/messages', [Gym\MessageController::class, 'index'], ['can:communications.view']);
            $r->post('/messages/{id}/retry', [Gym\MessageController::class, 'retry'], ['can:communications.update']);
            $r->post('/messages/{id}/cancel', [Gym\MessageController::class, 'cancel'], ['can:communications.update']);
            $r->post('/members/{id}/pay-link', [Gym\MessageController::class, 'payLink'], ['can:payments.create']);
            $r->post('/members/{id}/consent', [Gym\MessageController::class, 'consent'], ['can:members.update']);
            $r->post('/members/{id}/whatsapp-notice', [Gym\MessageController::class, 'sendNotice'], ['can:communications.create']);
            $r->get('/settings/api', [Gym\ApiTokenController::class, 'index'], ['can:settings.update']);
            $r->post('/settings/api', [Gym\ApiTokenController::class, 'store'], ['can:settings.update']);
            $r->post('/settings/api/{id}/revoke', [Gym\ApiTokenController::class, 'revoke'], ['can:settings.update']);

            $r->get('/settings/payment-methods', [Gym\SettingsController::class, 'methods'], ['can:settings.view']);
            $r->post('/settings/payment-methods', [Gym\SettingsController::class, 'saveMethod'], ['can:settings.update']);

            $r->get('/support', [Gym\SupportController::class, 'index'], ['can:support.view']);
            $r->get('/support/create', [Gym\SupportController::class, 'create'], ['can:support.create']);
            $r->post('/support', [Gym\SupportController::class, 'store'], ['can:support.create']);
            $r->get('/support/{id}', [Gym\SupportController::class, 'show'], ['can:support.view']);
            $r->post('/support/{id}/reply', [Gym\SupportController::class, 'reply'], ['can:support.create']);
        });

        // ---------------- Panel SaaS ----------------
        $r->group('/saas', ['auth', 'mfa', 'superadmin'], function (Router $r) {
            $r->get('', [Saas\DashboardController::class, 'index']);
            $r->get('/organizations', [Saas\OrganizationController::class, 'index']);
            $r->get('/organizations/create', [Saas\OrganizationController::class, 'create']);
            $r->post('/organizations', [Saas\OrganizationController::class, 'store']);
            $r->get('/organizations/{id}', [Saas\OrganizationController::class, 'show']);
            $r->get('/organizations/{id}/edit', [Saas\OrganizationController::class, 'edit']);
            $r->post('/organizations/{id}', [Saas\OrganizationController::class, 'update']);
            $r->post('/organizations/{id}/override', [Saas\OrganizationController::class, 'override']);

            $r->get('/settings', [Saas\PlatformSettingsController::class, 'index']);
            $r->post('/settings', [Saas\PlatformSettingsController::class, 'update']);

            $r->get('/plans', [Saas\PlanController::class, 'index']);
            $r->get('/plans/create', [Saas\PlanController::class, 'create']);
            $r->post('/plans', [Saas\PlanController::class, 'store']);
            $r->get('/plans/{id}/edit', [Saas\PlanController::class, 'edit']);
            $r->post('/plans/{id}', [Saas\PlanController::class, 'update']);

            $r->get('/subscriptions', [Saas\SubscriptionController::class, 'index']);
            $r->post('/subscriptions/{id}/renew', [Saas\SubscriptionController::class, 'renew']);
            $r->post('/subscriptions/{id}/change-plan', [Saas\SubscriptionController::class, 'changePlan']);
            $r->post('/subscriptions/{id}/suspend', [Saas\SubscriptionController::class, 'suspend']);
            $r->post('/subscriptions/{id}/reactivate', [Saas\SubscriptionController::class, 'reactivate']);
            $r->post('/subscriptions/{id}/cancel', [Saas\SubscriptionController::class, 'cancel']);

            $r->get('/tickets', [Saas\TicketController::class, 'index']);
            $r->get('/tickets/{id}', [Saas\TicketController::class, 'show']);
            $r->post('/tickets/{id}/reply', [Saas\TicketController::class, 'reply']);
            $r->post('/tickets/{id}/manage', [Saas\TicketController::class, 'manage']);

            $r->get('/audit', [Saas\AuditController::class, 'index']);
        });
    });
};
