<?php
declare(strict_types=1);

namespace App\Controllers\Org;

use App\Controllers\Controller;
use App\Core\Auth;
use App\Core\DB;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Tenant;
use App\Core\Validator;
use App\Services\Activity;
use App\Services\Audit;
use App\Services\Billing\PlanLimits;
use App\Services\Comm\Channels;
use App\Services\Comm\Mailer;
use App\Services\LeadService;
use App\Services\Uploads;

/**
 * Polymorphic record actions shared by leads, contacts, companies, customers and deals:
 * notes / interaction logging, attachments, and outbound email / WhatsApp / SMS.
 */
final class RecordController extends Controller
{
    /** type => [table, model class, permission prefix, url prefix, label] */
    public const TYPES = [
        'lead' => ['leads', \App\Models\Lead::class, 'leads', '/leads/', 'Lead'],
        'contact' => ['contacts', \App\Models\Contact::class, 'contacts', '/contacts/', 'Contact'],
        'company' => ['companies', \App\Models\Company::class, 'companies', '/companies/', 'Company'],
        'customer' => ['customers', \App\Models\Customer::class, 'customers', '/customers/', 'Customer'],
        'deal' => ['deals', \App\Models\Deal::class, 'deals', '/deals/', 'Deal'],
    ];

    /**
     * Load a record of $type the current user may see (404 otherwise) and require "<perm>.<action>".
     * @return array{0: array, 1: array} [record, type definition]
     */
    public static function resolve(string $type, int $id, string $action = 'view'): array
    {
        $def = self::TYPES[$type] ?? throw new HttpException(404);
        Auth::authorize($def[2] . '.view');
        if ($action !== 'view') {
            Auth::authorize($def[2] . '.' . $action);
        }
        $record = $def[1]::find($id);
        if (!$record || !Auth::canSeeOwner(isset($record['owner_id']) ? ($record['owner_id'] !== null ? (int) $record['owner_id'] : null) : null)) {
            throw new HttpException(404, $def[4] . ' not found.');
        }
        return [$record, $def];
    }

    public static function recordEmail(string $type, array $r): ?string
    {
        if ($type === 'deal') {
            return $r['contact_id'] ? DB::value('SELECT email FROM contacts WHERE id = ? AND organization_id = ?', [$r['contact_id'], Tenant::id()]) : null;
        }
        return $r['email'] ?? null;
    }

    public static function recordPhone(string $type, array $r): ?string
    {
        if ($type === 'deal') {
            return $r['contact_id'] ? DB::value('SELECT COALESCE(mobile, phone) FROM contacts WHERE id = ? AND organization_id = ?', [$r['contact_id'], Tenant::id()]) : null;
        }
        return !empty($r['mobile']) ? $r['mobile'] : ($r['phone'] ?? null);
    }

    public function addNote(Request $request, string $type, int $id): Response
    {
        [, $def] = self::resolve($type, $id, 'edit');
        $data = Validator::validate($request->all(), [
            'body' => 'required|max:10000', 'kind' => 'nullable|in:note,call,email,meeting',
            'outcome' => 'nullable|max:120', 'duration' => 'nullable|integer', 'direction' => 'nullable|in:inbound,outbound',
        ], ['body' => 'Note']);
        $kind = $data['kind'] ?? 'note';
        if ($kind === 'note') {
            DB::insert('notes', [
                'organization_id' => Tenant::id(), 'user_id' => Auth::id(), 'notable_type' => $type, 'notable_id' => $id,
                'body' => $data['body'], 'created_at' => DB::now(), 'updated_at' => DB::now(),
            ]);
            Activity::log($type, $id, 'note', 'Note added', $data['body']);
        } else {
            $titles = ['call' => 'Call logged', 'email' => 'Email logged', 'meeting' => 'Meeting logged'];
            $title = $titles[$kind] . (!empty($data['outcome']) ? ' — ' . $data['outcome'] : '');
            Activity::log($type, $id, $kind, $title, $data['body'], array_filter([
                'outcome' => $data['outcome'] ?? null, 'duration_min' => $data['duration'] ?? null, 'direction' => $data['direction'] ?? null,
            ]));
            if ($type === 'lead') {
                LeadService::touch($id);
            }
        }
        return $this->done($request, ucfirst($kind) . ' saved.', $def[3] . $id);
    }

    private function note(int $id): array
    {
        $note = DB::first('SELECT * FROM notes WHERE id = ? AND organization_id = ?', [$id, Tenant::id()]);
        if (!$note) {
            throw new HttpException(404, 'Note not found.');
        }
        return $note;
    }

    public function deleteNote(Request $request, int $id): Response
    {
        $note = $this->note($id);
        [, $def] = self::resolve($note['notable_type'], (int) $note['notable_id']);
        if ((int) $note['user_id'] !== Auth::id()) {
            Auth::authorize($def[2] . '.edit');
        }
        DB::delete('notes', ['id' => $id, 'organization_id' => Tenant::id()]);
        return $this->done($request, 'Note deleted.', $def[3] . $note['notable_id']);
    }

    public function pinNote(Request $request, int $id): Response
    {
        $note = $this->note($id);
        [, $def] = self::resolve($note['notable_type'], (int) $note['notable_id'], 'edit');
        DB::update('notes', ['is_pinned' => $note['is_pinned'] ? 0 : 1, 'updated_at' => DB::now()], ['id' => $id, 'organization_id' => Tenant::id()]);
        return $this->done($request, $note['is_pinned'] ? 'Note unpinned.' : 'Note pinned.', $def[3] . $note['notable_id']);
    }

