<?php
declare(strict_types=1);

namespace App\Services\Meta;

use App\Core\Auth;
use App\Core\Crypto;
use App\Core\DB;
use App\Core\Tenant;
use App\Services\Audit;
use App\Services\Billing\PlanLimits;
use App\Services\Notifier;

/**
 * Organization-level Meta connection management (always for the CURRENT tenant):
 * store the OAuth result, select pages, subscribe webhooks, sync forms, reconcile leads, monitor tokens.
 */
final class MetaConnection
{
    /** Save/refresh account + its pages after a successful OAuth callback. Returns the account id. */
    public static function saveAuthorization(string $code): int
    {
        $token = MetaClient::exchangeCode($code);
        $me = MetaClient::me($token['access_token']);
        $scopes = MetaClient::grantedScopes($token['access_token']);
        $orgId = Tenant::id();
        $now = DB::now();
        $existing = DB::first('SELECT id FROM meta_accounts WHERE organization_id = ? AND fb_user_id = ?', [$orgId, (string) $me['id']]);
        $data = [
            'fb_user_name' => mb_substr((string) ($me['name'] ?? ''), 0, 190), 'access_token' => Crypto::encrypt($token['access_token']),
            'token_expires_at' => $token['expires_at'], 'scopes' => mb_substr(implode(',', $scopes), 0, 1000), 'status' => 'active',
            'last_checked_at' => $now, 'last_error' => null, 'connected_by' => Auth::id(), 'updated_at' => $now,
        ];
        if ($existing) {
            DB::update('meta_accounts', $data, ['id' => $existing['id'], 'organization_id' => $orgId]);
            $accountId = (int) $existing['id'];
        } else {
            $accountId = DB::insert('meta_accounts', $data + ['organization_id' => $orgId, 'fb_user_id' => (string) $me['id'], 'created_at' => $now]);
        }
        self::refreshPages($accountId);
        Audit::log('meta.connected', 'meta_account', $accountId, 'Connected Facebook account ' . ($me['name'] ?? ''), ['scopes' => $scopes]);
        return $accountId;
    }

    /** Pull the account's pages (with fresh page tokens) into meta_pages. */
    public static function refreshPages(int $accountId): int
    {
        $acc = self::account($accountId);
        $pages = MetaClient::pages((string) Crypto::decrypt($acc['access_token']));
        $now = DB::now();
        $count = 0;
        foreach ($pages as $p) {
            if (empty($p['id']) || empty($p['access_token'])) {
                continue;
            }
            $row = [
                'meta_account_id' => $accountId, 'name' => mb_substr((string) ($p['name'] ?? $p['id']), 0, 255), 'category' => mb_substr((string) ($p['category'] ?? ''), 0, 190),
                'picture_url' => mb_substr((string) ($p['picture']['data']['url'] ?? ''), 0, 1000) ?: null, 'access_token' => Crypto::encrypt((string) $p['access_token']),
                'instagram_account_id' => $p['instagram_business_account']['id'] ?? null, 'instagram_username' => $p['instagram_business_account']['username'] ?? null,
                'updated_at' => $now,
            ];
            $existing = DB::first('SELECT id, status FROM meta_pages WHERE organization_id = ? AND page_id = ?', [Tenant::id(), (string) $p['id']]);
            if ($existing) {
                $row['status'] = $existing['status'] === 'disconnected' ? 'disconnected' : 'active';
                $row['last_error'] = null;
                DB::update('meta_pages', $row, ['id' => $existing['id'], 'organization_id' => Tenant::id()]);
            } else {
                DB::insert('meta_pages', $row + ['organization_id' => Tenant::id(), 'page_id' => (string) $p['id'], 'status' => 'active', 'created_at' => $now]);
            }
            $count++;
        }
        return $count;
    }

