# Security & privacy controls

| Control | Implementation |
|---|---|
| SQL injection | PDO with native prepared statements everywhere; identifiers validated by `DB::ident()` |
| XSS | All output through `e()` (htmlspecialchars, UTF-8); JSON for JS via `json_attr()`; uploaded SVGs with scripts rejected; media served with a sandbox CSP |
| CSRF | Per-session token on every state-changing web request (`web` middleware); AJAX sends `X-CSRF-Token` |
| Passwords | `password_hash()` (bcrypt/argon per PHP default) with rehash on login; minimum strength rule |
| Sessions | HttpOnly, SameSite=Lax, Secure on HTTPS, strict mode, regenerated on login, idle timeout; `auth_version` invalidates sessions on password change / deactivation |
| Brute force | Login throttling per email+IP (5 / 15 min), route throttles, API 120 req/min per key, webhook rate limit |
| Tenant isolation | Mandatory tenant context, auto-scoped models, `TenantGuard` for foreign ids, 404 on other-tenant ids (tested) |
| RBAC | Permission matrix per role, module gating, data scopes own/team/all; super admin is a separate guard/table. Linked records (deal → lead, task → record, automation test subject) must be inside the user's data scope (`TenantGuard::visibleId`). Only org admins change an admin's email/password/status and only the owner changes the owner's; non-admin role managers cannot edit their own role or grant permissions they do not hold |
| Secrets | Meta/WhatsApp/SMS/SMTP credentials and tokens encrypted with AES-256-GCM (`APP_KEY` from `.env`, never in DB); masked in UI; redacted from logs |
| Meta | Webhook `X-Hub-Signature-256` HMAC verification, verify-token challenge, `appsecret_proof` on every Graph call, OAuth `state` bound to session+org, least-privilege scopes |
| API | Bearer API keys stored as HMAC hashes, shown once, revocable, expiry support, scoped to the key owner's permissions |
| Uploads | Size limit, extension whitelist, real MIME check (finfo), random filenames, stored outside web root, permission-checked downloads, plan storage limits |
| Outbound webhooks | Only http(s) to public IPv4/IPv6 addresses (private, loopback, link-local, CGNAT, unique-local, IPv4-mapped all refused); the connection is pinned to the validated IP (`CURLOPT_RESOLVE`) so DNS rebinding cannot redirect it; no redirects followed. Same guard for custom SMS gateways |
| Stored custom fields | Values from imports, Meta forms and web forms are coerced to the field type (`CustomFields::sanitize`); every display path escapes, and URL fields link only for http(s) |
| Redirects | "Return to" parameters accept local paths only; Referer-based back-links must match `APP_URL` exactly (no look-alike hosts) |
| CSV injection | Export cells beginning with `= + - @` are escaped |
| Headers | `X-Content-Type-Options`, `X-Frame-Options`, `Referrer-Policy`, `Permissions-Policy`, HSTS on HTTPS |
| Audit | `audit_logs` for logins, settings, CRUD, assignments, exports, impersonation, Meta changes |
| Filesystem | `.htaccess` denies `app/ config/ storage/ database/ .env …`; `.env` written with 0600 |

## GDPR features
* Consent fields on leads/contacts (`consent_marketing`, `consent_at`, `consent_source`); Meta disclaimers captured.
* Per-subject **data export** (JSON) and **erasure** (anonymisation + deletion of notes, files, message bodies),
  each recorded in `privacy_requests`.
* Organization-wide data export for portability.
* Retention: automatic cleanup of API logs (30 d), processed webhook payloads (90 d), read notifications (120 d).

## Hardening added after 1.0
- **Installer lock:** `/install` is refused when `.env` already has an `APP_KEY` or the target database already contains super admins.
- **RBAC ceilings:** non-admins can only assign roles whose permissions and data scope do not exceed their own, cannot change the credentials/status of stronger users, and cannot move themselves between teams. Own-scope users always own the records they create.
- **Data scope everywhere:** related lists, duplicate checks, API dedupe responses and deal prefills only show records the user may see (no existence leaks).
- **API key scopes:** keys can be read-only or limited to specific modules (`leads:write`, …); legacy keys keep full access. Invalid keys are rate limited per IP.
- **Super admin 2FA:** optional TOTP (RFC 6238, ±1 step, single use per step) with 10 hashed recovery codes; reset only via `php bin/console admin:2fa-reset <email>`.
- **Sessions:** idle timeout plus an absolute lifetime (`SESSION_ABSOLUTE_HOURS`, default 12) for staff and super admins; customer-portal sessions are separate (12h) and never grant CRM access.
- **Login:** per-account failure limit across IPs and constant-time checks for unknown emails.
- **Content-Security-Policy** on every HTML response (controllers that set their own CSP, e.g. `/media`, keep it).
- **Uploads:** branding accepts PNG/JPG/WebP/ICO only (no SVG); stored signatures are validated PNGs served only through access-checked routes.
- **Exports:** CSV/XLSX cells (headers too) that could be read as formulas are neutralised.
- **Outbound:** tenant SMTP servers must be public hosts on mail ports and never receive credentials without TLS; automation webhooks send an allow-listed payload.
- **Webhooks:** Meta/WhatsApp (`X-Hub-Signature-256`), Razorpay (`X-Razorpay-Signature`), Stripe (`Stripe-Signature`, 5-min tolerance) and Twilio (`X-Twilio-Signature`) are verified on the raw request before anything is stored; per-org webhook keys are unguessable.
- **Deploy:** FTPS with certificate-chain verification, atomic (temp-file + rename) uploads, and migrations that only run once the upload is complete (`.deploy-manifest`), serialized by a database lock. The cron key is sent in the `X-Cron-Key` header.
