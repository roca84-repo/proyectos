<?php
declare(strict_types=1);

use App\Core\Router;
use App\Http\Controllers\AccountController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\Gym;
use App\Http\Controllers\Saas;

return function (Router $r): void {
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