    /**
     * Apply the page selection: subscribe newly selected pages to the leadgen webhook and sync their forms;
     * unsubscribe deselected pages. Returns messages per page.
     */
    public static function selectPages(array $pageRowIds): array
    {
        $orgId = Tenant::id();
        $selected = array_map('intval', $pageRowIds);
        $limit = PlanLimits::limit('meta_pages');
        if ($limit !== null && count($selected) > $limit) {
            throw new \App\Core\HttpException(403, "Your plan allows up to $limit connected Facebook pages.");
        }
        $messages = [];
        foreach (DB::select("SELECT * FROM meta_pages WHERE organization_id = ? AND status <> 'disconnected'", [$orgId]) as $page) {
            $want = in_array((int) $page['id'], $selected, true);
            if ($want && (!(int) $page['is_selected'] || !(int) $page['is_subscribed'])) {
                try {
                    $token = LeadIngestor::pageToken($page);
                    $ok = MetaClient::subscribePage($page['page_id'], $token);
                    DB::update('meta_pages', ['is_selected' => 1, 'is_subscribed' => $ok ? 1 : 0, 'subscribed_at' => DB::now(), 'status' => 'active', 'last_error' => $ok ? null : 'Subscription not confirmed by Meta', 'updated_at' => DB::now()], ['id' => $page['id']]);
                    $n = self::syncForms((int) $page['id']);
                    $messages[] = "{$page['name']}: connected, $n form(s) found";
                } catch (MetaApiException $e) {
                    DB::update('meta_pages', ['is_selected' => 1, 'is_subscribed' => 0, 'last_error' => mb_substr($e->getMessage(), 0, 1000), 'updated_at' => DB::now()], ['id' => $page['id']]);
                    $messages[] = "{$page['name']}: " . $e->getMessage();
                }
            } elseif (!$want && (int) $page['is_selected']) {
                try {
                    MetaClient::unsubscribePage($page['page_id'], LeadIngestor::pageToken($page));
                } catch (MetaApiException) {
                    // page may already be gone; deselect anyway
                }
                DB::update('meta_pages', ['is_selected' => 0, 'is_subscribed' => 0, 'updated_at' => DB::now()], ['id' => $page['id']]);
                $messages[] = "{$page['name']}: disconnected";
            }
        }
        Audit::log('meta.pages_selected', 'meta_page', null, 'Updated connected Facebook pages', ['page_row_ids' => $selected]);
        return $messages;
    }

    /** Fetch lead forms of a page into meta_forms (new forms enabled by default). */
    public static function syncForms(int $pageRowId): int
    {
        $page = DB::first('SELECT * FROM meta_pages WHERE id = ? AND organization_id = ?', [$pageRowId, Tenant::id()]) ?? throw new \App\Core\HttpException(404);
        $forms = MetaClient::forms($page['page_id'], LeadIngestor::pageToken($page));
        $now = DB::now();
        foreach ($forms as $f) {
            $questions = array_map(fn ($q) => ['key' => $q['key'] ?? '', 'label' => $q['label'] ?? ($q['key'] ?? ''), 'type' => $q['type'] ?? ''], (array) ($f['questions'] ?? []));
            $existing = DB::value('SELECT id FROM meta_forms WHERE organization_id = ? AND form_id = ?', [Tenant::id(), (string) $f['id']]);
            $row = ['meta_page_id' => $pageRowId, 'name' => mb_substr((string) ($f['name'] ?? $f['id']), 0, 255), 'meta_status' => $f['status'] ?? null, 'locale' => $f['locale'] ?? null, 'questions' => $questions, 'updated_at' => $now];
            if ($existing) {
                DB::update('meta_forms', $row, ['id' => $existing, 'organization_id' => Tenant::id()]);
            } else {
                DB::insert('meta_forms', $row + ['organization_id' => Tenant::id(), 'form_id' => (string) $f['id'], 'is_enabled' => 1, 'created_at' => $now]);
            }
        }
        DB::update('meta_pages', ['last_synced_at' => $now], ['id' => $pageRowId]);
        return count($forms);
    }

