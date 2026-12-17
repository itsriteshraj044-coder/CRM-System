<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\DB;
use App\Core\Tenant;

/**
 * Transparent rule-based lead score (0–100). Hot ≥ 70, warm 40–69, cold < 40.
 *  + contact completeness (email, phone, company, location)
 *  + priority
 *  + paid-social / referral source intent
 *  + engagement (logged calls/emails/meetings)
 *  − lost status
 */
final class LeadScoring
{
    public static function score(array $lead, ?int $leadId = null): int
    {
        $s = 0;
        $s += !empty($lead['email']) ? 15 : 0;
        $s += !empty($lead['phone']) ? 15 : 0;
        $s += !empty($lead['company_name']) ? 5 : 0;
        $s += !empty($lead['city']) || !empty($lead['country']) ? 5 : 0;
        $s += !empty($lead['value']) && (float) $lead['value'] > 0 ? 5 : 0;
        $s += ['low' => 0, 'medium' => 5, 'high' => 15, 'urgent' => 20][$lead['priority'] ?? 'medium'] ?? 5;
        if (!empty($lead['meta_lead_id'])) {
            $s += 10;
        }
        if (!empty($lead['source_id'])) {
            $slug = DB::value('SELECT slug FROM lead_sources WHERE id = ? AND organization_id = ?', [$lead['source_id'], Tenant::id()]);
            $s += in_array($slug, ['referral', 'walk-in', 'website', 'phone-call'], true) ? 10 : 0;
        }
        if ($leadId) {
            $eng = (int) DB::value(
                "SELECT COUNT(*) FROM activities WHERE organization_id = ? AND subject_type = 'lead' AND subject_id = ? AND type IN ('call','email','meeting','whatsapp','sms')",
                [Tenant::id(), $leadId]
            );
            $s += min(20, $eng * 5);
        }
        if (!empty($lead['status_id'])) {
            $st = DB::first('SELECT is_won, is_lost FROM lead_statuses WHERE id = ? AND organization_id = ?', [$lead['status_id'], Tenant::id()]);
            if ($st && $st['is_lost']) {
                $s = (int) round($s * 0.3);
            } elseif ($st && $st['is_won']) {
                $s = max($s, 90);
            }
        }
        return max(0, min(100, $s));
    }

    public static function label(int $score): string
    {
        return $score >= 70 ? 'hot' : ($score >= 40 ? 'warm' : 'cold');
    }
}
