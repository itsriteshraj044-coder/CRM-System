<?php
declare(strict_types=1);

namespace App\Controllers\Org;

use App\Controllers\Controller;
use App\Core\Auth;
use App\Core\DB;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Settings;
use App\Core\Tenant;
use App\Core\ValidationException;
use App\Models\LeadSource;
use App\Models\LeadStatus;
use App\Services\Audit;
use App\Services\Navigation;
use App\Services\TenantGuard;
use App\Services\Uploads;

/** Organization settings & customization (general, branding, lead statuses/sources, menu, web form, privacy). */
final class SettingsController extends Controller
{
    public const CURRENCIES = ['USD', 'EUR', 'GBP', 'INR', 'AED', 'AUD', 'CAD', 'SGD', 'JPY', 'SAR', 'ZAR', 'NGN', 'BRL', 'MYR', 'PHP', 'IDR', 'KES', 'PKR', 'BDT', 'NZD', 'CHF', 'MXN'];
    public const DATE_FORMATS = ['M d, Y' => 'Dec 15, 2026', 'd M Y' => '15 Dec 2026', 'd/m/Y' => '15/12/2026', 'm/d/Y' => '12/15/2026', 'Y-m-d' => '2026-12-15'];

    public function __construct()
    {
        Auth::authorize('settings.manage');
    }

    public function index(Request $request): Response
    {
        $org = Tenant::org();
        $orgId = Tenant::id();
        $statuses = DB::select('SELECT s.*, (SELECT COUNT(*) FROM leads l WHERE l.status_id = s.id AND l.deleted_at IS NULL) leads FROM lead_statuses s WHERE s.organization_id = ? ORDER BY s.sort_order, s.id', [$orgId]);
        $sources = DB::select('SELECT s.*, (SELECT COUNT(*) FROM leads l WHERE l.source_id = s.id AND l.deleted_at IS NULL) leads FROM lead_sources s WHERE s.organization_id = ? ORDER BY s.sort_order, s.name', [$orgId]);
        $key = Settings::org('webform.key');
        return $this->view('org/settings/index', [
            'title' => 'Settings', 'org' => $org, 'statuses' => $statuses, 'sources' => $sources,
            'users' => DB::select("SELECT id, name FROM users WHERE organization_id = ? AND status = 'active' AND deleted_at IS NULL ORDER BY name", [$orgId]),
            'menuItems' => Navigation::orgItems(), 'menuHidden' => (array) Settings::org('menu.hidden', []), 'menuLabels' => (array) Settings::org('menu.labels', []),
            'menuOrder' => (array) Settings::org('menu.order', []), 'brandingLocked' => Settings::org('branding.locked') === '1',
            'defaultOwner' => (int) Settings::org('leads.default_owner', 0), 'duplicateCheck' => Settings::org('leads.duplicate_check', '1') === '1',
            'webformKey' => $key, 'webformRedirect' => (string) Settings::org('webform.redirect_url', ''),
        ]);
    }

    public function updateGeneral(Request $request): Response
    {
        $d = $this->validate($request, [
            'name' => 'required|max:190', 'email' => 'nullable|email|max:190', 'phone' => 'nullable|phone', 'website' => 'nullable|url|max:255',
            'address' => 'nullable|max:500', 'country' => 'nullable|max:80', 'timezone' => 'required|max:64', 'currency' => 'required|in:' . implode(',', self::CURRENCIES),
            'date_format' => 'required|in:' . implode(',', array_keys(self::DATE_FORMATS)),
        ]);
        if (!in_array($d['timezone'], \DateTimeZone::listIdentifiers(), true)) {
            throw new ValidationException(['timezone' => 'Choose a valid timezone.'], $request->all());
        }
        $before = Tenant::org();
        DB::update('organizations', $d + ['updated_at' => DB::now()], ['id' => Tenant::id()]);
        Tenant::refresh();
        Audit::log('settings.general', 'organization', Tenant::id(), 'Updated organization profile', Audit::diff($before, $d));
        return $this->redirect('/settings#general', 'Organization settings saved.');
    }

