<?php
declare(strict_types=1);

namespace App\Controllers\Org;

use App\Controllers\Controller;
use App\Core\Auth;
use App\Core\DB;
use App\Core\Request;
use App\Core\Response;
use App\Core\Tenant;
use App\Services\Activity;
use App\Services\Audit;
use App\Services\Uploads;

/** GDPR tooling: data-subject export, right to erasure, and full organization data export. */
final class PrivacyController extends Controller
{
    private const PERSONAL = [
        'lead' => ['first_name' => 'Erased', 'last_name' => null, 'full_name' => 'Erased lead', 'email' => null, 'phone' => null, 'company_name' => null,
            'job_title' => null, 'address' => null, 'city' => null, 'state' => null, 'postal_code' => null, 'description' => null, 'custom' => '{}',
            'meta_answers' => null, 'consent_marketing' => 0, 'consent_at' => null, 'consent_source' => null, 'utm_source' => null, 'utm_medium' => null, 'utm_campaign' => null],
        'contact' => ['first_name' => 'Erased', 'last_name' => 'contact', 'email' => null, 'phone' => null, 'mobile' => null, 'job_title' => null,
            'address' => null, 'city' => null, 'state' => null, 'postal_code' => null, 'custom' => '{}', 'consent_marketing' => 0, 'consent_at' => null],
        'customer' => ['name' => 'Erased customer', 'email' => null, 'phone' => null, 'custom' => '{}'],
    ];

    private function subjectData(string $type, int $id): array
    {
        $org = Tenant::id();
        [$record] = RecordController::resolve($type, $id);
        return [
            'exported_at' => gmdate('c'),
            'organization' => Tenant::org()['name'],
            'subject_type' => $type,
            'record' => $record,
            'notes' => DB::select('SELECT body, created_at FROM notes WHERE organization_id = ? AND notable_type = ? AND notable_id = ?', [$org, $type, $id]),
            'activities' => DB::select('SELECT type, title, body, created_at FROM activities WHERE organization_id = ? AND subject_type = ? AND subject_id = ? ORDER BY created_at', [$org, $type, $id]),
            'attachments' => DB::select('SELECT original_name, mime, size, created_at FROM attachments WHERE organization_id = ? AND attachable_type = ? AND attachable_id = ?', [$org, $type, $id]),
            'messages' => DB::select('SELECT channel, direction, recipient, subject, body, status, created_at FROM message_logs WHERE organization_id = ? AND related_type = ? AND related_id = ?', [$org, $type, $id]),
        ];
    }

    public function export(Request $request, string $type, int $id): Response
    {
        $data = $this->subjectData($type, $id); // 404 first when the record is not visible (no existence leak)
        // A full personal-data dossier is an export, not a view.
        Auth::authorize(RecordController::TYPES[$type][2] . '.export');
        $email = $data['record']['email'] ?? null;
        DB::insert('privacy_requests', [
            'organization_id' => Tenant::id(), 'subject_type' => $type, 'subject_id' => $id, 'subject_email' => $email,
            'type' => 'export', 'status' => 'completed', 'requested_by' => Auth::id(), 'created_at' => DB::now(),
        ]);
        Activity::log($type, $id, 'privacy', 'Personal data exported (GDPR access request)');
        Audit::log('privacy.export', $type, $id, 'Data subject export');
        return Response::download(json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "personal-data-$type-$id.json", 'application/json');
    }

    public function erase(Request $request, string $type, int $id): Response
    {
        [$record, $def] = RecordController::resolve($type, $id, 'delete');
        if ($request->str('confirm') !== 'ERASE') {
            return $this->redirect($def[3] . $id, 'Type ERASE to confirm the erasure.', 'error');
        }
        $org = Tenant::id();
        DB::transaction(function () use ($type, $id, $org, $def, $record) {
            $fields = self::PERSONAL[$type];
            DB::update($def[0], $fields + ['updated_at' => DB::now()], ['id' => $id, 'organization_id' => $org]);
            DB::delete('notes', ['organization_id' => $org, 'notable_type' => $type, 'notable_id' => $id]);
            foreach (DB::select('SELECT id, path FROM attachments WHERE organization_id = ? AND attachable_type = ? AND attachable_id = ?', [$org, $type, $id]) as $a) {
                Uploads::delete($a['path']);
            }
            DB::delete('attachments', ['organization_id' => $org, 'attachable_type' => $type, 'attachable_id' => $id]);
            DB::query("UPDATE message_logs SET recipient = 'erased', subject = NULL, body = NULL WHERE organization_id = ? AND related_type = ? AND related_id = ?", [$org, $type, $id]);
            DB::query("UPDATE activities SET body = NULL, meta = NULL WHERE organization_id = ? AND subject_type = ? AND subject_id = ?", [$org, $type, $id]);
            // Unified Inbox: threads linked to the record or using its email / phone lose address and preview.
            \App\Services\Inbox::erase($type, $id, $record['email'] ?? null, $record['phone'] ?? null, $record['mobile'] ?? null);
            DB::insert('privacy_requests', [
                'organization_id' => $org, 'subject_type' => $type, 'subject_id' => $id, 'subject_email' => null,
                'type' => 'erasure', 'status' => 'completed', 'requested_by' => Auth::id(), 'notes' => 'Personal data anonymised', 'created_at' => DB::now(),
            ]);
        });
        Activity::log($type, $id, 'privacy', 'Personal data erased (GDPR right to erasure)');
        Audit::log('privacy.erase', $type, $id, 'Personal data erased');
        return $this->redirect($def[3] . $id, 'Personal data erased.');
    }

    /** Full JSON export of the organization's CRM data, streamed table by table. */
    public function orgExport(Request $request): Response
    {
        Auth::authorize('settings.manage');
        if (!Auth::isOrgAdmin()) {
            // Dumps every record of the organization regardless of data scope: organization admins only.
            throw new \App\Core\HttpException(403, 'Only organization admins can export all organization data.');
        }
        Audit::log('privacy.org_export', 'organization', Tenant::id(), 'Full organization data export');
        $org = Tenant::id();
        $tables = ['leads', 'contacts', 'companies', 'customers', 'deals', 'tasks', 'notes', 'products'];
        $tmp = tempnam(sys_get_temp_dir(), 'orgexp');
        $fh = fopen($tmp, 'w');
        fwrite($fh, '{"exported_at":' . json_encode(gmdate('c')) . ',"organization":' . json_encode(Tenant::org()['name']));
        foreach ($tables as $t) {
            fwrite($fh, ',' . json_encode($t) . ':[');
            $last = 0;
            $first = true;
            do {
                $rows = DB::select("SELECT * FROM `$t` WHERE organization_id = ? AND id > ? ORDER BY id LIMIT 500", [$org, $last]);
                foreach ($rows as $r) {
                    $last = (int) $r['id'];
                    fwrite($fh, ($first ? '' : ',') . json_encode($r, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR));
                    $first = false;
                }
            } while (count($rows) === 500);
            fwrite($fh, ']');
        }
        fwrite($fh, '}');
        fclose($fh);
        register_shutdown_function(static fn () => @unlink($tmp));
        return Response::file($tmp, 'crm-export-' . gmdate('Ymd') . '.json', 'application/json');
    }
}
