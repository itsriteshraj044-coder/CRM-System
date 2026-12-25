<?php
declare(strict_types=1);

namespace App\Controllers\Org;

use App\Controllers\Controller;
use App\Core\Auth;
use App\Core\DB;
use App\Core\HttpException;
use App\Core\Modules;
use App\Core\QueryBuilder;
use App\Core\Request;
use App\Core\Response;
use App\Core\Tenant;
use App\Core\ValidationException;
use App\Core\Validator;
use App\Models\Campaign;
use App\Models\MessageTemplate;
use App\Services\Audit;
use App\Services\Campaigns;

/**
 * Campaigns (bulk email / WhatsApp / SMS to a filtered audience) and reusable message templates.
 * Visibility: users with an "all" data scope see every campaign of the organization; others only the campaigns
 * created by users inside their scope (recipient lists contain contact data). The audience a sender can target is
 * limited to records owned by users in the sender's data scope.
 */
final class CampaignController extends Controller
{
    private const TABS = ['' => 'All', 'draft' => 'Drafts', 'scheduled' => 'Scheduled', 'sending' => 'Sending', 'sent' => 'Sent'];

    // ================================================================== campaigns

    private function scoped(): QueryBuilder
    {
        $q = Campaign::query('c');
        $ids = Auth::visibleUserIds();
        if ($ids) {
            $q->whereIn('c.created_by', $ids);
        }
        return $q;
    }

    private function findVisible(int $id): array
    {
        $c = Campaign::find($id);
        $ids = Auth::visibleUserIds();
        if (!$c || ($ids && !in_array((int) $c['created_by'], $ids, true))) {
            throw new HttpException(404, 'Campaign not found.');
        }
        return $c;
    }

    /** Channels the organization can use (their communication module must be enabled). */
    private function channels(): array
    {
        return array_filter(Campaigns::CHANNELS, fn ($label, $key) => Modules::enabled($key), ARRAY_FILTER_USE_BOTH);
    }

    public function index(Request $request): Response
    {
        Auth::authorize('campaigns.view');
        $tab = array_key_exists($request->str('status'), self::TABS) ? $request->str('status') : '';
        $q = $this->scoped()->select('c.*', 'u.name AS creator_name')->join('LEFT JOIN users u ON u.id = c.created_by');
        if ($tab !== '') {
            $q->where('c.status', $tab);
        }
        if (isset(Campaigns::CHANNELS[$request->str('channel')])) {
            $q->where('c.channel', $request->str('channel'));
        }
        $q->search(['c.name', 'c.subject'], $request->str('q'));
        $p = $q->orderBy('c.id', 'DESC')->paginate($request->int('page', 1), 20);

        $agg = $this->scoped()->select(
            'COUNT(*) AS total',
            "SUM(c.status = 'scheduled') AS scheduled",
            "SUM(c.status = 'sending') AS sending",
            'COALESCE(SUM(c.sent_count), 0) AS sent',
            'COALESCE(SUM(c.failed_count), 0) AS failed',
            'COALESCE(SUM(c.skipped_count), 0) AS skipped'
        )->first() ?? [];
        $stats = array_map('intval', $agg + ['total' => 0, 'scheduled' => 0, 'sending' => 0, 'sent' => 0, 'failed' => 0, 'skipped' => 0]);
        $tabCounts = [];
        foreach ($this->scoped()->select('c.status', 'COUNT(*) AS n')->groupBy('c.status')->get() as $r) {
            $tabCounts[$r['status']] = (int) $r['n'];
        }
        return $this->view('org/campaigns/index', [
            'title' => 'Campaigns', 'p' => $p, 'tab' => $tab, 'tabs' => self::TABS, 'tabCounts' => $tabCounts, 'stats' => $stats,
            'filters' => $request->query, 'templateCount' => MessageTemplate::count(),
        ]);
    }

    private function formData(array $campaign): array
    {
        $org = Tenant::id();
        return [
            'campaign' => $campaign,
            'channels' => $this->channels(),
            'entities' => Campaigns::entities(),
            'templates' => DB::select('SELECT id, name, channel, subject, body, wa_template FROM message_templates WHERE organization_id = ? ORDER BY name', [$org]),
            'statuses' => DB::select('SELECT id, name FROM lead_statuses WHERE organization_id = ? ORDER BY sort_order, name', [$org]),
            'sources' => DB::select('SELECT id, name FROM lead_sources WHERE organization_id = ? ORDER BY sort_order, name', [$org]),
            'users' => $this->users(),
        ];
    }

