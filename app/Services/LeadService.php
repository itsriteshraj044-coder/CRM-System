<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;
use App\Core\DB;
use App\Core\Tenant;
use App\Services\Automation\Automation;

/**
 * Single entry point for creating and changing leads, used by the UI, CSV import,
 * REST API, website forms and the Meta Lead Ads ingestor. Keeps activity timeline,
 * assignment, notifications, scoring and automation triggers consistent.
 */
final class LeadService
{
    public const COLUMNS = [
        'first_name', 'last_name', 'full_name', 'email', 'phone', 'company_name', 'job_title', 'address', 'city', 'state', 'country',
        'postal_code', 'source_id', 'status_id', 'product_id', 'owner_id', 'team_id', 'priority', 'value', 'description', 'custom',
        'meta_lead_id', 'meta_form_id', 'meta_page_id', 'meta_ad_id', 'meta_ad_name', 'meta_adset_id', 'meta_adset_name', 'meta_campaign_id',
        'meta_campaign_name', 'meta_platform', 'meta_created_time', 'meta_answers', 'utm_source', 'utm_medium', 'utm_campaign',
        'consent_marketing', 'consent_at', 'consent_source', 'next_follow_up_at', 'created_by', 'score',
    ];

    /**
     * @param array $opts auto_assign(bool), assignment_rule_id(?int), channel(string: manual|import|api|meta|form), notify(bool), skip_automation(bool)
     * @return int lead id
     */
    public static function create(array $data, array $opts = []): int
    {
        $data = self::normalize($data);
        $data['status_id'] ??= self::defaultStatusId();
        $data['priority'] ??= 'medium';
        $data['created_by'] ??= Auth::id();
        $data = array_intersect_key($data, array_flip(self::COLUMNS));
        $data['score'] = LeadScoring::score($data);

        $assignedBy = null;
        if (empty($data['owner_id']) && ($opts['auto_assign'] ?? false)) {
            $res = AssignmentEngine::resolve($data, $opts['assignment_rule_id'] ?? null);
            $data['owner_id'] = $res['user_id'];
            $assignedBy = $res['rule_name'];
        }
        if (!empty($data['owner_id'])) {
            $data['assigned_at'] = DB::now();
            $data['team_id'] ??= DB::value('SELECT team_id FROM users WHERE id = ? AND organization_id = ?', [$data['owner_id'], Tenant::id()]);
        }

        $id = \App\Models\Lead::create($data);
        $channel = $opts['channel'] ?? 'manual';
        $label = ['manual' => 'Lead created', 'import' => 'Lead imported', 'api' => 'Lead created via API', 'meta' => 'Lead received from Meta Lead Ads', 'form' => 'Lead captured from website form'][$channel] ?? 'Lead created';
        Activity::log('lead', $id, $channel === 'meta' ? 'meta' : 'created', $label, null, array_filter([
            'campaign' => $data['meta_campaign_name'] ?? null, 'form_id' => $data['meta_form_id'] ?? null, 'platform' => $data['meta_platform'] ?? null,
        ]));
        if (!empty($data['owner_id'])) {
            Activity::log('lead', $id, 'assignment', 'Assigned to ' . self::userName((int) $data['owner_id']) . ($assignedBy ? " (rule: $assignedBy)" : ''));
            if ($opts['notify'] ?? true) {
                self::notifyOwner($id, (int) $data['owner_id'], $channel);
            }
        }
        if (!($opts['skip_automation'] ?? false)) {
            Automation::fire('lead.created', 'lead', $id);
            if ($channel === 'meta') {
                Automation::fire('lead.meta_received', 'lead', $id);
            }
        }
        return $id;
    }