    /**
     * Reconciliation: fetch leads created since $sinceUnix for every enabled form of selected pages
     * and ingest the ones missing from the CRM (missed webhooks). Returns counters.
     */
    public static function reconcile(?int $sinceUnix = null, string $channel = 'reconcile'): array
    {
        $stats = ['forms' => 0, 'fetched' => 0, 'created' => 0, 'duplicates' => 0, 'skipped' => 0, 'errors' => []];
        $pages = DB::select("SELECT * FROM meta_pages WHERE organization_id = ? AND is_selected = 1 AND status <> 'disconnected'", [Tenant::id()]);
        foreach ($pages as $page) {
            try {
                $token = LeadIngestor::pageToken($page);
                // Pick up forms created on Facebook since the last sync, so their leads are reconciled even if
                // no webhook for them ever arrived. Hourly is plenty; a failure here must not stop the lead sync.
                if (!$page['forms_synced_at'] || strtotime($page['forms_synced_at'] . ' UTC') < time() - 3600) {
                    try {
                        self::syncForms((int) $page['id']);
                        DB::update('meta_pages', ['forms_synced_at' => DB::now()], ['id' => $page['id']]);
                    } catch (MetaApiException $e) {
                        if ($e->isPermanent()) {
                            throw $e;
                        }
                    }
                }
                $forms = DB::select('SELECT * FROM meta_forms WHERE organization_id = ? AND meta_page_id = ? AND is_enabled = 1', [Tenant::id(), $page['id']]);
                foreach ($forms as $form) {
                    try {
                        self::reconcileForm($page, $form, $token, $sinceUnix, $channel, $stats);
                    } catch (MetaApiException $e) {
                        if ($e->needsReauth() || $e->isPermission()) {
                            throw $e; // page-level problem: handled below
                        }
                        // One broken/deleted form must not stop the other forms of the page.
                        LeadIngestor::log($page, $form, '', null, $channel, 'failed', 'Form sync failed: ' . $e->getMessage());
                        $stats['errors'][] = $page['name'] . ' / ' . $form['name'] . ': ' . $e->getMessage();
                    }
                }
                DB::update('meta_pages', ['last_synced_at' => DB::now(), 'last_error' => null, 'status' => 'active'], ['id' => $page['id']]);
            } catch (MetaApiException $e) {
                WebhookProcessor::pageError($page, $e);
                LeadIngestor::log($page, null, '', null, $channel, 'failed', 'Reconciliation failed: ' . $e->getMessage());
                $stats['errors'][] = $page['name'] . ': ' . $e->getMessage();
            }
        }
        \App\Core\Settings::setOrg('meta.last_sync_at', DB::now());
        return $stats;
    }

    private static function reconcileForm(array $page, array $form, string $token, ?int $sinceUnix, string $channel, array &$stats): void
    {
        $since = $sinceUnix ?? max(
            strtotime(($form['last_synced_at'] ?? $form['created_at']) . ' UTC') - 1800,
            time() - 89 * 86400
        );
        $leads = MetaClient::formLeads($form['form_id'], $token, $since);
        $stats['forms']++;
        $stats['fetched'] += count($leads);
        foreach ($leads as $lead) {
            $lead['form_id'] ??= $form['form_id'];
            try {
                $res = LeadIngestor::ingest($page, $lead, $channel);
            } catch (MetaApiException $e) {
                throw $e;
            } catch (\Throwable $e) {
                // One malformed lead (too-long value, integrity error...) must not stop the rest of the form,
                // the other forms, or the reconciliation of every organization after this one.
                \App\Core\Logger::exception($e, 'meta');
                LeadIngestor::log($page, $form, (string) ($lead['id'] ?? ''), null, $channel, 'failed', 'Lead import failed: ' . mb_substr($e->getMessage(), 0, 300));
                $stats['errors'][] = $form['name'] . ' / lead ' . ($lead['id'] ?? '?') . ': import failed';
                continue;
            }
            match ($res['status']) {
                'synced' => $stats['created']++,
                'duplicate' => $stats['duplicates']++,
                default => $stats['skipped']++,
            };
        }
        DB::update('meta_forms', ['last_synced_at' => DB::now()], ['id' => $form['id']]);
    }