    public function upload(Request $request, string $type, int $id): Response
    {
        [, $def] = self::resolve($type, $id, 'edit');
        $file = $request->file('file');
        if (!$file) {
            throw new HttpException(422, 'Please choose a file to upload.');
        }
        PlanLimits::ensure('storage_mb', max(1, (int) ceil(((int) $file['size']) / 1048576)));
        $stored = Uploads::store($file, 'org-' . Tenant::id() . '/attachments');
        $aid = DB::insert('attachments', [
            'organization_id' => Tenant::id(), 'user_id' => Auth::id(), 'attachable_type' => $type, 'attachable_id' => $id,
            'original_name' => $stored['original_name'], 'path' => $stored['path'], 'mime' => $stored['mime'], 'size' => $stored['size'],
            'created_at' => DB::now(), 'updated_at' => DB::now(),
        ]);
        Activity::log($type, $id, 'attachment', 'File uploaded: ' . $stored['original_name'], null, ['attachment_id' => $aid]);
        return $this->done($request, 'File uploaded.', $def[3] . $id, ['id' => $aid]);
    }

    private function attachment(int $id): array
    {
        $a = DB::first('SELECT * FROM attachments WHERE id = ? AND organization_id = ?', [$id, Tenant::id()]);
        if (!$a) {
            throw new HttpException(404, 'File not found.');
        }
        return $a;
    }

    public function download(Request $request, int $id): Response
    {
        $a = $this->attachment($id);
        self::resolve($a['attachable_type'], (int) $a['attachable_id']);
        $abs = Uploads::absolute($a['path']);
        if (!is_file($abs)) {
            throw new HttpException(404, 'The file is missing from storage.');
        }
        $inline = str_starts_with($a['mime'], 'image/') && $a['mime'] !== 'image/svg+xml' || $a['mime'] === 'application/pdf';
        return Response::file($abs, $a['original_name'], $a['mime'], $inline && $request->bool('inline'));
    }

    public function deleteAttachment(Request $request, int $id): Response
    {
        $a = $this->attachment($id);
        [, $def] = self::resolve($a['attachable_type'], (int) $a['attachable_id'], 'edit');
        Uploads::delete($a['path']);
        DB::delete('attachments', ['id' => $id, 'organization_id' => Tenant::id()]);
        Activity::log($a['attachable_type'], (int) $a['attachable_id'], 'attachment', 'File deleted: ' . $a['original_name']);
        return $this->done($request, 'File deleted.', $def[3] . $a['attachable_id']);
    }

    public function send(Request $request, string $type, int $id, string $channel): Response
    {
        [$record, $def] = self::resolve($type, $id);
        Auth::authorize('communication.send');
        $back = $def[3] . $id;
        if ($channel === 'email') {
            $data = Validator::validate($request->all(), ['subject' => 'required|max:200', 'body' => 'required|max:20000']);
            $to = self::recordEmail($type, $record);
            if (!$to) {
                return $this->redirect($back, 'This record has no email address.', 'error');
            }
            $res = Mailer::send($to, $data['subject'], nl2br(e($data['body'])), ['related_type' => $type, 'related_id' => $id, 'user_id' => Auth::id(), 'reply_to' => Auth::user()['email']]);
            Activity::log($type, $id, 'email', ($res['ok'] ? 'Email sent: ' : 'Email failed: ') . $data['subject'], $data['body'], array_filter(['to' => $to, 'error' => $res['error'], 'log_id' => $res['log_id']]));
        } else {
            $data = Validator::validate($request->all(), ['text' => 'nullable|max:4000', 'template' => 'nullable|max:120', 'language' => 'nullable|max:20', 'params' => 'nullable|max:1000']);
            $phone = self::recordPhone($type, $record);
            if (!$phone) {
                return $this->redirect($back, 'This record has no phone number.', 'error');
            }
            if ($channel === 'whatsapp') {
                if (empty($data['template']) && empty($data['text'])) {
                    return $this->redirect($back, 'Enter a message or a template name.', 'error');
                }
                $msg = !empty($data['template'])
                    ? ['template' => $data['template'], 'language' => $data['language'] ?: 'en_US', 'params' => array_values(array_filter(array_map('trim', explode(',', (string) ($data['params'] ?? ''))), 'strlen'))]
                    : ['text' => $data['text']];
                $res = Channels::whatsapp($phone, $msg, ['related_type' => $type, 'related_id' => $id]);
                $body = $msg['text'] ?? ('Template: ' . $msg['template']);
            } else {
                if (empty($data['text'])) {
                    return $this->redirect($back, 'Enter a message.', 'error');
                }
                $res = Channels::sms($phone, $data['text'], ['related_type' => $type, 'related_id' => $id]);
                $body = $data['text'];
            }
            $label = $channel === 'whatsapp' ? 'WhatsApp' : 'SMS';
            Activity::log($type, $id, $channel, $label . ($res['ok'] ? ' sent' : ' failed'), $body, array_filter(['to' => $phone, 'error' => $res['error'], 'log_id' => $res['log_id']]));
        }
        if ($res['ok'] && $type === 'lead') {
            LeadService::touch($id);
        }
        Audit::log('record.message_' . $channel, $type, $id, $res['ok'] ? 'Message sent' : 'Message failed');
        if ($request->wantsJson()) {
            return $this->json(['ok' => $res['ok'], 'message' => $res['ok'] ? 'Message sent.' : $res['error']], $res['ok'] ? 200 : 422);
        }
        return $res['ok'] ? $this->redirect($back, 'Message sent.') : $this->redirect($back, 'Message could not be sent: ' . $res['error'], 'error');
    }
}
