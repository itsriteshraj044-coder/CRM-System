# Architecture

## Stack
Plain PHP 8.2+ (strict types, PSR-4-style autoloader, no Composer), MySQL 5.7+/MariaDB 10.4+ via PDO
(native prepared statements), server-rendered views + vanilla JS (fetch/AJAX), Chart.js and Lucide
vendored in `public/assets/vendor`. Designed for shared hosting: no daemons, no Redis, one cron entry.

## Directory structure
```
public/            web root: index.php, .htaccess, assets (css/js/vendor)
app/Core/          framework: Kernel, Router, Request/Response, DB + QueryBuilder, Model (tenant scoping),
                   Tenant, Auth (2 guards), Session, Csrf, Crypto, Validator, View, Http, RateLimiter,
                   Settings, Modules, Migrator, Seeder, Deferred
app/Middleware/    web(CSRF), auth, guest, admin, perm:, module:, api, throttle:
app/Controllers/   Auth/, Admin/ (super admin), Org/ (tenant CRM), Api/V1Controller, Webhook/MetaWebhookController
app/Services/      LeadService, LeadScoring, AssignmentEngine, Conditions, Automation/{Automation,Actions,Context},
                   Meta/{MetaClient,MetaConnection,LeadIngestor,WebhookProcessor}, Comm/{Mailer,SmtpClient,Channels},
                   Billing/PlanLimits, Templates/TemplateApplier, OrgProvisioner, CustomFields, Notifier, Activity,
                   Audit, Exporter, Uploads, TenantGuard, Navigation, DashboardWidgets, Cron
app/Models/        thin tenant-scoped repositories (Lead, Contact, Deal, ...)
app/Views/         layouts, partials, auth, admin/*, org/*, emails
config/            app.php, modules.php (features + permission catalogue + default roles), industries.php
database/migrations/  ordered SQL files, applied by Migrator (tracked in `migrations`)
routes/            web.php, api.php
cron/cron.php      scheduler entry;  bin/console  CLI;  tests/  in-process HTTP test-suite
storage/           logs, sessions, uploads (outside web root), cache, exports
```

## Multi-tenancy
* Every tenant table has `organization_id` (indexed, FK → organizations, `ON DELETE CASCADE`).
* `Tenant::id()` is set by the `auth` middleware (from the user), the `api` middleware (from the API key),
  or explicitly with `Tenant::run($orgId, fn)` in webhooks/cron. It **throws** when unset → fails closed.
* `Model::query()` always adds `organization_id = Tenant::id()` (and `deleted_at IS NULL` for soft-delete models).
* Client-supplied foreign ids pass through `TenantGuard::id()/ids()` so a record of org A can never reference org B.
* Record-level visibility: roles carry `data_scope` (own/team/all); `Auth::applyScope()` / `canSeeOwner()`.
  Other-tenant or invisible records return **404** (no existence leak).
* Super admins live in a separate table and guard (`super_admins`, `/admin`). An organization admin role
  (`is_admin`) is all-powerful only inside its organization.

## Request flow
`public/index.php → Kernel::handle → Router::match → middleware pipeline → Controller → Response`
then `Deferred::run()` after `fastcgi_finish_request()` (used for webhook processing so Meta gets a fast 200).

## Feature modules & customization
`config/modules.php` defines 15 feature modules. Effective modules = core ∪ plan modules, overridden per
organization by `organization_modules`. Permissions of a disabled module are automatically denied, its routes
return 403 and its menu items disappear. Per-org settings (`organization_settings`) drive branding,
menu (hidden/labels/order), dashboard widgets, limits overrides, fallback owner, web-form key, etc.

## Database (45 tables)
Platform: `super_admins, platform_settings, plans, industry_templates, organizations, organization_settings,
organization_modules, subscriptions, invoices, permissions, migrations, rate_limits, cron_runs, password_resets`.
Tenant: `roles, role_permissions, teams, users, api_keys, lead_sources, lead_statuses, custom_fields`
(entity `lead` = lead custom fields), `products, pipelines, pipeline_stages, companies, contacts, customers,
leads, deals, tasks, activities, notes, attachments, message_logs, integrations, meta_accounts, meta_pages,
meta_forms, meta_webhook_events, meta_lead_sync_logs, meta_api_logs, lead_assignment_rules,
automation_workflows, automation_queue, automation_logs, notifications, audit_logs, privacy_requests`.
Full DDL: `database/migrations/001_core_schema.sql`.

Key constraints: `UNIQUE(organization_id, meta_lead_id)` on leads (duplicate prevention even under races),
`UNIQUE(organization_id, page_id)` on meta_pages, `UNIQUE(workflow_id, dedupe_key)` on automation_logs
(time-based triggers fire once per occurrence).

## Implementation roadmap (status)
| Phase | Scope | Status |
|---|---|---|
| 1 | Architecture, schema, auth, tenant isolation | Done |
| 2 | Super admin dashboard & organization management | Done |
| 3 | Org admin dashboard & RBAC | Done |
| 4 | Leads, contacts, companies, customers, deals | Done |
| 5 | Meta OAuth, pages, forms | Done |
| 6 | Webhooks, sync, reconciliation, assignment | Done |
| 7 | Tasks, workflows, notifications, communication | Done |
| 8 | Industry templates & customization engine | Done |
| 9 | Reports, analytics, subscriptions, billing | Done (manual payment recording; no card gateway) |
| 10 | Security tests, optimization, deployment | Done (98 automated tests); real-Meta App Review is an operator step |

## Known limitations
* Payments are recorded manually by the super admin (invoice → mark paid); no Stripe/Razorpay checkout yet.
* WhatsApp is outbound only (no inbound/delivery-status webhooks); calendar is a read-only ICS feed.
* `.xlsx` import/export uses the built-in `App\Services\Zip` (needs only zlib); no ZIP64/encrypted workbooks.
* Self sign-up (`/register`) is off by default; the super admin enables it and picks the trial plan under Settings → General.
* Lead conversion funnel counts leads at their current status (no status history table).
