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