    /** Update a lead and emit status/assignment side effects. Returns the diff. */
    public static function update(int $id, array $data, bool $fireAutomation = true): array
    {
        $before = \App\Models\Lead::findOrFail($id);
        $data = self::normalize($data, $before);
        $data = array_intersect_key($data, array_flip(self::COLUMNS));
        unset($data['created_by']);
        $merged = array_merge($before, $data);
        $data['score'] = LeadScoring::score($merged, $id);
        if (array_key_exists('owner_id', $data) && (int) $data['owner_id'] !== (int) $before['owner_id']) {
            $data['assigned_at'] = $data['owner_id'] ? DB::now() : null;
            if ($data['owner_id']) {
                $data['team_id'] = DB::value('SELECT team_id FROM users WHERE id = ? AND organization_id = ?', [$data['owner_id'], Tenant::id()]);
            }
        }
        \App\Models\Lead::update($id, $data);
        $after = \App\Models\Lead::find($id);
        $diff = Audit::diff($before, $after);

        if (isset($diff['status_id'])) {
            $from = self::statusName((int) $before['status_id']);
            $to = self::statusName((int) $after['status_id']);
            Activity::log('lead', $id, 'status_change', "Status changed from $from to $to");
            $st = DB::first('SELECT is_won, is_lost FROM lead_statuses WHERE id = ? AND organization_id = ?', [$after['status_id'], Tenant::id()]);
            if ($st && $st['is_lost'] && !$after['lost_reason'] && !empty($data['lost_reason'])) {
                \App\Models\Lead::update($id, ['lost_reason' => $data['lost_reason']]);
            }
            if ($fireAutomation) {
                Automation::fire('lead.status_changed', 'lead', $id, ['from_status_id' => (int) $before['status_id']]);
            }
        }
        if (isset($diff['owner_id'])) {
            if ($after['owner_id']) {
                Activity::log('lead', $id, 'assignment', 'Assigned to ' . self::userName((int) $after['owner_id']));
                if ((int) $after['owner_id'] !== Auth::id()) {
                    self::notifyOwner($id, (int) $after['owner_id'], 'reassigned');
                }
                if ($fireAutomation) {
                    Automation::fire('lead.assigned', 'lead', $id);
                }
            } else {
                Activity::log('lead', $id, 'assignment', 'Unassigned');
            }
        }
        $other = array_diff_key($diff, array_flip(['status_id', 'owner_id', 'score', 'team_id', 'assigned_at']));
        if ($other) {
            Activity::log('lead', $id, 'updated', 'Updated ' . implode(', ', array_map(fn ($k) => str_replace('_', ' ', $k), array_keys($other))));
        }
        return $diff;
    }

    public static function normalize(array $d, array $existing = []): array
    {
        foreach (['first_name', 'last_name', 'full_name', 'company_name', 'job_title', 'city', 'state', 'country'] as $k) {
            if (isset($d[$k]) && is_string($d[$k])) {
                $d[$k] = trim(preg_replace('/\s+/', ' ', $d[$k])) ?: null;
            }
        }
        if (isset($d['email'])) {
            $d['email'] = $d['email'] ? mb_strtolower(trim((string) $d['email'])) : null;
        }
        if (isset($d['phone'])) {
            $d['phone'] = self::normalizePhone($d['phone']);
        }
        $first = $d['first_name'] ?? $existing['first_name'] ?? null;
        $last = $d['last_name'] ?? $existing['last_name'] ?? null;
        if (empty($d['full_name']) && ($first || $last) && (array_key_exists('first_name', $d) || array_key_exists('last_name', $d) || !$existing)) {
            $d['full_name'] = trim(($first ?? '') . ' ' . ($last ?? ''));
        }
        if (!$existing && empty($d['full_name'])) {
            $d['full_name'] = $d['email'] ?? $d['phone'] ?? 'Unknown lead';
        }
        if (!empty($d['full_name']) && empty($d['first_name']) && empty($existing['first_name']) && !$first) {
            $parts = explode(' ', (string) $d['full_name'], 2);
            $d['first_name'] = $parts[0];
            $d['last_name'] = $d['last_name'] ?? ($parts[1] ?? null);
        }
        foreach (['source_id', 'status_id', 'product_id', 'owner_id', 'team_id'] as $k) {
            if (array_key_exists($k, $d)) {
                $d[$k] = $d[$k] ? (int) $d[$k] : null;
            }
        }
        if (array_key_exists('value', $d)) {
            $d['value'] = $d['value'] === '' || $d['value'] === null ? null : (float) $d['value'];
        }
        if (isset($d['custom']) && !is_array($d['custom'])) {
            $d['custom'] = json_decode((string) $d['custom'], true) ?: [];
        }
        if (isset($d['custom'])) {
            // Every entry path (UI, API, import, Meta, web form) ends here: coerce to the field types so
            // nothing unvalidated is ever stored.
            $d['custom'] = \App\Services\CustomFields::sanitize('lead', (array) $d['custom']);
        }
        return $d;
    }

    public static function normalizePhone(mixed $phone): ?string
    {
        $p = trim((string) $phone);
        if ($p === '') {
            return null;
        }
        $plus = str_starts_with($p, '+');
        $digits = preg_replace('/\D+/', '', $p);
        return $digits === '' ? null : ($plus ? '+' : '') . $digits;
    }