    public function updateBranding(Request $request): Response
    {
        if (Settings::org('branding.locked') === '1') {
            throw new HttpException(403, 'Branding is managed by the platform administrator for your account.');
        }
        $d = $this->validate($request, ['custom_crm_name' => 'nullable|max:120', 'primary_color' => 'nullable|color']);
        $org = Tenant::org();
        $update = ['custom_crm_name' => $d['custom_crm_name'] ?? null, 'primary_color' => $d['primary_color'] ?? null, 'updated_at' => DB::now()];
        $img = Uploads::BRANDING_IMAGES; // no SVG (script-capable)
        if ($f = $request->file('logo')) {
            $up = Uploads::store($f, 'branding', $img, 2);
            Uploads::delete($org['logo_path']);
            $update['logo_path'] = $up['path'];
        } elseif ($request->bool('remove_logo')) {
            Uploads::delete($org['logo_path']);
            $update['logo_path'] = null;
        }
        if ($f = $request->file('favicon')) {
            $up = Uploads::store($f, 'branding', [...$img, 'ico'], 1);
            Uploads::delete($org['favicon_path']);
            $update['favicon_path'] = $up['path'];
        } elseif ($request->bool('remove_favicon')) {
            Uploads::delete($org['favicon_path']);
            $update['favicon_path'] = null;
        }
        DB::update('organizations', $update, ['id' => Tenant::id()]);
        Tenant::refresh();
        Audit::log('settings.branding', 'organization', Tenant::id(), 'Updated branding');
        return $this->redirect('/settings#branding', 'Branding updated.');
    }

    public function updateMenu(Request $request): Response
    {
        $items = Navigation::orgItems();
        $hidden = array_values(array_filter((array) $request->input('hidden', []), fn ($k) => isset($items[$k]) && !in_array($k, ['dashboard', 'settings'], true)));
        $labels = [];
        foreach ((array) $request->input('labels', []) as $k => $v) {
            $v = trim((string) $v);
            if (isset($items[$k]) && $v !== '' && $v !== $items[$k][0]) {
                $labels[$k] = mb_substr($v, 0, 40);
            }
        }
        $order = array_values(array_filter((array) $request->input('order', []), fn ($k) => isset($items[$k])));
        Settings::setOrg('menu.hidden', $hidden);
        Settings::setOrg('menu.labels', $labels);
        Settings::setOrg('menu.order', $order);
        Audit::log('settings.menu', 'organization', Tenant::id(), 'Customized sidebar menu');
        return $this->redirect('/settings#menu', 'Menu updated.');
    }

    public function updateLeadSettings(Request $request): Response
    {
        $owner = TenantGuard::id('users', $request->input('default_owner'), 'default_owner', 'Default owner');
        Settings::setOrg('leads.default_owner', (string) ($owner ?? ''));
        Settings::setOrg('leads.duplicate_check', $request->bool('duplicate_check') ? '1' : '0');
        if ($request->has('webform_redirect_url')) {
            $url = $request->str('webform_redirect_url');
            if ($url !== '' && !preg_match('#^https?://#i', $url)) {
                throw new ValidationException(['webform_redirect_url' => 'Redirect URL must start with http:// or https://'], $request->all());
            }
            Settings::setOrg('webform.redirect_url', mb_substr($url, 0, 500));
        }
        Audit::log('settings.leads', 'organization', Tenant::id(), 'Updated lead settings');
        return $this->redirect('/settings#' . ($request->has('webform_redirect_url') ? 'webform' : 'leads'), 'Lead settings saved.');
    }

    public function saveStatus(Request $request): Response
    {
        $d = $this->validate($request, ['id' => 'nullable|integer', 'name' => 'required|max:120', 'color' => 'required|color', 'type' => 'required|in:open,won,lost', 'is_default' => 'boolean']);
        $id = TenantGuard::id('lead_statuses', $d['id'] ?? null, 'id', 'Status');
        $row = ['name' => $d['name'], 'color' => $d['color'], 'is_won' => $d['type'] === 'won' ? 1 : 0, 'is_lost' => $d['type'] === 'lost' ? 1 : 0];
        DB::transaction(function () use (&$id, $row, $d) {
            if ($d['is_default']) {
                DB::query('UPDATE lead_statuses SET is_default = 0 WHERE organization_id = ?', [Tenant::id()]);
                $row['is_default'] = 1;
            }
            if ($id) {
                LeadStatus::update($id, $row);
            } else {
                $slug = slugify($d['name']);
                $base = $slug;
                $i = 2;
                while (DB::value('SELECT id FROM lead_statuses WHERE organization_id = ? AND slug = ?', [Tenant::id(), $slug])) {
                    $slug = $base . '-' . $i++;
                }
                $row['slug'] = $slug;
                $row['sort_order'] = (int) DB::value('SELECT COALESCE(MAX(sort_order),0) + 1 FROM lead_statuses WHERE organization_id = ?', [Tenant::id()]);
                $id = LeadStatus::create($row);
            }
        });
        Audit::log('settings.status_saved', 'lead_status', $id, 'Saved lead status ' . $d['name']);
        return $this->redirect('/settings#statuses', 'Lead status saved.');
    }

