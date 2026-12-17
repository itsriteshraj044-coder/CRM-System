# Deploying on Hostinger (shared hosting or VPS)

Requirements: PHP 8.2+ with `pdo_mysql`, `openssl`, `curl`, `mbstring`, `fileinfo` (all enabled by default
on Hostinger), a MySQL/MariaDB database from hPanel, SSL enabled. `zip` is not needed (Excel files are handled by a built-in zip reader/writer that uses zlib).

## 1. Create the database
hPanel → **Databases → MySQL Databases** → create database + user (note host, name, user, password).
Host is usually `localhost`.

## 2. Upload the code
Upload the project (everything except `.tools/`, `tests/`, `.env`) to `public_html/` (or a subdomain folder).

Two supported layouts:

- **Simple (default):** upload everything into `public_html/`. The root `.htaccess` routes every request to
  `public/` and blocks direct access to `app/`, `config/`, `storage/`, `database/`, `.env`, etc.
- **Hardened:** upload the project one level above `public_html` and point the domain's document root at the
  `public/` folder (hPanel → Websites → Advanced → change root directory, or symlink `public_html` → `crm/public`).

Make `storage/` writable (755 is usually enough on Hostinger).

## 3. Enable HTTPS
hPanel → **Security → SSL** → install the free certificate and enable *Force HTTPS*.
HTTPS is mandatory for Meta webhooks and Facebook Login.

## 4. Run the installer
Open `https://your-domain/install`. It checks requirements, connects to the database, creates all tables,
seeds plans + 12 industry templates, creates the first super admin and writes `.env`
(including a random `APP_KEY` and `CRON_KEY`). After installation `/install` is disabled.

> **Back up `.env`.** `APP_KEY` decrypts every stored token and secret. Changing or losing it forces every
> organization to reconnect Facebook/WhatsApp/SMTP.

If the installer cannot write `.env`, it shows the content to paste into the file manually.

## 5. Cron job (required)
hPanel → **Advanced → Cron Jobs** → *Custom*: every 5 minutes

```
/usr/bin/php /home/<USER>/domains/<DOMAIN>/public_html/cron/cron.php
```

(If only URL crons are available: `https://<DOMAIN>/cron/run?key=<CRON_KEY from .env>`.)

The scheduler handles: webhook retries (1 min), automation queue & time-based triggers (1 min), task
reminders & overdue alerts (1 min), Meta lead reconciliation (15 min), Meta token health (daily),
trial/subscription expiry & suspension (hourly), log cleanup (daily). Check *Super Admin → System Status*.

## 6. Configure the platform
1. *Super Admin → Platform Settings*: name, logo, favicon, colour; **Mail** (Hostinger SMTP:
   `smtp.hostinger.com`, port 465 SSL or 587 TLS, your mailbox credentials) → *Send test*.
2. *Super Admin → Meta App & Webhooks*: follow [META_SETUP.md](META_SETUP.md).
3. *Plans* and *Industry Templates*: adjust prices, limits and modules.
4. *Organizations → New organization*: choose plan + template, create the org admin.

## Updating
**Recommended:** automatic deploy from GitHub. Every push to `main` is tested, uploaded over FTP and migrated (see [AUTO_DEPLOY.md](AUTO_DEPLOY.md)).

Manual update: upload the new files (keep `.env` and `storage/`). The cron job applies pending migrations on its next run, or use *Super Admin → System Status → Run migrations* (or `php bin/console migrate` over SSH).

## Troubleshooting
- Blank page / 500: set `APP_DEBUG=true` temporarily and check `storage/logs/`.
- `Authorization` header missing for the API: the provided `.htaccess` forwards it; on Nginx add
  `fastcgi_param HTTP_AUTHORIZATION $http_authorization;`.
- Webhook not verified: the callback URL must be HTTPS and publicly reachable; verify token must match.