    /** Existing leads that share the email or phone (excluding $exceptId). */
    public static function findDuplicates(?string $email, ?string $phone, ?int $exceptId = null): array
    {
        $email = $email ? mb_strtolower(trim($email)) : null;
        $phone = self::normalizePhone($phone);
        if (!$email && !$phone) {
            return [];
        }
        $where = [];
        $params = [Tenant::id()];
        if ($email) {
            $where[] = 'email = ?';
            $params[] = $email;
        }
        if ($phone) {
            $where[] = 'phone = ?';
            $params[] = $phone;
            $digits = ltrim(preg_replace('/\D/', '', $phone), '0');
            if (strlen($digits) >= 8) {
                $where[] = 'phone LIKE ?';
                $params[] = '%' . substr($digits, -10);
            }
        }
        $sql = 'SELECT id, full_name, email, phone, owner_id, created_at FROM leads WHERE organization_id = ? AND deleted_at IS NULL AND (' . implode(' OR ', $where) . ')';
        if ($exceptId) {
            $sql .= ' AND id <> ?';
            $params[] = $exceptId;
        }
        return DB::select($sql . ' ORDER BY id LIMIT 10', $params);
    }

    public static function defaultStatusId(): ?int
    {
        $id = DB::value('SELECT id FROM lead_statuses WHERE organization_id = ? ORDER BY is_default DESC, sort_order LIMIT 1', [Tenant::id()]);
        return $id ? (int) $id : null;
    }

    public static function sourceIdBySlug(string $slug): ?int
    {
        $id = DB::value('SELECT id FROM lead_sources WHERE organization_id = ? AND slug = ?', [Tenant::id(), $slug]);
        return $id ? (int) $id : null;
    }

    public static function statusName(?int $id): string
    {
        return $id ? (string) (DB::value('SELECT name FROM lead_statuses WHERE id = ? AND organization_id = ?', [$id, Tenant::id()]) ?? '—') : '—';
    }

    public static function userName(?int $id): string
    {
        return $id ? (string) (DB::value('SELECT name FROM users WHERE id = ? AND organization_id = ?', [$id, Tenant::id()]) ?? 'Unknown') : 'Unassigned';
    }

    private static function notifyOwner(int $leadId, int $ownerId, string $channel): void
    {
        $lead = DB::first('SELECT l.full_name, l.phone, l.meta_campaign_name, s.name AS source FROM leads l LEFT JOIN lead_sources s ON s.id = l.source_id WHERE l.id = ? AND l.organization_id = ?', [$leadId, Tenant::id()]);
        $title = $channel === 'reassigned' ? 'Lead assigned to you: ' . $lead['full_name'] : 'New lead assigned: ' . $lead['full_name'];
        $body = trim(($lead['source'] ? 'Source: ' . $lead['source'] . '. ' : '') . ($lead['meta_campaign_name'] ? 'Campaign: ' . $lead['meta_campaign_name'] . '. ' : '') . ($lead['phone'] ? 'Phone: ' . $lead['phone'] : ''));
        Notifier::notify($ownerId, 'lead.assigned', $title, $body, '/leads/' . $leadId);
    }

    /** Mark the lead as contacted (first touch) – used by calls, emails, WhatsApp, SMS. */
    public static function touch(int $leadId): void
    {
        DB::query('UPDATE leads SET last_contacted_at = ?, updated_at = ? WHERE id = ? AND organization_id = ?', [DB::now(), DB::now(), $leadId, Tenant::id()]);
    }