    /** Validate tokens via debug_token; flag expiring/invalid accounts and notify admins. */
    public static function checkAccount(int $accountId): array
    {
        $acc = self::account($accountId);
        try {
            $info = MetaClient::debugToken((string) Crypto::decrypt($acc['access_token']));
            $valid = (bool) ($info['is_valid'] ?? false);
            $expires = !empty($info['expires_at']) ? gmdate('Y-m-d H:i:s', (int) $info['expires_at']) : null;
            // Lead retrieval also stops when Meta's 90-day data-access window lapses, even with a valid token.
            $dataExpires = !empty($info['data_access_expires_at']) ? gmdate('Y-m-d H:i:s', (int) $info['data_access_expires_at']) : null;
            if ($dataExpires && (!$expires || $dataExpires < $expires)) {
                $expires = $dataExpires;
            }
            $status = $valid ? 'active' : 'expired';
            $error = $valid ? null : ($info['error']['message'] ?? 'Token is no longer valid');
            DB::update('meta_accounts', [
                'status' => $status, 'token_expires_at' => $expires, 'scopes' => isset($info['scopes']) ? mb_substr(implode(',', $info['scopes']), 0, 1000) : $acc['scopes'],
                'last_checked_at' => DB::now(), 'last_error' => $error, 'updated_at' => DB::now(),
            ], ['id' => $accountId]);
            $soon = $expires && strtotime($expires . ' UTC') < time() + 7 * 86400;
            // Notify once per problem (per expiry date / per invalid token), not on every daily check.
            $noticeKey = 'meta.notice.' . $accountId;
            $notice = $valid ? 'soon:' . substr((string) $expires, 0, 10) : 'invalid';
            if ((!$valid || $soon) && \App\Core\Settings::org($noticeKey) !== $notice) {
                \App\Core\Settings::setOrg($noticeKey, $notice);
                Notifier::notifyAdmins('meta.reauth', $valid ?'Facebook connection expires soon' : 'Facebook connection expired',
                    $valid ? 'Reconnect your Facebook account before ' . fmt_date($expires) . ' to keep receiving Meta leads.' : 'Reconnect Facebook under Integrations → Facebook & Instagram Leads.', '/integrations/meta');
            }
            return ['valid' => $valid, 'expires_at' => $expires, 'error' => $error];
        } catch (MetaApiException $e) {
            DB::update('meta_accounts', ['status' => 'error', 'last_checked_at' => DB::now(), 'last_error' => mb_substr($e->getMessage(), 0, 1000)], ['id' => $accountId]);
            return ['valid' => false, 'expires_at' => null, 'error' => $e->getMessage()];
        }
    }

    public static function disconnect(int $accountId): void
    {
        $acc = self::account($accountId);
        foreach (DB::select('SELECT * FROM meta_pages WHERE organization_id = ? AND meta_account_id = ? AND is_selected = 1', [Tenant::id(), $accountId]) as $page) {
            try {
                MetaClient::unsubscribePage($page['page_id'], LeadIngestor::pageToken($page));
            } catch (\Throwable) {
            }
        }
        // Deleting the account cascades to its pages and forms; leads already imported are kept.
        DB::delete('meta_accounts', ['id' => $accountId, 'organization_id' => Tenant::id()]);
        Audit::log('meta.disconnected', 'meta_account', $accountId, 'Disconnected Facebook account ' . $acc['fb_user_name']);
    }

    public static function account(int $id): array
    {
        return DB::first('SELECT * FROM meta_accounts WHERE id = ? AND organization_id = ?', [$id, Tenant::id()]) ?? throw new \App\Core\HttpException(404, 'Meta account not found.');
    }

    /** Dashboard counters for the sync screen. */
    public static function stats(): array
    {
        $org = Tenant::id();
        $c = fn (string $status) => (int) DB::value('SELECT COUNT(*) FROM meta_lead_sync_logs WHERE organization_id = ? AND status = ?', [$org, $status]);
        $lastWebhook = DB::value("SELECT MAX(received_at) FROM meta_webhook_events WHERE organization_id = ?", [$org]);
        return [
            'total' => (int) DB::value('SELECT COUNT(*) FROM leads WHERE organization_id = ? AND meta_lead_id IS NOT NULL', [$org]),
            'synced' => $c('synced'), 'failed' => $c('failed'), 'duplicates' => $c('duplicate'), 'skipped' => $c('skipped'),
            'facebook' => (int) DB::value("SELECT COUNT(*) FROM leads WHERE organization_id = ? AND meta_platform = 'fb' AND deleted_at IS NULL", [$org]),
            'instagram' => (int) DB::value("SELECT COUNT(*) FROM leads WHERE organization_id = ? AND meta_platform = 'ig' AND deleted_at IS NULL", [$org]),
            'last_sync' => \App\Core\Settings::org('meta.last_sync_at'),
            'last_webhook' => $lastWebhook,
            'pages' => (int) DB::value('SELECT COUNT(*) FROM meta_pages WHERE organization_id = ? AND is_selected = 1', [$org]),
            'forms' => (int) DB::value('SELECT COUNT(*) FROM meta_forms f JOIN meta_pages p ON p.id = f.meta_page_id WHERE f.organization_id = ? AND p.is_selected = 1 AND f.is_enabled = 1', [$org]),
        ];
    }
}
