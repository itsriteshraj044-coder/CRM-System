<?php
declare(strict_types=1);

namespace App\Services\Meta;

use App\Core\DB;
use App\Core\Logger;
use App\Core\Modules;
use App\Core\Tenant;
use App\Services\Notifier;

/**
 * Meta webhook pipeline:
 *  receive()  → verify X-Hub-Signature-256, persist one meta_webhook_events row per leadgen change, return fast
 *  process()  → resolve the organization(s) that connected the page, fetch the lead via Graph API with THAT
 *               organization's page token, create the lead, assign + notify (LeadIngestor / LeadService)
 *  retryDue() → cron: retry failed/pending events with exponential backoff (max 6 attempts)
 */
final class WebhookProcessor
{
    /** Delay before retry n (after attempt n); MAX_ATTEMPTS attempts = MAX_ATTEMPTS - 1 retries. */
    public const BACKOFF_MINUTES = [1, 5, 30, 120, 360];
    public const MAX_ATTEMPTS = 6;

    public static function verifySignature(string $rawBody, ?string $header): bool
    {
        $secret = MetaClient::appSecret();
        if ($secret === '' || !$header || !str_starts_with($header, 'sha256=')) {
            return false;
        }
        return hash_equals('sha256=' . hash_hmac('sha256', $rawBody, $secret), trim($header));
    }

    /** @return int[] ids of stored events to process */
    public static function store(string $rawBody, bool $signatureValid): array
    {
        $payload = json_decode($rawBody, true);
        $ids = [];
        $now = DB::now();
        $body = mb_substr($rawBody, 0, $signatureValid ? 60000 : 2000);
        if (!$signatureValid || !is_array($payload)) {
            // Unsigned junk is kept small and capped so it cannot be used to fill the database.
            $recent = (int) DB::value("SELECT COUNT(*) FROM meta_webhook_events WHERE status = 'ignored' AND signature_valid = 0 AND received_at >= ?", [gmdate('Y-m-d H:i:s', time() - 3600)]);
            if ($recent >= 200) {
                return [];
            }
            DB::insert('meta_webhook_events', [
                'object' => is_array($payload) ? mb_substr((string) ($payload['object'] ?? ''), 0, 40) : null,
                'payload' => $body, 'signature_valid' => $signatureValid ? 1 : 0, 'status' => 'ignored',
                'error' => $signatureValid ? 'Malformed JSON' : 'Invalid or missing X-Hub-Signature-256', 'received_at' => $now,
            ]);
            return [];
        }
        foreach ((array) ($payload['entry'] ?? []) as $entry) {
            foreach ((array) ($entry['changes'] ?? []) as $change) {
                $field = (string) ($change['field'] ?? '');
                $v = (array) ($change['value'] ?? []);
                $isLead = $field === 'leadgen' && !empty($v['leadgen_id']);
                $ids[] = $id = DB::insert('meta_webhook_events', [
                    'object' => mb_substr((string) ($payload['object'] ?? ''), 0, 40),
                    'field' => mb_substr($field, 0, 40),
                    'page_id' => isset($v['page_id']) ? (string) $v['page_id'] : (isset($entry['id']) ? (string) $entry['id'] : null),
                    'form_id' => isset($v['form_id']) ? (string) $v['form_id'] : null,
                    'leadgen_id' => isset($v['leadgen_id']) ? (string) $v['leadgen_id'] : null,
                    'payload' => json_encode(['object' => $payload['object'] ?? null, 'entry_id' => $entry['id'] ?? null, 'time' => $entry['time'] ?? null, 'change' => $change]),
                    'signature_valid' => 1, 'status' => $isLead ? 'pending' : 'ignored', 'error' => $isLead ? null : "Unsupported field '$field'",
                    'received_at' => $now,
                ]);
                if (!$isLead) {
                    array_pop($ids);
                }
            }
        }
        return $ids;
    }

