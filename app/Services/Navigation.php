<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;
use App\Core\Modules;
use App\Core\Settings;

/**
 * Sidebar menus. The organization menu is customisable per organization
 * (hide items, rename labels, reorder) by the super admin or the org admin
 * via organization_settings: menu.hidden, menu.labels, menu.order.
 */
final class Navigation
{
    /** key => [label, icon, url, permission|null, module|null, section] */
    public static function orgItems(): array
    {
        return [
            'dashboard'   => ['Dashboard', 'layout-dashboard', '/dashboard', 'dashboard.view', null, 'main'],
            'inbox'       => ['Inbox', 'inbox', '/inbox', 'inbox.view', 'inbox', 'main'],
            'leads'       => ['Leads', 'users-round', '/leads', 'leads.view', 'leads', 'main'],
            'pipeline'    => ['Pipeline', 'kanban-square', '/deals/board', 'deals.view', 'deals', 'main'],
            'deals'       => ['Deals', 'handshake', '/deals', 'deals.view', 'deals', 'main'],
            'contacts'    => ['Contacts', 'contact', '/contacts', 'contacts.view', 'contacts', 'main'],
            'companies'   => ['Companies', 'building-2', '/companies', 'companies.view', 'companies', 'main'],
            'customers'   => ['Customers', 'badge-check', '/customers', 'customers.view', 'customers', 'main'],
            'quotes'      => ['Quotations', 'file-text', '/quotes', 'quotes.view', 'sales_docs', 'main'],
            'invoices'    => ['Invoices', 'receipt', '/invoices', 'invoices.view', 'sales_docs', 'main'],
            'tasks'       => ['Tasks', 'check-square', '/tasks', 'tasks.view', 'tasks', 'work'],
            'calendar'    => ['Calendar', 'calendar-days', '/calendar', 'tasks.view', 'tasks', 'work'],
            'products'    => ['Products', 'package', '/products', 'products.view', 'products', 'work'],
            'tickets'     => ['Support Tickets', 'life-buoy', '/tickets', 'tickets.view', 'helpdesk', 'work'],
            'targets'     => ['Sales Targets', 'target', '/targets', 'targets.view', 'targets', 'work'],
            'projects'    => ['Projects', 'folder-kanban', '/projects', 'projects.view', 'projects', 'work'],
            'documents'   => ['Documents & E-Sign', 'file-signature', '/documents', 'documents.view', 'documents', 'work'],
            'reports'     => ['Reports', 'bar-chart-3', '/reports', 'reports.view', 'reports', 'work'],
            'meta'        => ['Meta Lead Ads', 'facebook', '/integrations/meta', 'meta.view', 'meta_leads', 'growth'],
            'automation'  => ['Automation', 'zap', '/automation', 'automation.view', 'automation', 'growth'],
            'campaigns'   => ['Campaigns', 'megaphone', '/campaigns', 'campaigns.view', 'campaigns', 'growth'],
            'assignment'  => ['Lead Assignment', 'shuffle', '/assignment-rules', 'leads.assign', 'leads', 'growth'],
            'integrations' => ['Integrations', 'plug', '/integrations', 'integrations.view', null, 'growth'],
            'users'       => ['Employees', 'user-cog', '/users', 'users.view', null, 'admin'],
            'teams'       => ['Teams', 'users', '/teams', 'teams.view', null, 'admin'],
            'roles'       => ['Roles & Permissions', 'shield-check', '/roles', 'roles.view', null, 'admin'],
            'settings'    => ['Settings', 'settings', '/settings', 'settings.manage', null, 'admin'],
            'payments'    => ['Payment Gateways', 'credit-card', '/payment-gateways', 'payments.manage', 'online_payments', 'admin'],
            'portal'      => ['Customer Portal', 'globe', '/portal-settings', 'portal.manage', 'portal', 'admin'],
            'billing'     => ['Billing', 'credit-card', '/billing', 'billing.view', null, 'admin'],
            'audit'       => ['Audit Log', 'scroll-text', '/audit-log', 'audit.view', null, 'admin'],
        ];
    }

    public const SECTIONS = ['main' => 'CRM', 'work' => 'Workspace', 'growth' => 'Growth', 'admin' => 'Administration'];

    /** Items visible to the current user, grouped by section, honouring the org's customization. */
    public static function org(): array
    {
        $hidden = (array) Settings::org('menu.hidden', []);
        $labels = (array) Settings::org('menu.labels', []);
        $order = (array) Settings::org('menu.order', []);
        $items = self::orgItems();
        if ($order) {
            $sorted = [];
            foreach ($order as $k) {
                if (isset($items[$k])) {
                    $sorted[$k] = $items[$k];
                }
            }
            $items = $sorted + $items;
        }
        $out = [];
        foreach ($items as $key => [$label, $icon, $url, $perm, $module]) {
            $section = self::orgItems()[$key][5];
            if (in_array($key, $hidden, true) && $key !== 'dashboard' && $key !== 'settings') {
                continue;
            }
            if ($module && !Modules::enabled($module)) {
                continue;
            }
            if ($perm && !Auth::can($perm)) {
                continue;
            }
            if ($key === 'billing' && !Auth::isOrgAdmin()) {
                continue;
            }
            $out[$section][$key] = ['label' => $labels[$key] ?? $label, 'icon' => $icon, 'url' => $url];
        }
        return $out;
    }

    public static function admin(): array
    {
        return [
            'Platform' => [
                ['Dashboard', 'layout-dashboard', '/admin'],
                ['Organizations', 'building', '/admin/organizations'],
                ['Plans', 'layers', '/admin/plans'],
                ['Subscriptions & Invoices', 'receipt', '/admin/billing'],
                ['Industry Templates', 'layout-template', '/admin/templates'],
            ],
            'Integrations' => [
                ['Meta App & Webhooks', 'facebook', '/admin/meta'],
                ['Integration Health', 'activity', '/admin/integration-health'],
            ],
            'System' => [
                ['Platform Settings', 'settings', '/admin/settings'],
                ['Super Admins', 'shield', '/admin/admins'],
                ['Audit Log', 'scroll-text', '/admin/audit-log'],
                ['System Status', 'server', '/admin/system'],
            ],
        ];
    }
}