    /** Owners the current user may filter on (inside the data scope). */
    private function users(): array
    {
        $q = DB::table('users')->select('id', 'name')->where('organization_id', Tenant::id())->whereNull('deleted_at')->where('status', 'active');
        $ids = Auth::visibleUserIds();
        if ($ids) {
            $q->whereIn('id', $ids);
        }
        return $q->orderBy('name')->get();
    }

    public function create(Request $request): Response
    {
        Auth::authorize('campaigns.create');
        $campaign = ['channel' => (string) array_key_first($this->channels()), 'audience' => ['entity' => 'lead'], 'template_id' => $request->int('template_id') ?: null];
        if ($campaign['template_id'] && ($t = MessageTemplate::find($campaign['template_id']))) {
            $campaign = ['channel' => $t['channel'], 'subject' => $t['subject'], 'body' => $t['body'], 'wa_template' => Campaigns::waTemplateOf($t) ?: null] + $campaign;
        } else {
            $campaign['template_id'] = null;
        }
        return $this->view('org/campaigns/form', ['title' => 'New campaign'] + $this->formData($campaign));
    }

    /** Validated campaign fields (name, channel, template, subject, body, audience). */
    private function validated(Request $request): array
    {
        $channels = $this->channels();
        if (!$channels) {
            throw new ValidationException(['channel' => 'No messaging channel (Email, WhatsApp, SMS) is enabled for your organization.'], $request->all());
        }
        $v = Validator::validate($request->all(), [
            'name' => 'required|max:190',
            'channel' => 'required|in:' . implode(',', array_keys($channels)),
            'template_id' => 'nullable|integer',
            'subject' => 'nullable|max:255',
            'body' => 'nullable|max:20000',
        ]);
        $templateId = null;
        $t = null;
        if (!empty($v['template_id'])) {
            $t = MessageTemplate::find((int) $v['template_id']);
            if (!$t) {
                throw new ValidationException(['template_id' => 'Template is invalid.'], $request->all());
            }
            $templateId = (int) $t['id'];
            if (($v['body'] ?? null) === null) {
                $v['body'] = $t['body'];
                $v['subject'] = ($v['subject'] ?? null) ?? $t['subject'];
            }
        }
        $errors = [];
        // WhatsApp: an approved template (works any time) or free text (only inside Meta's 24h service window).
        $waTemplate = null;
        if ($v['channel'] === 'whatsapp') {
            $mode = $request->str('wa_mode');
            if ($mode === '' && $t && Campaigns::hasWaTemplate($t) && !$request->has('wa_template')) {
                $mode = 'template';
                $waInput = Campaigns::waTemplateOf($t);
            } else {
                $waInput = $request->input('wa_template');
            }
            if ($mode === 'template') {
                [$waTemplate, $waError] = Campaigns::waTemplateFromInput($waInput);
                if ($waError || !$waTemplate) {
                    $errors['wa_template'] = $waError ?? 'Enter the approved template name.';
                }
            }
        }
        if ($waTemplate === null && (($v['body'] ?? null) === null || trim((string) $v['body']) === '')) {
            $errors['body'] = 'Message is required (write one or pick a template).';
        }
        if ($v['channel'] === 'email' && trim((string) ($v['subject'] ?? '')) === '') {
            $errors['subject'] = 'Subject is required for email campaigns.';
        }
        if ($errors) {
            throw new ValidationException($errors, $request->all());
        }
        $audience = Campaigns::audienceFromInput($request->input('audience'));
        if (!Campaigns::entities()) {
            throw new ValidationException(['audience' => 'No audience module is enabled.'], $request->all());
        }
        return [
            'name' => $v['name'], 'channel' => $v['channel'], 'template_id' => $templateId,
            'subject' => $v['channel'] === 'email' ? mb_substr((string) $v['subject'], 0, 255) : null,
            'body' => (string) ($v['body'] ?? ''), 'wa_template' => $waTemplate,
            'sms_optout_suffix' => $request->has('sms_optout_suffix') ? ($request->bool('sms_optout_suffix') ? 1 : 0) : 1,
            'audience' => $audience,
        ];
    }

