<?php
declare(strict_types=1);

namespace App\Services\Meta;

use App\Core\Crypto;
use App\Core\DB;
use App\Core\Tenant;
use App\Services\LeadService;
use App\Services\Notifier;

/**
 * Turns a Meta Lead Ads lead (Graph API "leadgen" object) into a CRM lead for the CURRENT tenant.
 * Caller must run inside Tenant::run(<organization owning the page>).
 */
final class LeadIngestor
{
    /** Standard Meta question keys → CRM lead columns. */
    public const STANDARD_MAP = [
        'full_name' => 'full_name', 'first_name' => 'first_name', 'last_name' => 'last_name',
        'email' => 'email', 'work_email' => 'email', 'phone_number' => 'phone', 'work_phone_number' => 'phone',
        'city' => 'city', 'state' => 'state', 'province' => 'state', 'country' => 'country',
        'zip_code' => 'postal_code', 'post_code' => 'postal_code', 'zip' => 'postal_code', 'postal_code' => 'postal_code',
        'street_address' => 'address', 'company_name' => 'company_name', 'job_title' => 'job_title',
    ];

    /** CRM columns a form question can be mapped to in the form settings UI. */
    public const MAPPABLE = [
        'full_name' => 'Full name', 'first_name' => 'First name', 'last_name' => 'Last name', 'email' => 'Email', 'phone' => 'Phone',
        'company_name' => 'Company', 'job_title' => 'Job title', 'address' => 'Address', 'city' => 'City', 'state' => 'State',
        'country' => 'Country', 'postal_code' => 'Postal code', 'value' => 'Lead value', 'description' => 'Description / notes',
    ];

    /**
     * @param array $page   meta_pages row (current tenant)
     * @param array $data   Graph lead object
     * @return array{status: string, lead_id: ?int, message: string}  status: synced|duplicate|skipped
     */
    public static function ingest(array $page, array $data, string $channel = 'webhook'): array
    {
        $orgId = Tenant::id();
        $leadgenId = (string) ($data['id'] ?? '');
        $formId = (string) ($data['form_id'] ?? '');
        if ($leadgenId === '') {
            throw new \InvalidArgumentException('Lead payload has no id');
        }

        $existing = DB::value('SELECT id FROM leads WHERE organization_id = ? AND meta_lead_id = ?', [$orgId, $leadgenId]);
        $form = $formId !== '' ? DB::first('SELECT * FROM meta_forms WHERE organization_id = ? AND form_id = ?', [$orgId, $formId]) : null;
        if ($existing) {
            self::log($page, $form, $leadgenId, (int) $existing, $channel, 'duplicate', 'Lead already exists in CRM');
            return ['status' => 'duplicate', 'lead_id' => (int) $existing, 'message' => 'Duplicate'];
        }
        if (!$form && $formId !== '') {
            // A new form appeared on a connected page: register it (enabled) so its leads are not lost.
            $fid = DB::insert('meta_forms', [
                'organization_id' => $orgId, 'meta_page_id' => $page['id'], 'form_id' => $formId, 'name' => 'Form ' . $formId,
                'is_enabled' => 1, 'created_at' => DB::now(), 'updated_at' => DB::now(),
            ]);
            $form = DB::first('SELECT * FROM meta_forms WHERE id = ?', [$fid]);
        }
        if ($form && !(int) $form['is_enabled']) {
            self::log($page, $form, $leadgenId, null, $channel, 'skipped', 'Form "' . $form['name'] . '" is disabled in CRM settings');
            return ['status' => 'skipped', 'lead_id' => null, 'message' => 'Form disabled'];
        }

        $mapping = $form && $form['field_mapping'] ? (json_decode((string) $form['field_mapping'], true) ?: []) : [];
        $lead = self::map($data, $mapping);
        $platform = strtolower((string) ($data['platform'] ?? ''));
        $platform = in_array($platform, ['ig', 'instagram'], true) ? 'ig' : 'fb';
        $lead += [
            'meta_lead_id' => $leadgenId, 'meta_form_id' => $formId ?: null, 'meta_page_id' => $page['page_id'],
            'meta_ad_id' => $data['ad_id'] ?? null, 'meta_ad_name' => $data['ad_name'] ?? null,
            'meta_adset_id' => $data['adset_id'] ?? null, 'meta_adset_name' => $data['adset_name'] ?? null,
            'meta_campaign_id' => $data['campaign_id'] ?? null, 'meta_campaign_name' => $data['campaign_name'] ?? null,
            'meta_platform' => $platform,
            'meta_created_time' => isset($data['created_time']) ? gmdate('Y-m-d H:i:s', strtotime((string) $data['created_time'])) : null,
            'source_id' => LeadService::sourceIdBySlug($platform === 'ig' ? 'instagram-ads' : 'facebook-ads'),
            'utm_source' => $platform === 'ig' ? 'instagram' : 'facebook', 'utm_medium' => !empty($data['is_organic']) ? 'organic' : 'paid',
            'utm_campaign' => $data['campaign_name'] ?? null, 'created_by' => null,
        ];
        if ($form) {
            // Form defaults may point at a status/product deleted since: never let that fail the lead.
            if ($form['default_status_id'] && DB::value('SELECT id FROM lead_statuses WHERE id = ? AND organization_id = ?', [$form['default_status_id'], $orgId])) {
                $lead['status_id'] = (int) $form['default_status_id'];
            }
            if ($form['default_product_id'] && DB::value('SELECT id FROM products WHERE id = ? AND organization_id = ?', [$form['default_product_id'], $orgId])) {
                $lead['product_id'] = (int) $form['default_product_id'];
            }
        }
        // Consent: Meta lead forms include a privacy policy acceptance; custom disclaimers are recorded verbatim.
        $lead['consent_source'] = 'Meta Lead Ads form ' . ($form['name'] ?? $formId);
        $lead['consent_at'] = $lead['meta_created_time'] ?? DB::now();
        foreach ((array) ($data['custom_disclaimer_responses'] ?? []) as $d) {
            if (!empty($d['is_checked'])) {
                $lead['consent_marketing'] = 1;
            }
        }

        try {
            $leadId = LeadService::create($lead, [
                'channel' => 'meta', 'auto_assign' => true,
                'assignment_rule_id' => $form && $form['assignment_rule_id'] ? (int) $form['assignment_rule_id'] : null,
            ]);
        } catch (\PDOException $e) {
            // Unique (organization_id, meta_lead_id) race between webhook and reconciliation. Any other
            // integrity error is a real failure and is rethrown so the event is retried and visible in logs.
            $dupExists = $e->getCode() === '23000' && DB::value('SELECT id FROM leads WHERE organization_id = ? AND meta_lead_id = ?', [$orgId, $leadgenId]);
            if (str_contains($e->getMessage(), 'uq_leads_meta') || $dupExists) {
                $dup = (int) DB::value('SELECT id FROM leads WHERE organization_id = ? AND meta_lead_id = ?', [$orgId, $leadgenId]);
                self::log($page, $form, $leadgenId, $dup ?: null, $channel, 'duplicate', 'Lead already exists in CRM');
                return ['status' => 'duplicate', 'lead_id' => $dup ?: null, 'message' => 'Duplicate'];
            }
            throw $e;
        }

        if ($form) {
            DB::query('UPDATE meta_forms SET leads_count = leads_count + 1, last_lead_at = ?, updated_at = ? WHERE id = ?', [DB::now(), DB::now(), $form['id']]);
        }
        self::log($page, $form, $leadgenId, $leadId, $channel, 'synced', 'Lead created');

        // Plan limit: Meta leads are never dropped, but admins are warned when over the plan's lead limit.
        // Warn at most once a day, not on every incoming lead.
        if (!\App\Services\Billing\PlanLimits::canAdd('leads', 0) && \App\Core\Settings::org('billing.limit_warned_on') !== gmdate('Y-m-d')) {
            \App\Core\Settings::setOrg('billing.limit_warned_on', gmdate('Y-m-d'));
            Notifier::notifyAdmins('billing.limit', 'Lead limit exceeded', 'Your plan\'s lead limit has been exceeded. New Meta leads are still being captured — please upgrade your plan.', '/billing');
        }
        return ['status' => 'synced', 'lead_id' => $leadId, 'message' => 'Created lead #' . $leadId];
    }

