# NexaCRM — Multi-tenant SaaS CRM with Meta Lead Ads automation

A complete, white-label, multi-tenant CRM platform written in **plain PHP 8.2+ / MySQL (PDO)** with
**no Composer, no build step and no external database service**. It runs on standard shared hosting
(Hostinger) or any VPS, using the hosting provider's own MySQL/MariaDB database.

One **Super Admin** runs the platform and creates independent **organizations** (agencies, real-estate
firms, institutes, dealerships, clinics…). Every organization gets its own CRM — leads, contacts,
companies, customers, deals, pipelines, tasks, automation, reports, integrations, branding and users —
strictly isolated by `organization_id`.

## Highlights

| Area | What you get |
|---|---|
| **Meta Lead Ads** | Per-organization Facebook Login (OAuth), page selection, automatic `leadgen` webhook subscription, signed webhooks (`X-Hub-Signature-256`), lead fetch with the org's own page token, duplicate prevention, field mapping, assignment, notifications, retry with backoff, cron reconciliation, manual “Sync now”, token health checks, sync dashboard & logs |
| **Leads** | Manual / CSV & Excel import / API / web form / Meta capture, scoring (hot/warm/cold), priorities, custom statuses & sources, follow-ups, call/email/WhatsApp/SMS history, notes, files, duplicate detection + merge, bulk actions, Kanban, conversion to contact/company/customer/deal, export |
| **Sales** | Multiple pipelines, drag-and-drop deal board, probabilities, expected close, won/lost, pipeline value |
| **CRM records** | Contacts, companies, customers (lifetime value, history, categories), custom fields on every entity |
| **Work** | Tasks (types, priorities, reminders, overdue alerts), calendar + ICS subscription feed |
| **Automation** | Visual workflow builder: 13 triggers (incl. *not contacted in X minutes*, *follow-up due*), conditions, 13 actions (assign, notify, email, WhatsApp, SMS, task, update, note, convert, webhook, wait) |
| **Assignment** | Rule engine by source, platform, campaign, form, page, location, product…: round-robin, team round-robin, least-loaded, specific user, manual, fallback owner |
| **Communication** | SMTP email, WhatsApp Business Cloud API, SMS (Twilio or any HTTP gateway), in-app + email notifications |
| **Industries** | 12 editable templates (Real Estate, Education, Digital Marketing, Automobile, Finance & Loan, Healthcare, E-commerce, Travel, Insurance, Recruitment, B2B, IT/Software) with statuses, sources, pipelines, custom fields, products, widgets, workflows, reports |
| **Customization** | Per-org modules, limits, branding (logo, favicon, brand colour, CRM name), sidebar menu (hide/rename/reorder), dashboard widgets — all without code changes |
| **RBAC** | 6 default roles + custom roles, permission matrix (view/create/edit/delete/export/import/assign/manage), data scope own/team/all, teams |
| **Reports** | Sources, Facebook vs Instagram, campaigns, forms, employee performance, funnel, lost reasons, pipeline value, revenue, follow-up performance; daily/weekly/monthly; CSV & Excel (.xlsx) export |
| **SaaS billing** | Plans (monthly/yearly prices, trial days, user/lead/storage/page/workflow/pipeline limits, modules), subscriptions, invoices, trial/past-due/suspension automation |
| **Platform** | REST API v1 with API keys, GDPR export/erasure + consent tracking, audit logs, rate limiting, light/dark mode, responsive UI |

## Quick start (local)

```bash
cp .env.example .env            # set DB_* for a local MySQL/MariaDB
php bin/console key:generate    # paste into APP_KEY
php bin/console migrate && php bin/console seed
CRM_ADMIN_PASSWORD='ChangeMe123' php bin/console admin:create you@example.com "Your Name"
# set APP_INSTALLED=true in .env, then:
php -S 127.0.0.1:8080 -t public bin/dev-router.php
```

Open `http://127.0.0.1:8080/admin/login`, create an organization, then sign in at `/login` as its admin.

Or skip the CLI entirely: upload, open `/install` and use the web installer.

## Tests

```bash
CRM_TEST_DB=crm_test php tests/run.php          # whole suite (rebuilds the test DB each run)
CRM_TEST_DB=crm_test php tests/run.php MetaTest # filter by file / test name
```

98 end-to-end tests drive the real HTTP kernel (routing, middleware, CSRF, sessions, views) against
MySQL, including a faked Graph API for the complete Meta flow.

## Documentation

- [docs/DEPLOY_HOSTINGER.md](docs/DEPLOY_HOSTINGER.md) — upload, database, installer, SSL, cron
- [docs/AUTO_DEPLOY.md](docs/AUTO_DEPLOY.md) — automatic deploy GitHub → Hostinger (tests, FTP upload, migrations)
- [docs/META_SETUP.md](docs/META_SETUP.md) — Meta App, permissions, webhooks, App Review
- [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md) — structure, tenancy, request flow, schema, roadmap
- [docs/SECURITY.md](docs/SECURITY.md) — security controls and GDPR features
- [docs/API.md](docs/API.md) — REST API reference