    /** Process one stored event (idempotent, safe to retry). */
    public static function process(int $eventId): string
    {
        $claimed = DB::query(
            "UPDATE meta_webhook_events SET status = 'processing', attempts = attempts + 1 WHERE id = ? AND status IN ('pending','failed') AND attempts < ?",
            [$eventId, self::MAX_ATTEMPTS]
        )->rowCount();
        if (!$claimed) {
            return 'skipped';
        }
        $ev = DB::first('SELECT * FROM meta_webhook_events WHERE id = ?', [$eventId]);
        $pages = DB::select(
            "SELECT p.*, o.status AS org_status FROM meta_pages p JOIN organizations o ON o.id = p.organization_id AND o.deleted_at IS NULL
             WHERE p.page_id = ? AND p.is_selected = 1 AND p.status <> 'disconnected'",
            [(string) $ev['page_id']]
        );
        if (!$pages) {
            self::finish($eventId, 'ignored', 'No organization has connected Facebook Page ' . $ev['page_id'], null);
            return 'ignored';
        }

        $errors = [];
        $transient = false;
        $orgFirst = null;
        $results = [];
        foreach ($pages as $page) {
            $orgFirst ??= (int) $page['organization_id'];
            if (!in_array($page['org_status'], ['active', 'trial'], true)) {
                $results[] = 'org ' . $page['organization_id'] . ' inactive';
                continue;
            }
            try {
                $res = Tenant::run((int) $page['organization_id'], function () use ($page, $ev) {
                    if (!Modules::enabled('meta_leads')) {
                        return ['status' => 'skipped', 'message' => 'Meta Leads module disabled'];
                    }
                    // Dedupe before calling the Graph API
                    $exists = DB::value('SELECT id FROM leads WHERE organization_id = ? AND meta_lead_id = ?', [Tenant::id(), $ev['leadgen_id']]);
                    if ($exists) {
                        LeadIngestor::log($page, null, (string) $ev['leadgen_id'], (int) $exists, 'webhook', 'duplicate', 'Duplicate webhook delivery');
                        return ['status' => 'duplicate', 'message' => 'Duplicate'];
                    }
                    try {
                        $data = MetaClient::lead((string) $ev['leadgen_id'], LeadIngestor::pageToken($page));
                    } catch (MetaApiException $e) {
                        self::pageError($page, $e);
                        LeadIngestor::log($page, null, (string) $ev['leadgen_id'], null, 'webhook', 'failed', 'Graph API: ' . $e->getMessage());
                        throw $e;
                    }
                    $data['form_id'] ??= $ev['form_id'];
                    return LeadIngestor::ingest($page, $data, 'webhook');
                });
                $results[] = $res['status'];
            } catch (MetaApiException $e) {
                $errors[(int) $page['organization_id']] = $e->getMessage();
                $transient = $transient || !$e->isPermanent();
            } catch (\Throwable $e) {
                Logger::exception($e, 'meta');
                $errors[(int) $page['organization_id']] = $e->getMessage();
                $transient = true;
            }
        }

        if ($errors) {
            $attempts = (int) $ev['attempts'];
            $retry = $transient && $attempts < self::MAX_ATTEMPTS;
            $next = $retry ? gmdate('Y-m-d H:i:s', time() + 60 * self::BACKOFF_MINUTES[min($attempts, count(self::BACKOFF_MINUTES)) - 1]) : null;
            // The event row is visible to $orgFirst only: never show it another organization's error text
            // (each organization has its own detailed entry in meta_lead_sync_logs).
            $msg = isset($errors[$orgFirst]) ? $errors[$orgFirst] : 'Processed for this workspace';
            $others = count(array_diff_key($errors, [$orgFirst => 1]));
            $msg .= $others ? " (also failed for $others other connected workspace(s))" : '';
            self::finish($eventId, 'failed', $msg . ($retry ? '' : ' (no more retries)'), $orgFirst, $next);
            return 'failed';
        }
        $status = in_array('synced', $results, true) ? 'processed' : (in_array('duplicate', $results, true) ? 'duplicate' : 'processed');
        self::finish($eventId, $status, implode(', ', $results), $orgFirst);
        return $status;
    }

    private static function finish(int $id, string $status, ?string $msg, ?int $orgId, ?string $nextAttempt = null): void
    {
        DB::update('meta_webhook_events', [
            'status' => $status, 'error' => $msg ? mb_substr($msg, 0, 1000) : null, 'organization_id' => $orgId,
            'next_attempt_at' => $nextAttempt, 'processed_at' => in_array($status, ['processed', 'duplicate', 'ignored'], true) ? DB::now() : null,
        ], ['id' => $id]);
    }

    /** Record a page-level Graph error; token errors flag the page and notify org admins (once). */
    public static function pageError(array $page, MetaApiException $e): void
    {
        $wasOk = $page['status'] !== 'error';
        DB::update('meta_pages', ['last_error' => mb_substr($e->getMessage(), 0, 1000), 'status' => $e->needsReauth() || $e->isPermission() ? 'error' : $page['status'], 'updated_at' => DB::now()], ['id' => $page['id']]);
        if (($e->needsReauth() || $e->isPermission()) && $wasOk) {
            DB::update('meta_accounts', ['status' => $e->needsReauth() ? 'expired' : 'error', 'last_error' => mb_substr($e->getMessage(), 0, 1000), 'updated_at' => DB::now()], ['id' => $page['meta_account_id']]);
            Notifier::notifyAdmins('meta.reauth', 'Reconnect Facebook to keep receiving leads', 'The connection to Page "' . $page['name'] . '" failed: ' . $e->getMessage() . '. Open Integrations → Facebook & Instagram Leads and click Reconnect.', '/integrations/meta');
        }
    }

    /** Cron: retry failed events whose backoff elapsed, and pick up pending events older than 2 minutes (missed deferred run). */
    public static function retryDue(int $limit = 100): array
    {
        $ids = DB::column(
            "SELECT id FROM meta_webhook_events
             WHERE (status = 'failed' AND next_attempt_at IS NOT NULL AND next_attempt_at <= UTC_TIMESTAMP() AND attempts < ?)
                OR (status = 'pending' AND received_at <= ?)
                OR (status = 'processing' AND received_at <= ?)
             ORDER BY id LIMIT " . (int) $limit,
            [self::MAX_ATTEMPTS, gmdate('Y-m-d H:i:s', time() - 120), gmdate('Y-m-d H:i:s', time() - 900)]
        );
        $out = ['processed' => 0, 'failed' => 0];
        foreach ($ids as $id) {
            // stuck "processing" rows (crashed worker) are reset to failed first
            DB::query("UPDATE meta_webhook_events SET status = 'failed' WHERE id = ? AND status = 'processing'", [$id]);
            // A worker died on the last allowed attempt: say so instead of leaving a stale error / retry time.
            DB::query(
                "UPDATE meta_webhook_events SET next_attempt_at = NULL, error = 'Interrupted on the final attempt - no retries left. Use Retry in Integration health.'
                 WHERE id = ? AND status = 'failed' AND attempts >= ?",
                [$id, self::MAX_ATTEMPTS]
            );
            $r = self::process((int) $id);
            $out[$r === 'failed' ? 'failed' : 'processed']++;
        }
        return $out;
    }
}