    public function store(Request $request): Response
    {
        Auth::authorize('campaigns.create');
        $data = $this->validated($request);
        $id = Campaign::create($data + ['status' => 'draft', 'created_by' => Auth::id()]);
        Audit::log('campaign.created', 'campaign', $id, 'Created campaign: ' . $data['name']);
        return $this->redirect('/campaigns/' . $id, 'Campaign saved as a draft. Check the audience, then send or schedule it.');
    }

    public function show(Request $request, int $id): Response
    {
        Auth::authorize('campaigns.view');
        $c = $this->findVisible($id);
        $org = Tenant::id();
        $rstatus = isset(Campaigns::RECIPIENT_STATUSES[$request->str('rstatus')]) ? $request->str('rstatus') : '';
        $rq = DB::table('campaign_recipients')->where('organization_id', $org)->where('campaign_id', $id);
        if ($rstatus !== '') {
            $rq->where('status', $rstatus);
        }
        $rq->search(['name', 'address'], $request->str('q'));
        $recipients = $rq->orderBy('id')->paginate($request->int('page', 1), 50);
        $preview = null;
        if (in_array($c['status'], ['draft', 'scheduled'], true)) {
            $preview = Campaigns::count($c['channel'], $c['audience'], $c['status'] === 'scheduled' ? (array) ($c['audience']['scope'] ?? []) : Auth::visibleUserIds());
        }
        $pending = (int) DB::value("SELECT COUNT(*) FROM campaign_recipients WHERE organization_id = ? AND campaign_id = ? AND status = 'pending'", [$org, $id]);
        return $this->view('org/campaigns/show', [
            'title' => $c['name'], 'c' => $c, 'recipients' => $recipients, 'rstatus' => $rstatus, 'filters' => $request->query,
            'preview' => $preview, 'pending' => $pending, 'audienceText' => Campaigns::describe($c['audience']),
            'template' => $c['template_id'] ? MessageTemplate::find((int) $c['template_id']) : null,
            'creator' => $c['created_by'] ? DB::value('SELECT name FROM users WHERE id = ? AND organization_id = ?', [$c['created_by'], $org]) : null,
            'orgName' => (string) (Tenant::org()['name'] ?? ''),
        ]);
    }

    public function edit(Request $request, int $id): Response
    {
        Auth::authorize('campaigns.edit');
        $c = $this->findVisible($id);
        if (!in_array($c['status'], ['draft', 'scheduled'], true)) {
            return $this->redirect('/campaigns/' . $id, 'Only draft or scheduled campaigns can be edited.', 'error');
        }
        return $this->view('org/campaigns/form', ['title' => 'Edit campaign'] + $this->formData($c));
    }

    public function update(Request $request, int $id): Response
    {
        Auth::authorize('campaigns.edit');
        $c = $this->findVisible($id);
        if (!in_array($c['status'], ['draft', 'scheduled'], true)) {
            return $this->redirect('/campaigns/' . $id, 'Only draft or scheduled campaigns can be edited.', 'error');
        }
        $data = $this->validated($request);
        // Editing a scheduled campaign returns it to draft: it must be re-scheduled by someone allowed to send.
        $data += ['status' => 'draft', 'scheduled_at' => null];
        $before = array_intersect_key($c, $data);
        $before['wa_template'] = ($before['wa_template'] ?? null) ?: null; // cast() turns NULL into []
        $changes = Audit::diff($before, $data);
        $done = DB::query(
            "UPDATE campaigns SET name = ?, channel = ?, template_id = ?, subject = ?, body = ?, wa_template = ?, sms_optout_suffix = ?, audience = ?, status = 'draft', scheduled_at = NULL, updated_at = ?
             WHERE id = ? AND organization_id = ? AND status IN ('draft', 'scheduled') AND deleted_at IS NULL",
            [$data['name'], $data['channel'], $data['template_id'], $data['subject'], $data['body'], DB::normalize($data['wa_template']), $data['sms_optout_suffix'],
                DB::normalize($data['audience']), DB::now(), $id, Tenant::id()]
        )->rowCount();
        if (!$done) {
            return $this->redirect('/campaigns/' . $id, 'This campaign has started sending and can no longer be edited.', 'error');
        }
        Audit::log('campaign.updated', 'campaign', $id, 'Updated campaign: ' . $data['name'], $changes);
        $msg = $c['status'] === 'scheduled' ? 'Campaign updated and moved back to draft. Schedule it again when ready.' : 'Campaign updated.';
        return $this->redirect('/campaigns/' . $id, $msg);
    }

