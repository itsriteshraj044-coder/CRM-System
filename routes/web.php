<?php
/** @var App\Core\Router $router */

use App\Controllers\Admin;
use App\Controllers\Auth\AdminLoginController;
use App\Controllers\Auth\LoginController;
use App\Controllers\Auth\RegisterController;
use App\Controllers\InstallController;
use App\Controllers\Org;
use App\Controllers\Webhook\MetaWebhookController;
use App\Controllers\CronController;
use App\Controllers\MediaController;

// ---------------------------------------------------------------------
// Public / system endpoints (no session auth, no CSRF)
// ---------------------------------------------------------------------
$router->get('/webhooks/meta', [MetaWebhookController::class, 'verify']);
$router->post('/webhooks/meta', [MetaWebhookController::class, 'receive']);
$router->get('/cron/run', [CronController::class, 'run']);
$router->get('/calendar/feed/{token:[A-Za-z0-9_-]+}.ics', [Org\CalendarController::class, 'feed']);
$router->get('/media/{path:(branding|avatars)/[A-Za-z0-9._/-]+}', [MediaController::class, 'show']);
// Public website lead-capture form (per-organization key, honeypot + rate limit; no CSRF since it is posted from external sites)
$router->group(['middleware' => ['throttle:30,3600']], function ($router) {
    $router->post('/f/{key:[A-Za-z0-9_-]+}', [Org\WebFormController::class, 'submit']);
});
$router->get('/health', fn () => App\Core\Response::json(['status' => 'ok', 'time' => gmdate('c')]));
// Inbound webhooks of feature modules (WhatsApp, payment gateways...): no session, no CSRF; each verifies its own signature.
foreach (glob(BASE_PATH . '/routes/webhooks/*.php') ?: [] as $webhookRoutes) {
    require $webhookRoutes;
}

