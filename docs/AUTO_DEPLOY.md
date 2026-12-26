# Automatic deploy: GitHub → Hostinger

Every push to `main` runs `.github/workflows/deploy.yml`:

1. **Tests:** a PHP syntax check plus the full test suite against MySQL 8. If anything fails, nothing is uploaded.
2. **Upload:** the application is uploaded to `public_html` over FTP(S) (`deploy/ftp-deploy.sh`).
   - The upload is incremental: only changed files are sent.
   - Files deleted from the repository are deleted on the server only if an earlier deploy uploaded them.
   - `.env`, `storage/` data (logs, sessions, uploads, exports) and `public/uploads/` are never touched.
   - `tests/`, `.tools/`, `deploy/` and `.github/` are not uploaded.
3. **Database:** new migrations (`database/migrations/*`) are applied on the server.
   - The workflow calls `https://<domain>/cron/run?key=<CRON_KEY>` right after the upload.
   - Every regular cron run also applies them, so they are applied within 5 minutes even without the
     `CRON_KEY` secret.
   - A migration that has already been deployed must never be edited or deleted. The workflow refuses such
     pushes; add a new numbered file instead.

FTP is used because it works on every Hostinger plan. SSH and hPanel Git are not needed.

## One-time setup

### 1. Hostinger
1. **Database:** hPanel → *Databases → MySQL Databases* → create a database and a user. Note the name, user
   and password.
2. **FTP account:** hPanel → *Files → FTP Accounts*. Note the hostname/IP, the username and the password
   (reset it if you don't know it).
3. **SSL:** hPanel → *Security → SSL* → install the free certificate and enable *Force HTTPS*.

### 2. GitHub
Go to the repository → *Settings → Secrets and variables → Actions*.

| Name | Type | Value |
|---|---|---|
| `FTP_SERVER` | secret | FTP hostname or IP from hPanel (e.g. `ftp.yourdomain.com` or `123.45.67.89`) |
| `FTP_USERNAME` | secret | FTP username (e.g. `u123456789` or `u123456789.yourdomain.com`) |
| `FTP_PASSWORD` | secret | FTP password |
| `FTP_SERVER_DIR` | variable | Path from the FTP login folder to the site folder, e.g. `domains/yourdomain.com/public_html/`. Leave it empty if the FTP account opens directly in `public_html`. |
| `FTP_PROTOCOL` | variable (optional) | `ftps` (default). Set it to `ftp` only if the TLS connection fails. |
| `APP_URL` | variable (optional) | `https://yourdomain.com` |
| `CRON_KEY` | secret (optional) | The `CRON_KEY` value from the server's `.env` (created by the installer) |

The workflow stops with a clear error if the folder is wrong. For example, if the FTP login opens the account
home folder, it asks you to set `FTP_SERVER_DIR`.

### 3. First deploy
1. Push to `main`, or open *Actions → Test & deploy to Hostinger (FTP) → Run workflow*.
   - The first upload sends every file and takes a few minutes.
2. Open `https://yourdomain.com/install` and run the installer.
   - Enter the database details from step 1.
   - The installer creates all tables, creates the super admin and writes `.env` (with `APP_KEY` and
     `CRON_KEY`).
   - **Download or copy `.env` and keep it safe.** `APP_KEY` decrypts all stored tokens.
3. Add the cron job: hPanel → *Advanced → Cron Jobs*, every 5 minutes:
   `/usr/bin/php /home/<USER>/domains/<DOMAIN>/public_html/cron/cron.php`
4. Optional: add the `APP_URL` variable and the `CRON_KEY` secret (from `.env`), so migrations run right after
   each deploy.

After this, every push to `main` goes live automatically. Check progress on the repository's **Actions** tab.
Applied migrations appear under *Super Admin → System Status* (cron runs, task `migrate`).

## Troubleshooting
- **`FTP connection failed`:** check the host, username and password. On a TLS error, first check the FTP host; `FTP_TLS_VERIFY=off` (repository variable) disables certificate checks as a last resort. Avoid `FTP_PROTOCOL=ftp`: it sends the password in clear text.
- **Site shows the wrong folder or a 404 after deploy:** `FTP_SERVER_DIR` must point at the site's
  `public_html`.
- **Migration failed:** the workflow fails and the error is logged in `storage/logs/` and in *System Status*.
  Fix it with a new migration and push again. Hostinger's daily backups (hPanel → *Backups*) can restore the
  database.