    /** Send now (snapshot recipients; cron delivers in batches) or schedule for later. */
    public function send(Request $request, int $id): Response
    {
        Auth::authorize('campaigns.send');
        $c = $this->findVisible($id);
        if (!in_array($c['status'], ['draft', 'scheduled'], true)) {
            return $this->redirect('/campaigns/' . $id, 'This campaign has already been sent or cancelled.', 'error');
        }
        if (!isset($this->channels()[$c['channel']])) {
            return $this->redirect('/campaigns/' . $id, 'The ' . Campaigns::CHANNELS[$c['channel']] . ' channel is not enabled for your organization.', 'error');
        }
        $scope = Auth::visibleUserIds();
        if ($request->str('mode') === 'schedule') {
            $local = $request->str('scheduled_at');
            $at = $local !== '' ? to_utc($local) : null;
            if (!$at || strtotime($at . ' UTC') <= time()) {
                throw new ValidationException(['scheduled_at' => 'Pick a date and time in the future.'], $request->all());
            }
            $audience = $c['audience'];
            $audience['scope'] = $scope;
            $done = DB::query(
                "UPDATE campaigns SET status = 'scheduled', scheduled_at = ?, sent_by = ?, audience = ?, updated_at = ? WHERE id = ? AND organization_id = ? AND status IN ('draft', 'scheduled') AND deleted_at IS NULL",
                [$at, Auth::id(), DB::normalize($audience), DB::now(), $id, Tenant::id()]
            )->rowCount();
            if (!$done) {
                return $this->redirect('/campaigns/' . $id, 'This campaign has already started.', 'error');
            }
            Audit::log('campaign.scheduled', 'campaign', $id, 'Scheduled campaign "' . $c['name'] . '" for ' . $at . ' UTC');
            return $this->redirect('/campaigns/' . $id, 'Campaign scheduled for ' . fmt_datetime($at) . '.');
        }
        if (!Campaigns::start($id, $scope, Auth::id())) {
            return $this->redirect('/campaigns/' . $id, 'This campaign has already started.', 'error');
        }
        $row = Campaign::find($id);
        Audit::log('campaign.sent', 'campaign', $id, 'Started sending campaign "' . $c['name'] . '" to ' . (int) $row['total_recipients'] . ' recipients ('
            . (int) $row['skipped_count'] . ' skipped)');
        return $this->redirect('/campaigns/' . $id, 'Sending started. Messages go out in batches of ' . Campaigns::BATCH . ' every minute.');
    }

    public function cancel(Request $request, int $id): Response
    {
        Auth::authorize('campaigns.send');
        $c = $this->findVisible($id);
        if (!Campaigns::cancel($id)) {
            return $this->redirect('/campaigns/' . $id, 'Only scheduled or sending campaigns can be cancelled.', 'error');
        }
        Audit::log('campaign.cancelled', 'campaign', $id, 'Cancelled campaign: ' . $c['name']);
        return $this->redirect('/campaigns/' . $id, 'Campaign cancelled. Messages not yet sent were skipped.');
    }

    public function destroy(Request $request, int $id): Response
    {
        Auth::authorize('campaigns.delete');
        $c = $this->findVisible($id);
        if ($c['status'] === 'sending') {
            return $this->redirect('/campaigns/' . $id, 'Cancel the campaign before deleting it.', 'error');
        }
        Campaign::delete($id);
        Audit::log('campaign.deleted', 'campaign', $id, 'Deleted campaign: ' . $c['name']);
        return $this->redirect('/campaigns', 'Campaign deleted.');
    }

    /** Live audience size (JSON) for the builder: GET /campaigns/audience?channel=email&audience[entity]=lead... */
    public function audience(Request $request): Response
    {
        Auth::authorize('campaigns.view');
        $channel = isset(Campaigns::CHANNELS[$request->str('channel')]) ? $request->str('channel') : 'email';
        $audience = Campaigns::audienceFromInput($request->input('audience'));
        $count = Campaigns::count($channel, $audience, Auth::visibleUserIds());
        return $this->json($count + ['ok' => true, 'channel' => $channel, 'entity' => $audience['entity'] ?? null, 'summary' => Campaigns::describe($audience)]);
    }