    /** Map Graph field_data to CRM columns + custom fields + raw answers. */
    public static function map(array $data, array $mapping = []): array
    {
        $lead = ['custom' => [], 'meta_answers' => []];
        $notes = [];
        foreach ((array) ($data['field_data'] ?? []) as $f) {
            $name = (string) ($f['name'] ?? '');
            $value = implode(', ', array_map('strval', (array) ($f['values'] ?? [])));
            if ($name === '') {
                continue;
            }
            $lead['meta_answers'][$name] = $value;
            $target = $mapping[$name] ?? (self::STANDARD_MAP[strtolower($name)] ?? null);
            if ($target === '__ignore') {
                continue;
            }
            if ($target && str_starts_with($target, 'custom.')) {
                $lead['custom'][substr($target, 7)] = $value;
            } elseif ($target && isset(self::MAPPABLE[$target])) {
                if ($target === 'description') {
                    $notes[] = self::label($name) . ': ' . $value;
                } elseif ($target === 'value') {
                    $lead['value'] = is_numeric(preg_replace('/[^\d.]/', '', $value)) ? (float) preg_replace('/[^\d.]/', '', $value) : null;
                } elseif (empty($lead[$target])) {
                    $lead[$target] = $value;
                }
            } else {
                $notes[] = self::label($name) . ': ' . $value;
            }
        }
        if ($notes) {
            $lead['description'] = "Lead form answers:\n" . implode("\n", $notes);
        }
        if (empty($lead['full_name']) && empty($lead['first_name']) && !empty($lead['email'])) {
            $lead['full_name'] = $lead['email'];
        }
        return $lead;
    }

    private static function label(string $key): string
    {
        return ucfirst(str_replace('_', ' ', $key));
    }

    public static function log(array $page, ?array $form, string $leadgenId, ?int $leadId, string $channel, string $status, string $message): void
    {
        DB::insert('meta_lead_sync_logs', [
            'organization_id' => Tenant::id(), 'meta_page_id' => $page['id'] ?? null, 'meta_form_id' => $form['id'] ?? null,
            'leadgen_id' => $leadgenId, 'lead_id' => $leadId, 'channel' => $channel, 'status' => $status,
            'message' => mb_substr($message, 0, 1000), 'created_at' => DB::now(),
        ]);
    }

    public static function pageToken(array $page): string
    {
        return (string) Crypto::decrypt($page['access_token']);
    }
}