$router->group(['middleware' => ['web']], function ($router) {
    $router->get('/', fn () => App\Core\Response::redirect(App\Core\Auth::check() ? '/dashboard' : '/login'));
    $router->get('/install', [InstallController::class, 'show']);
    $router->post('/install', [InstallController::class, 'install']);

    // ----- Organization user auth -----
    $router->group(['middleware' => ['guest']], function ($router) {
        $router->get('/login', [LoginController::class, 'showLogin'], 'login');
        $router->get('/o/{slug:[a-z0-9-]+}/login', [LoginController::class, 'showLogin']);
        // Self sign-up (only when enabled with a default plan in super admin settings)
        $router->get('/register', [RegisterController::class, 'show']);
        $router->group(['middleware' => ['throttle:5,3600']], function ($router) {
            $router->post('/register', [RegisterController::class, 'register']);
        });
        $router->group(['middleware' => ['throttle:20,60']], function ($router) {
            $router->post('/login', [LoginController::class, 'login']);
            $router->post('/forgot-password', [LoginController::class, 'sendReset']);
            $router->post('/reset-password', [LoginController::class, 'reset']);
        });
        $router->get('/forgot-password', [LoginController::class, 'showForgot']);
        $router->get('/reset-password', [LoginController::class, 'showReset']);
    });
    $router->post('/logout', [LoginController::class, 'logout']);

    // ----- Super admin auth -----
    $router->group(['prefix' => '/admin', 'middleware' => ['admin.guest']], function ($router) {
        $router->get('/login', [AdminLoginController::class, 'showLogin']);
        $router->get('/login/2fa', [AdminLoginController::class, 'showTwoFactor']);
        $router->group(['middleware' => ['throttle:20,60']], function ($router) {
            $router->post('/login', [AdminLoginController::class, 'login']);
            $router->post('/login/2fa', [AdminLoginController::class, 'verifyTwoFactor']);
            $router->post('/forgot-password', [AdminLoginController::class, 'sendReset']);
            $router->post('/reset-password', [AdminLoginController::class, 'reset']);
        });
        $router->get('/forgot-password', [AdminLoginController::class, 'showForgot']);
        $router->get('/reset-password', [AdminLoginController::class, 'showReset']);
    });
    $router->post('/admin/logout', [AdminLoginController::class, 'logout']);

    // =================================================================
    // SUPER ADMIN PANEL
    // =================================================================
    $router->group(['prefix' => '/admin', 'middleware' => ['admin']], function ($router) {
        $router->get('/', [Admin\DashboardController::class, 'index']);
        $router->get('/profile', [Admin\AdminUserController::class, 'profile']);
        $router->post('/profile', [Admin\AdminUserController::class, 'updateProfile']);
        $router->post('/profile/2fa/setup', [Admin\AdminUserController::class, 'twoFactorSetup']);
        $router->post('/profile/2fa/enable', [Admin\AdminUserController::class, 'twoFactorEnable']);
        $router->post('/profile/2fa/disable', [Admin\AdminUserController::class, 'twoFactorDisable']);

        // Organizations
        $router->get('/organizations', [Admin\OrganizationController::class, 'index']);
        $router->get('/organizations/create', [Admin\OrganizationController::class, 'create']);
        $router->post('/organizations', [Admin\OrganizationController::class, 'store']);
        $router->post('/organizations/demo', [Admin\OrganizationController::class, 'createDemo']);
        $router->get('/organizations/{id}', [Admin\OrganizationController::class, 'show']);
        $router->get('/organizations/{id}/edit', [Admin\OrganizationController::class, 'edit']);
        $router->post('/organizations/{id}', [Admin\OrganizationController::class, 'update']);
        $router->post('/organizations/{id}/status', [Admin\OrganizationController::class, 'setStatus']);
        $router->post('/organizations/{id}/delete', [Admin\OrganizationController::class, 'destroy']);
        $router->post('/organizations/{id}/modules', [Admin\OrganizationController::class, 'updateModules']);
        $router->post('/organizations/{id}/limits', [Admin\OrganizationController::class, 'updateLimits']);
        $router->post('/organizations/{id}/branding', [Admin\OrganizationController::class, 'updateBranding']);
        $router->post('/organizations/{id}/menu', [Admin\OrganizationController::class, 'updateMenu']);
        $router->post('/organizations/{id}/widgets', [Admin\OrganizationController::class, 'updateWidgets']);
        $router->post('/organizations/{id}/template', [Admin\OrganizationController::class, 'applyTemplate']);
        $router->post('/organizations/{id}/subscription', [Admin\OrganizationController::class, 'updateSubscription']);
        $router->post('/organizations/{id}/impersonate', [Admin\OrganizationController::class, 'impersonate']);
        $router->post('/organizations/{id}/reset-admin-password', [Admin\OrganizationController::class, 'resetAdminPassword']);

        // Plans
        $router->get('/plans', [Admin\PlanController::class, 'index']);
        $router->get('/plans/create', [Admin\PlanController::class, 'create']);
        $router->post('/plans', [Admin\PlanController::class, 'store']);
        $router->get('/plans/{id}/edit', [Admin\PlanController::class, 'edit']);
        $router->post('/plans/{id}', [Admin\PlanController::class, 'update']);
        $router->post('/plans/{id}/delete', [Admin\PlanController::class, 'destroy']);

        // Billing
        $router->get('/billing', [Admin\BillingController::class, 'index']);
        $router->post('/billing/invoices', [Admin\BillingController::class, 'createInvoice']);
        $router->get('/billing/invoices/{id}', [Admin\BillingController::class, 'showInvoice']);
        $router->post('/billing/invoices/{id}/paid', [Admin\BillingController::class, 'markPaid']);
        $router->post('/billing/invoices/{id}/void', [Admin\BillingController::class, 'void']);

        // Industry templates
        $router->get('/templates', [Admin\TemplateController::class, 'index']);
        $router->get('/templates/create', [Admin\TemplateController::class, 'create']);
        $router->post('/templates', [Admin\TemplateController::class, 'store']);
        $router->get('/templates/{id}/edit', [Admin\TemplateController::class, 'edit']);
        $router->post('/templates/{id}', [Admin\TemplateController::class, 'update']);
        $router->post('/templates/{id}/clone', [Admin\TemplateController::class, 'duplicate']);
        $router->post('/templates/{id}/delete', [Admin\TemplateController::class, 'destroy']);

        // Meta platform configuration & integration health
        $router->get('/meta', [Admin\MetaSettingsController::class, 'index']);
        $router->post('/meta', [Admin\MetaSettingsController::class, 'update']);
        $router->post('/meta/rotate-verify-token', [Admin\MetaSettingsController::class, 'rotateVerifyToken']);
        $router->get('/integration-health', [Admin\IntegrationHealthController::class, 'index']);
        $router->post('/integration-health/events/{id}/retry', [Admin\IntegrationHealthController::class, 'retryEvent']);
        $router->post('/integration-health/retry-failed', [Admin\IntegrationHealthController::class, 'retryFailed']);

        // Platform settings
        $router->get('/settings', [Admin\SettingsController::class, 'index']);
        $router->post('/settings/branding', [Admin\SettingsController::class, 'updateBranding']);
        $router->post('/settings/mail', [Admin\SettingsController::class, 'updateMail']);
        $router->post('/settings/mail/test', [Admin\SettingsController::class, 'testMail']);
        $router->post('/settings/general', [Admin\SettingsController::class, 'updateGeneral']);

        // Super admins, audit, system
        $router->get('/admins', [Admin\AdminUserController::class, 'index']);
        $router->post('/admins', [Admin\AdminUserController::class, 'store']);
        $router->post('/admins/{id}/toggle', [Admin\AdminUserController::class, 'toggle']);
        $router->get('/audit-log', [Admin\AuditController::class, 'index']);
        $router->get('/system', [Admin\SystemController::class, 'index']);
        $router->post('/system/migrate', [Admin\SystemController::class, 'migrate']);
        $router->post('/system/run-cron', [Admin\SystemController::class, 'runCron']);
    });

    // =================================================================
    // ORGANIZATION CRM (tenant)
    // =================================================================
    $router->group(['middleware' => ['auth']], function ($router) {
        $router->post('/impersonation/stop', [Admin\OrganizationController::class, 'stopImpersonation']);
        $router->get('/account-suspended', [Org\DashboardController::class, 'suspended']);
        $router->get('/dashboard', [Org\DashboardController::class, 'index'], 'dashboard');
        $router->post('/dashboard/widgets', [Org\DashboardController::class, 'saveWidgets'], 'dashboard.widgets');
        $router->get('/search', [Org\DashboardController::class, 'search']);
        $router->post('/preferences/theme', [Org\ProfileController::class, 'theme']);
        $router->get('/profile', [Org\ProfileController::class, 'show']);
        $router->post('/profile', [Org\ProfileController::class, 'update']);
        $router->post('/profile/password', [Org\ProfileController::class, 'password']);
        $router->post('/profile/calendar-token', [Org\ProfileController::class, 'rotateCalendarToken']);

        // Notifications
        $router->get('/notifications', [Org\NotificationController::class, 'index']);
        $router->get('/notifications/feed', [Org\NotificationController::class, 'feed']);
        $router->get('/notifications/{id}/open', [Org\NotificationController::class, 'open']);
        $router->post('/notifications/read-all', [Org\NotificationController::class, 'readAll']);

        // Leads
        $router->group(['middleware' => ['module:leads']], function ($router) {
            $router->get('/leads', [Org\LeadController::class, 'index'], 'leads')->get('/leads/board', [Org\LeadController::class, 'board']);
            $router->post('/leads/board/move', [Org\LeadController::class, 'boardMove']);
            $router->get('/leads/create', [Org\LeadController::class, 'create']);
            $router->post('/leads', [Org\LeadController::class, 'store']);
            $router->get('/leads/export', [Org\LeadController::class, 'export']);
            $router->get('/leads/import', [Org\ImportController::class, 'form']);
            $router->post('/leads/import/preview', [Org\ImportController::class, 'preview']);
            $router->post('/leads/import', [Org\ImportController::class, 'import']);
            $router->get('/leads/import/template', [Org\ImportController::class, 'template']);
            $router->post('/leads/bulk', [Org\LeadController::class, 'bulk']);
            $router->get('/leads/duplicates', [Org\LeadController::class, 'checkDuplicates']);
            $router->get('/leads/{id}', [Org\LeadController::class, 'show']);
            $router->get('/leads/{id}/edit', [Org\LeadController::class, 'edit']);
            $router->post('/leads/{id}', [Org\LeadController::class, 'update']);
            $router->post('/leads/{id}/delete', [Org\LeadController::class, 'destroy']);
            $router->post('/leads/{id}/status', [Org\LeadController::class, 'status']);
            $router->post('/leads/{id}/assign', [Org\LeadController::class, 'assign']);
            $router->post('/leads/{id}/follow-up', [Org\LeadController::class, 'followUp']);
            $router->post('/leads/{id}/log', [Org\LeadController::class, 'logInteraction']);
            $router->post('/leads/{id}/convert', [Org\LeadController::class, 'convert']);
            $router->post('/leads/{id}/merge', [Org\LeadController::class, 'merge']);
        });

        // Notes, attachments, communication (polymorphic: lead|contact|company|customer|deal)
        $router->post('/records/{type:lead|contact|company|customer|deal}/{id}/notes', [Org\RecordController::class, 'addNote']);
        $router->post('/notes/{id}/delete', [Org\RecordController::class, 'deleteNote']);
        $router->post('/notes/{id}/pin', [Org\RecordController::class, 'pinNote']);
        $router->post('/records/{type:lead|contact|company|customer|deal}/{id}/attachments', [Org\RecordController::class, 'upload']);
        $router->get('/attachments/{id}', [Org\RecordController::class, 'download']);
        $router->post('/attachments/{id}/delete', [Org\RecordController::class, 'deleteAttachment']);
        $router->post('/records/{type:lead|contact|customer|deal}/{id}/send/{channel:email|whatsapp|sms}', [Org\RecordController::class, 'send']);
        $router->get('/records/{type:lead|contact|customer}/{id}/privacy-export', [Org\PrivacyController::class, 'export']);
        $router->post('/records/{type:lead|contact|customer}/{id}/erase', [Org\PrivacyController::class, 'erase']);

        // Contacts / companies / customers
        foreach (['contacts' => 'ContactController', 'companies' => 'CompanyController', 'customers' => 'CustomerController'] as $seg => $ctl) {
            $class = 'App\\Controllers\\Org\\' . $ctl;
            $router->group(['middleware' => ['module:' . $seg]], function ($router) use ($seg, $class) {
                $router->get("/$seg", [$class, 'index']);
                $router->get("/$seg/create", [$class, 'create']);
                $router->post("/$seg", [$class, 'store']);
                $router->get("/$seg/export", [$class, 'export']);
                $router->post("/$seg/bulk", [$class, 'bulk']);
                $router->get("/$seg/{id}", [$class, 'show']);
                $router->get("/$seg/{id}/edit", [$class, 'edit']);
                $router->post("/$seg/{id}", [$class, 'update']);
                $router->post("/$seg/{id}/delete", [$class, 'destroy']);
            });
        }
        $router->group(['middleware' => ['module:contacts']], function ($router) {
            $router->post('/contacts/import', [Org\ImportController::class, 'importContacts']);
        });

        // Deals & pipelines
        $router->group(['middleware' => ['module:deals']], function ($router) {
            $router->get('/deals', [Org\DealController::class, 'index']);
            $router->get('/deals/board', [Org\DealController::class, 'board']);
            $router->post('/deals/board/move', [Org\DealController::class, 'move']);
            $router->get('/deals/create', [Org\DealController::class, 'create']);
            $router->post('/deals', [Org\DealController::class, 'store']);
            $router->get('/deals/export', [Org\DealController::class, 'export']);
            $router->get('/deals/{id}', [Org\DealController::class, 'show']);
            $router->get('/deals/{id}/edit', [Org\DealController::class, 'edit']);
            $router->post('/deals/{id}', [Org\DealController::class, 'update']);
            $router->post('/deals/{id}/delete', [Org\DealController::class, 'destroy']);
            $router->post('/deals/{id}/outcome', [Org\DealController::class, 'outcome']);
            $router->get('/pipelines', [Org\PipelineController::class, 'index']);
            $router->post('/pipelines', [Org\PipelineController::class, 'store']);
            $router->post('/pipelines/{id}', [Org\PipelineController::class, 'update']);
            $router->post('/pipelines/{id}/delete', [Org\PipelineController::class, 'destroy']);
            $router->post('/pipelines/{id}/stages', [Org\PipelineController::class, 'saveStages']);
        });

        // Tasks & calendar
        $router->group(['middleware' => ['module:tasks']], function ($router) {
            $router->get('/tasks', [Org\TaskController::class, 'index']);
            $router->post('/tasks', [Org\TaskController::class, 'store']);
            $router->post('/tasks/{id}', [Org\TaskController::class, 'update']);
            $router->post('/tasks/{id}/complete', [Org\TaskController::class, 'complete']);
            $router->post('/tasks/{id}/delete', [Org\TaskController::class, 'destroy']);
            $router->get('/calendar', [Org\CalendarController::class, 'index']);
        });

        // Products
        $router->group(['middleware' => ['module:products']], function ($router) {
            $router->get('/products', [Org\ProductController::class, 'index']);
            $router->post('/products', [Org\ProductController::class, 'store']);
            $router->post('/products/{id}', [Org\ProductController::class, 'update']);
            $router->post('/products/{id}/delete', [Org\ProductController::class, 'destroy']);
        });

        // Reports
        $router->group(['middleware' => ['module:reports']], function ($router) {
            $router->get('/reports', [Org\ReportController::class, 'index']);
            $router->get('/reports/export', [Org\ReportController::class, 'export']);
        });

        // Lead assignment rules
        $router->get('/assignment-rules', [Org\AssignmentRuleController::class, 'index']);
        $router->post('/assignment-rules', [Org\AssignmentRuleController::class, 'store']);
        $router->post('/assignment-rules/reorder', [Org\AssignmentRuleController::class, 'reorder']);
        $router->post('/assignment-rules/{id}', [Org\AssignmentRuleController::class, 'update']);
        $router->post('/assignment-rules/{id}/toggle', [Org\AssignmentRuleController::class, 'toggle']);
        $router->post('/assignment-rules/{id}/delete', [Org\AssignmentRuleController::class, 'destroy']);
        $router->post('/assignment-rules/test', [Org\AssignmentRuleController::class, 'test']);

        // Automation
        $router->group(['middleware' => ['module:automation']], function ($router) {
            $router->get('/automation', [Org\AutomationController::class, 'index']);
            $router->get('/automation/create', [Org\AutomationController::class, 'create']);
            $router->post('/automation', [Org\AutomationController::class, 'store']);
            $router->get('/automation/logs', [Org\AutomationController::class, 'logs']);
            $router->get('/automation/{id}/edit', [Org\AutomationController::class, 'edit']);
            $router->post('/automation/{id}', [Org\AutomationController::class, 'update']);
            $router->post('/automation/{id}/toggle', [Org\AutomationController::class, 'toggle']);
            $router->post('/automation/{id}/delete', [Org\AutomationController::class, 'destroy']);
            $router->post('/automation/{id}/test', [Org\AutomationController::class, 'test']);
        });

        // Meta (Facebook & Instagram) Lead Ads
        $router->group(['middleware' => ['module:meta_leads']], function ($router) {
            $router->get('/integrations/meta', [Org\MetaController::class, 'index']);
            $router->get('/integrations/meta/connect', [Org\MetaController::class, 'connect']);
            $router->get('/integrations/meta/callback', [Org\MetaController::class, 'callback']);
            $router->post('/integrations/meta/pages', [Org\MetaController::class, 'savePages']);
            $router->post('/integrations/meta/pages/{id}/refresh-forms', [Org\MetaController::class, 'refreshForms']);
            $router->post('/integrations/meta/pages/{id}/resubscribe', [Org\MetaController::class, 'resubscribe']);
            $router->post('/integrations/meta/forms/{id}', [Org\MetaController::class, 'updateForm']);
            $router->post('/integrations/meta/sync', [Org\MetaController::class, 'syncNow']);
            $router->post('/integrations/meta/accounts/{id}/check', [Org\MetaController::class, 'checkAccount']);
            $router->post('/integrations/meta/accounts/{id}/disconnect', [Org\MetaController::class, 'disconnect']);
            $router->get('/integrations/meta/logs', [Org\MetaController::class, 'logs']);
        });

        // Other integrations (SMTP, WhatsApp, SMS, outgoing webhooks) & API keys
        $router->get('/integrations', [Org\IntegrationController::class, 'index']);
        $router->post('/integrations/{provider:smtp|whatsapp|sms}', [Org\IntegrationController::class, 'save']);
        $router->post('/integrations/{provider:smtp|whatsapp|sms}/test', [Org\IntegrationController::class, 'test']);
        $router->post('/integrations/{provider:smtp|whatsapp|sms}/disconnect', [Org\IntegrationController::class, 'disconnect']);
        $router->get('/integrations/messages', [Org\IntegrationController::class, 'messages']);
        $router->group(['middleware' => ['module:api']], function ($router) {
            $router->get('/api-keys', [Org\ApiKeyController::class, 'index']);
            $router->post('/api-keys', [Org\ApiKeyController::class, 'store']);
            $router->post('/api-keys/{id}/revoke', [Org\ApiKeyController::class, 'revoke']);
        });

        // Employees, teams, roles
        $router->get('/users', [Org\UserController::class, 'index']);
        $router->get('/users/create', [Org\UserController::class, 'create']);
        $router->post('/users', [Org\UserController::class, 'store']);
        $router->get('/users/{id}', [Org\UserController::class, 'show']);
        $router->get('/users/{id}/edit', [Org\UserController::class, 'edit']);
        $router->post('/users/{id}', [Org\UserController::class, 'update']);
        $router->post('/users/{id}/delete', [Org\UserController::class, 'destroy']);
        $router->get('/teams', [Org\TeamController::class, 'index']);
        $router->post('/teams', [Org\TeamController::class, 'store']);
        $router->post('/teams/{id}', [Org\TeamController::class, 'update']);
        $router->post('/teams/{id}/delete', [Org\TeamController::class, 'destroy']);
        $router->get('/roles', [Org\RoleController::class, 'index']);
        $router->get('/roles/create', [Org\RoleController::class, 'create']);
        $router->post('/roles', [Org\RoleController::class, 'store']);
        $router->get('/roles/{id}/edit', [Org\RoleController::class, 'edit']);
        $router->post('/roles/{id}', [Org\RoleController::class, 'update']);
        $router->post('/roles/{id}/delete', [Org\RoleController::class, 'destroy']);

        // Settings & customization
        $router->get('/settings', [Org\SettingsController::class, 'index']);
        $router->post('/settings/general', [Org\SettingsController::class, 'updateGeneral']);
        $router->post('/settings/branding', [Org\SettingsController::class, 'updateBranding']);
        $router->post('/settings/menu', [Org\SettingsController::class, 'updateMenu']);
        $router->post('/settings/leads', [Org\SettingsController::class, 'updateLeadSettings']);
        $router->post('/settings/statuses', [Org\SettingsController::class, 'saveStatus']);
        $router->post('/settings/statuses/{id}/delete', [Org\SettingsController::class, 'deleteStatus']);
        $router->post('/settings/statuses/reorder', [Org\SettingsController::class, 'reorderStatuses']);
        $router->post('/settings/sources', [Org\SettingsController::class, 'saveSource']);
        $router->post('/settings/sources/{id}/delete', [Org\SettingsController::class, 'deleteSource']);
        $router->get('/settings/custom-fields', [Org\CustomFieldController::class, 'index']);
        $router->post('/settings/custom-fields', [Org\CustomFieldController::class, 'store']);
        $router->post('/settings/custom-fields/{id}', [Org\CustomFieldController::class, 'update']);
        $router->post('/settings/custom-fields/{id}/delete', [Org\CustomFieldController::class, 'destroy']);
        $router->post('/settings/web-form/regenerate', [Org\WebFormController::class, 'regenerate']);
        $router->get('/settings/data-export', [Org\PrivacyController::class, 'orgExport']);

        // Billing, audit
        $router->get('/billing', [Org\BillingController::class, 'index']);
        $router->post('/billing/request', [Org\BillingController::class, 'requestChange']);
        $router->get('/billing/invoices/{id}', [Org\BillingController::class, 'invoice']);
        $router->get('/audit-log', [Org\AuditController::class, 'index']);

        // Feature modules: one route file each (quotes/invoices, helpdesk, targets, ...)
        foreach (glob(BASE_PATH . '/routes/org/*.php') ?: [] as $moduleRoutes) {
            require $moduleRoutes;
        }
    });

    // Public pages of feature modules (e.g. a client viewing a shared quotation): web/CSRF, no login
    foreach (glob(BASE_PATH . '/routes/public/*.php') ?: [] as $publicRoutes) {
        require $publicRoutes;
    }
});
