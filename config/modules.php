<?php
/**
 * Feature modules (toggled per plan and per organization) and the RBAC permission catalogue.
 * Permissions are synced into the `permissions` table by `php bin/console permissions:sync`
 * (also run automatically by migrations / installer).
 */
return [
    // key => [label, description, core(always on)]
    'features' => [
        'leads'         => ['Leads', 'Lead capture, scoring, follow-ups and conversion', true],
        'contacts'      => ['Contacts', 'Individual contact records', false],
        'companies'     => ['Companies', 'Company / account records', false],
        'customers'     => ['Customers', 'Customer profiles and lifetime value', false],
        'deals'         => ['Deals & Pipelines', 'Kanban sales pipelines and opportunities', false],
        'tasks'         => ['Tasks & Calendar', 'Tasks, reminders, follow-ups and calendar feed', false],
        'products'      => ['Products & Services', 'Catalogue used for lead interest and routing', false],
        'reports'       => ['Reports & Analytics', 'Dashboards, charts and exports', false],
        'automation'    => ['Workflow Automation', 'Visual trigger → action workflows', false],
        'meta_leads'    => ['Facebook & Instagram Leads', 'Meta Lead Ads OAuth, webhooks and sync', false],
        'email'         => ['Email (SMTP)', 'Send and log emails from the CRM', false],
        'whatsapp'      => ['WhatsApp Business', 'WhatsApp Cloud API messaging', false],
        'sms'           => ['SMS Gateway', 'SMS via HTTP gateway or Twilio', false],
        'import_export' => ['Import / Export', 'CSV / Excel import and export', false],
        'api'           => ['REST API', 'API keys and REST endpoints', false],
        'sales_docs'    => ['Quotes & Invoices', 'Quotations, invoices, payments and client share links', false],
        'helpdesk'      => ['Helpdesk & Tickets', 'Customer support tickets with SLA, assignment and replies', false],
        'targets'       => ['Sales Targets', 'Monthly targets per employee with progress tracking', false],
        'campaigns'     => ['Campaigns & Templates', 'Bulk email / WhatsApp / SMS campaigns to segments, reusable templates', false],
        'inbox'         => ['Unified Inbox', 'Every email, WhatsApp and SMS conversation in one place, incl. inbound WhatsApp', false],
        'documents'     => ['Documents & E-Sign', 'Contracts and documents with online client e-signature', false],
        'projects'      => ['Projects', 'Delivery projects with milestones and tasks after a deal is won', false],
        'online_payments' => ['Online Payments', 'Razorpay / Stripe "Pay now" on invoices', false],
        'portal'        => ['Customer Portal', 'Clients sign in with an email link to see their invoices, quotes, tickets and documents', false],
    ],

    // Which feature module gates each permission module (missing = always available)
    'permission_feature' => [
        'leads' => 'leads', 'contacts' => 'contacts', 'companies' => 'companies', 'customers' => 'customers',
        'deals' => 'deals', 'pipelines' => 'deals', 'tasks' => 'tasks', 'products' => 'products',
        'reports' => 'reports', 'automation' => 'automation', 'meta' => 'meta_leads', 'api' => 'api',
        'quotes' => 'sales_docs', 'invoices' => 'sales_docs', 'tickets' => 'helpdesk', 'targets' => 'targets',
        'campaigns' => 'campaigns', 'inbox' => 'inbox', 'documents' => 'documents', 'projects' => 'projects',
        'payments' => 'online_payments', 'portal' => 'portal',
    ],

    // module => [label, [actions]]
    'permissions' => [
        'dashboard'    => ['Dashboard', ['view']],
        'leads'        => ['Leads', ['view', 'create', 'edit', 'delete', 'export', 'import', 'assign']],
        'contacts'     => ['Contacts', ['view', 'create', 'edit', 'delete', 'export', 'import']],
        'companies'    => ['Companies', ['view', 'create', 'edit', 'delete', 'export']],
        'customers'    => ['Customers', ['view', 'create', 'edit', 'delete', 'export']],
        'deals'        => ['Deals', ['view', 'create', 'edit', 'delete', 'export', 'assign']],
        'pipelines'    => ['Pipelines', ['manage']],
        'tasks'        => ['Tasks', ['view', 'create', 'edit', 'delete', 'assign']],
        'products'     => ['Products', ['view', 'create', 'edit', 'delete']],
        'quotes'       => ['Quotations', ['view', 'create', 'edit', 'delete', 'send']],
        'invoices'     => ['Invoices & Payments', ['view', 'create', 'edit', 'delete', 'send']],
        'tickets'      => ['Support Tickets', ['view', 'create', 'edit', 'delete', 'assign']],
        'targets'      => ['Sales Targets', ['view', 'manage']],
        'campaigns'    => ['Campaigns & Templates', ['view', 'create', 'edit', 'delete', 'send']],
        'inbox'        => ['Unified Inbox', ['view', 'reply']],
        'documents'    => ['Documents & E-Sign', ['view', 'create', 'edit', 'delete', 'send']],
        'projects'     => ['Projects', ['view', 'create', 'edit', 'delete']],
        'payments'     => ['Online Payments', ['manage']],
        'portal'       => ['Customer Portal', ['manage']],
        'reports'      => ['Reports', ['view', 'export']],
        'automation'   => ['Automation', ['view', 'create', 'edit', 'delete']],
        'communication' => ['Communication', ['send']],
        'meta'         => ['Meta Lead Ads', ['view', 'manage']],
        'integrations' => ['Integrations', ['view', 'manage']],
        'users'        => ['Employees', ['view', 'create', 'edit', 'delete']],
        'roles'        => ['Roles & Permissions', ['view', 'manage']],
        'teams'        => ['Teams', ['view', 'manage']],
        'settings'     => ['Settings & Customization', ['manage']],
        'billing'      => ['Billing', ['view']],
        'audit'        => ['Audit Log', ['view']],
        'api'          => ['API Keys', ['manage']],
    ],

    'action_labels' => [
        'view' => 'View', 'create' => 'Create', 'edit' => 'Edit', 'delete' => 'Delete', 'export' => 'Export',
        'import' => 'Import', 'assign' => 'Assign', 'manage' => 'Manage', 'send' => 'Send',
    ],

    // Default roles created for each new organization: slug => [name, scope, is_admin, permissions('*' = all)]
    'default_roles' => [
        'org-admin' => ['Organization Admin', 'all', true, ['*']],
        'sales-manager' => ['Sales Manager', 'team', false, [
            'dashboard.view', 'leads.*', 'contacts.*', 'companies.*', 'customers.*', 'deals.*', 'pipelines.manage',
            'tasks.*', 'products.view', 'reports.*', 'communication.send', 'users.view', 'teams.view', 'meta.view', 'automation.view',
            'quotes.*', 'invoices.*', 'tickets.view', 'targets.*',
            'campaigns.view', 'inbox.*', 'documents.*', 'projects.*',
        ]],
        'sales-executive' => ['Sales Executive', 'own', false, [
            'dashboard.view', 'leads.view', 'leads.create', 'leads.edit', 'contacts.view', 'contacts.create', 'contacts.edit',
            'companies.view', 'customers.view', 'deals.view', 'deals.create', 'deals.edit', 'tasks.view', 'tasks.create', 'tasks.edit',
            'products.view', 'communication.send', 'quotes.view', 'quotes.create', 'quotes.edit', 'quotes.send', 'invoices.view', 'targets.view',
            'inbox.*', 'documents.view', 'documents.create', 'documents.send', 'projects.view',
        ]],
        'marketing-manager' => ['Marketing Manager', 'all', false, [
            'dashboard.view', 'leads.*', 'contacts.view', 'contacts.export', 'reports.*', 'meta.*', 'automation.*',
            'products.*', 'tasks.view', 'tasks.create', 'communication.send', 'integrations.view',
            'campaigns.*', 'inbox.view',
        ]],
        'marketing-executive' => ['Marketing Executive', 'team', false, [
            'dashboard.view', 'leads.view', 'leads.create', 'leads.edit', 'leads.import', 'reports.view', 'meta.view',
            'tasks.view', 'tasks.create', 'products.view',
            'campaigns.view', 'campaigns.create', 'campaigns.edit',
        ]],
        'support-executive' => ['Support Executive', 'own', false, [
            'dashboard.view', 'contacts.view', 'contacts.edit', 'customers.view', 'customers.edit', 'tasks.view',
            'tasks.create', 'tasks.edit', 'leads.view', 'communication.send', 'tickets.*',
            'inbox.*', 'projects.view',
        ]],
    ],
];
