<?php
declare(strict_types=1);

namespace App\Jobs;

use App\Core\DB;
use App\Core\Logger;
use App\Core\Modules;
use App\Core\Tenant;
use App\Services\Campaigns;

/**
 * Cron job (every minute, via Cron::module_jobs): starts scheduled campaigns that are due (taking their recipient
 * snapshot) and sends the next batch (Campaigns::BATCH) of every campaign that is sending, across organizations.
 * Only active / trial organizations with the Campaigns module enabled are processed. Safe to run concurrently:
 * starting is guarded by a row lock and recipients are claimed atomically before sending.
 */
final class CampaignSender
{
    public static function run(): array
    {
        $out = ['campaigns' => 0, 'started' => 0, 'sent' => 0, 'failed' => 0, 'finished' => 0];
        $due = DB::select(
            "SELECT c.id, c.organization_id, c.status FROM campaigns c JOIN organizations o ON o.id = c.organization_id
             WHERE c.deleted_at IS NULL AND o.deleted_at IS NULL AND o.status IN ('active', 'trial')
               AND (c.status = 'sending' OR (c.status = 'scheduled' AND c.scheduled_at IS NOT NULL AND c.scheduled_at <= ?))
             ORDER BY c.id LIMIT 50",
            [DB::now()]
        );
        foreach ($due as $row) {
            $orgId = (int) $row['organization_id'];
            $id = (int) $row['id'];
            try {
                Tenant::run($orgId, function () use ($row, $orgId, $id, &$out) {
                    if (!Modules::enabled('campaigns', $orgId)) {
                        return;
                    }
                    if ($row['status'] === 'scheduled') {
                        if (!Campaigns::start($id, null, null, ['scheduled'])) {
                            return;
                        }
                        $out['started']++;
                    }
                    $res = Campaigns::processBatch($id);
                    $out['campaigns']++;
                    $out['sent'] += $res['sent'];
                    $out['failed'] += $res['failed'];
                    $out['finished'] += $res['done'] ? 1 : 0;
                });
            } catch (\Throwable $e) {
                Logger::exception($e, 'cron');
            }
        }
        return $out;
    }
}