    public function deleteStatus(Request $request, int $id): Response
    {
        $status = LeadStatus::findOrFail($id);
        $inUse = (int) DB::value('SELECT COUNT(*) FROM leads WHERE organization_id = ? AND status_id = ?', [Tenant::id(), $id]);
        $target = TenantGuard::id('lead_statuses', $request->input('reassign_to'), 'reassign_to', 'Replacement status');
        if ($target === $id) {
            $target = null;
        }
        if ($inUse && !$target) {
            return $this->redirect('/settings#statuses', "This status is used by $inUse lead(s). Choose a status to move them to.", 'error');
        }
        if ((int) DB::value('SELECT COUNT(*) FROM lead_statuses WHERE organization_id = ?', [Tenant::id()]) <= 1) {
            return $this->redirect('/settings#statuses', 'You need at least one lead status.', 'error');
        }
        DB::transaction(function () use ($id, $target, $status) {
            if ($target) {
                DB::query('UPDATE leads SET status_id = ? WHERE organization_id = ? AND status_id = ?', [$target, Tenant::id(), $id]);
            }
            LeadStatus::delete($id);
            if ($status['is_default']) {
                $first = DB::value('SELECT id FROM lead_statuses WHERE organization_id = ? ORDER BY sort_order LIMIT 1', [Tenant::id()]);
                DB::update('lead_statuses', ['is_default' => 1], ['id' => $first, 'organization_id' => Tenant::id()]);
            }
        });
        Audit::log('settings.status_deleted', 'lead_status', $id, 'Deleted lead status ' . $status['name']);
        return $this->redirect('/settings#statuses', 'Lead status deleted.');
    }

    public function reorderStatuses(Request $request): Response
    {
        $ids = TenantGuard::ids('lead_statuses', (array) $request->input('order', []));
        $wanted = array_values(array_filter(array_map('intval', (array) $request->input('order', [])), fn ($i) => in_array($i, $ids, true)));
        foreach ($wanted as $pos => $sid) {
            DB::update('lead_statuses', ['sort_order' => $pos + 1], ['id' => $sid, 'organization_id' => Tenant::id()]);
        }
        return $this->done($request, 'Status order saved.', '/settings#statuses');
    }

    public function saveSource(Request $request): Response
    {
        $d = $this->validate($request, ['id' => 'nullable|integer', 'name' => 'required|max:120', 'color' => 'required|color']);
        $id = TenantGuard::id('lead_sources', $d['id'] ?? null, 'id', 'Source');
        if ($id) {
            $src = LeadSource::findOrFail($id);
            // system sources keep their name (integrations rely on the slug), colour can change
            LeadSource::update($id, $src['is_system'] ? ['color' => $d['color']] : ['name' => $d['name'], 'color' => $d['color']]);
        } else {
            $slug = slugify($d['name']);
            if (DB::value('SELECT id FROM lead_sources WHERE organization_id = ? AND slug = ?', [Tenant::id(), $slug])) {
                throw new ValidationException(['name' => 'A source with this name already exists.'], $request->all());
            }
            $id = LeadSource::create(['name' => $d['name'], 'slug' => $slug, 'color' => $d['color'], 'is_system' => 0,
                'sort_order' => (int) DB::value('SELECT COALESCE(MAX(sort_order),0) + 1 FROM lead_sources WHERE organization_id = ?', [Tenant::id()])]);
        }
        Audit::log('settings.source_saved', 'lead_source', $id, 'Saved lead source ' . $d['name']);
        return $this->redirect('/settings#sources', 'Lead source saved.');
    }

    public function deleteSource(Request $request, int $id): Response
    {
        $src = LeadSource::findOrFail($id);
        if ($src['is_system']) {
            return $this->redirect('/settings#sources', 'System sources are used by integrations and cannot be deleted.', 'error');
        }
        LeadSource::delete($id); // leads.source_id is set NULL by FK
        Audit::log('settings.source_deleted', 'lead_source', $id, 'Deleted lead source ' . $src['name']);
        return $this->redirect('/settings#sources', 'Lead source deleted.');
    }
}
