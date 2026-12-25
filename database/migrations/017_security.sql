-- Security hardening (2):
--  * api_keys.scopes: JSON list of allowed scopes (e.g. ["leads:read","deals:write"]); NULL = legacy full access.
--  * super_admins TOTP two-factor authentication: secret encrypted with APP_KEY (Crypto), last accepted
--    30-second step (codes are single-use), HMAC hashes of the one-time recovery codes (JSON list).

ALTER TABLE api_keys ADD COLUMN scopes JSON NULL AFTER key_hash;

ALTER TABLE super_admins
  ADD COLUMN totp_secret VARCHAR(255) NULL AFTER password,
  ADD COLUMN totp_enabled_at DATETIME NULL AFTER totp_secret,
  ADD COLUMN totp_last_step BIGINT UNSIGNED NULL AFTER totp_enabled_at,
  ADD COLUMN totp_recovery_codes TEXT NULL AFTER totp_last_step;