    // ================================================================== templates

    public function templates(Request $request): Response
    {
        Auth::authorize('campaigns.view');
        $q = MessageTemplate::query('t')->select('t.*', 'u.name AS creator_name')->join('LEFT JOIN users u ON u.id = t.created_by');
        if (isset(Campaigns::CHANNELS[$request->str('channel')])) {
            $q->where('t.channel', $request->str('channel'));
        }
        $q->search(['t.name', 't.subject', 't.body'], $request->str('q'));
        return $this->view('org/campaigns/templates', [
            'title' => 'Message templates', 'p' => $q->orderBy('t.name')->paginate($request->int('page', 1), 25), 'filters' => $request->query,
        ]);
    }

    public function createTemplate(Request $request): Response
    {
        Auth::authorize('campaigns.edit');
        return $this->view('org/campaigns/template_form', ['title' => 'New template', 't' => ['channel' => 'email'], 'orgName' => (string) (Tenant::org()['name'] ?? '')]);
    }

    private function validatedTemplate(Request $request): array
    {
        $v = Validator::validate($request->all(), [
            'name' => 'required|max:190',
            'channel' => 'required|in:' . implode(',', array_keys(Campaigns::CHANNELS)),
            'subject' => 'nullable|max:255',
            'body' => 'nullable|max:20000',
        ], ['body' => 'Message']);
        if ($v['channel'] === 'email' && trim((string) ($v['subject'] ?? '')) === '') {
            throw new ValidationException(['subject' => 'Subject is required for email templates.'], $request->all());
        }
        // WhatsApp templates may also carry the approved Meta template (name, language, ordered body parameters).
        $waTemplate = null;
        if ($v['channel'] === 'whatsapp') {
            [$waTemplate, $waError] = Campaigns::waTemplateFromInput($request->input('wa_template'));
            if ($waError) {
                throw new ValidationException(['wa_template' => $waError], $request->all());
            }
        }
        if ($waTemplate === null && trim((string) ($v['body'] ?? '')) === '') {
            throw new ValidationException(['body' => 'Message is required.'], $request->all());
        }
        return ['name' => $v['name'], 'channel' => $v['channel'], 'subject' => $v['channel'] === 'email' ? $v['subject'] : null, 'body' => (string) ($v['body'] ?? ''), 'wa_template' => $waTemplate];
    }

    public function storeTemplate(Request $request): Response
    {
        Auth::authorize('campaigns.edit');
        $data = $this->validatedTemplate($request);
        $id = MessageTemplate::create($data + ['created_by' => Auth::id()]);
        Audit::log('message_template.created', 'message_template', $id, 'Created message template: ' . $data['name']);
        return $this->redirect('/campaigns/templates', 'Template saved.');
    }

    public function editTemplate(Request $request, int $id): Response
    {
        Auth::authorize('campaigns.edit');
        $t = MessageTemplate::findOrFail($id);
        return $this->view('org/campaigns/template_form', ['title' => 'Edit template', 't' => $t, 'orgName' => (string) (Tenant::org()['name'] ?? '')]);
    }

    public function updateTemplate(Request $request, int $id): Response
    {
        Auth::authorize('campaigns.edit');
        $t = MessageTemplate::findOrFail($id);
        $data = $this->validatedTemplate($request);
        MessageTemplate::update($id, $data);
        Audit::log('message_template.updated', 'message_template', $id, 'Updated message template: ' . $data['name'], Audit::diff($t, $data));
        return $this->redirect('/campaigns/templates', 'Template updated.');
    }

    public function destroyTemplate(Request $request, int $id): Response
    {
        Auth::authorize('campaigns.edit');
        $t = MessageTemplate::findOrFail($id);
        MessageTemplate::delete($id);
        Audit::log('message_template.deleted', 'message_template', $id, 'Deleted message template: ' . $t['name']);
        return $this->redirect('/campaigns/templates', 'Template deleted. Campaigns that used it keep their own copy of the message.');
    }
}