    /**
     * Convert a lead into contact (+ company) + customer, optionally creating a deal.
     * @return array{contact_id:int, customer_id:int, company_id:?int, deal_id:?int}
     */
    public static function convert(int $leadId, array $opts = []): array
    {
        return DB::transaction(function () use ($leadId, $opts) {
            $lead = \App\Models\Lead::findOrFail($leadId);
            if ($lead['customer_id']) {
                return ['contact_id' => (int) $lead['contact_id'], 'customer_id' => (int) $lead['customer_id'], 'company_id' => null, 'deal_id' => $lead['deal_id'] ? (int) $lead['deal_id'] : null];
            }
            $companyId = null;
            if ($lead['company_name']) {
                $companyId = DB::value('SELECT id FROM companies WHERE organization_id = ? AND name = ? AND deleted_at IS NULL', [Tenant::id(), $lead['company_name']]);
                $companyId = $companyId ? (int) $companyId : \App\Models\Company::create([
                    'name' => $lead['company_name'], 'city' => $lead['city'], 'state' => $lead['state'], 'country' => $lead['country'],
                    'owner_id' => $lead['owner_id'], 'created_by' => Auth::id(),
                ]);
            }
            $contactId = $lead['contact_id'] ? (int) $lead['contact_id'] : \App\Models\Contact::create([
                'company_id' => $companyId, 'first_name' => $lead['first_name'] ?: $lead['full_name'], 'last_name' => $lead['last_name'],
                'email' => $lead['email'], 'phone' => $lead['phone'], 'job_title' => $lead['job_title'], 'address' => $lead['address'],
                'city' => $lead['city'], 'state' => $lead['state'], 'country' => $lead['country'], 'postal_code' => $lead['postal_code'],
                'owner_id' => $lead['owner_id'], 'source_id' => $lead['source_id'], 'consent_marketing' => $lead['consent_marketing'],
                'consent_at' => $lead['consent_at'], 'created_by' => Auth::id(),
            ]);
            $customerId = \App\Models\Customer::create([
                'contact_id' => $contactId, 'company_id' => $companyId, 'type' => $companyId ? 'company' : 'individual',
                'name' => $companyId ? $lead['company_name'] : $lead['full_name'], 'email' => $lead['email'], 'phone' => $lead['phone'],
                'owner_id' => $lead['owner_id'], 'lead_id' => $leadId, 'customer_since' => gmdate('Y-m-d'),
                'lifetime_value' => (float) ($opts['deal_value'] ?? $lead['value'] ?? 0), 'created_by' => Auth::id(),
            ]);
            $dealId = null;
            if (!empty($opts['create_deal'])) {
                $pipelineId = (int) ($opts['pipeline_id'] ?? DB::value('SELECT id FROM pipelines WHERE organization_id = ? ORDER BY is_default DESC, sort_order LIMIT 1', [Tenant::id()]));
                $stage = DB::first('SELECT id, probability FROM pipeline_stages WHERE organization_id = ? AND pipeline_id = ? AND is_won = 0 AND is_lost = 0 ORDER BY sort_order LIMIT 1', [Tenant::id(), $pipelineId]);
                if ($pipelineId && $stage) {
                    $dealId = \App\Models\Deal::create([
                        'pipeline_id' => $pipelineId, 'stage_id' => $stage['id'], 'title' => $opts['deal_title'] ?? ($lead['full_name'] . ' – Deal'),
                        'value' => (float) ($opts['deal_value'] ?? $lead['value'] ?? 0), 'currency' => Tenant::org()['currency'] ?? 'USD',
                        'probability' => $stage['probability'], 'owner_id' => $lead['owner_id'], 'lead_id' => $leadId, 'contact_id' => $contactId,
                        'company_id' => $companyId, 'customer_id' => $customerId, 'product_id' => $lead['product_id'], 'created_by' => Auth::id(),
                    ]);
                }
            }
            $wonStatus = DB::value('SELECT id FROM lead_statuses WHERE organization_id = ? AND is_won = 1 ORDER BY sort_order LIMIT 1', [Tenant::id()]);
            $update = ['contact_id' => $contactId, 'customer_id' => $customerId, 'deal_id' => $dealId, 'converted_at' => DB::now()];
            \App\Models\Lead::update($leadId, $update);
            if ($wonStatus && (int) $lead['status_id'] !== (int) $wonStatus) {
                self::update($leadId, ['status_id' => (int) $wonStatus], false);
            }
            Activity::log('lead', $leadId, 'converted', 'Converted to customer' . ($dealId ? ' with a new deal' : ''), null, ['customer_id' => $customerId, 'contact_id' => $contactId, 'deal_id' => $dealId]);
            Activity::log('customer', $customerId, 'created', 'Customer created from lead #' . $leadId);
            Audit::log('lead.converted', 'lead', $leadId, 'Converted lead to customer #' . $customerId);
            // Workflows send emails / webhooks: only once the customer, contact and deal really exist.
            DB::afterCommit(fn () => Automation::fire('lead.converted', 'lead', $leadId));
            return ['contact_id' => $contactId, 'customer_id' => $customerId, 'company_id' => $companyId, 'deal_id' => $dealId];
        });
    }
}
