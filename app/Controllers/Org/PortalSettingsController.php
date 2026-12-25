<?php
declare(strict_types=1);

namespace App\Controllers\Org;

use App\Controllers\Controller;
use App\Core\Auth;
use App\Core\Request;
use App\Core\Response;
use App\Core\Settings;
use App\Core\Tenant;
use App\Core\Validator;
use App\Services\Audit;
use App\Services\Portal;

/** Organization settings of the Customer Portal (permission portal.manage). */
final class PortalSettingsController extends Controller
{
    public function index(Request $request): Response
    {
        Auth::authorize('portal.manage');
        $org = Tenant::org();
        $settings = Portal::settings(Tenant::id());
        $available = [];
        foreach (Portal::SECTIONS as $key => $label) {
            $available[$key] = in_array($key, Portal::activeSections(Tenant::id(), ['sections' => [$key]]), true);
        }
        return $this->view('org/portal/settings', [
            'title' => 'Customer Portal', 'settings' => $settings, 'available' => $available,
            'portalUrl' => url(Portal::url((string) $org['slug'])),
        ]);
    }

    public function update(Request $request): Response
    {
        Auth::authorize('portal.manage');
        $v = Validator::validate($request->all(), [
            'enabled' => 'boolean', 'allow_new_tickets' => 'boolean',
            'headline' => 'nullable|max:150', 'welcome' => 'nullable|max:1000', 'sections' => 'nullable|array',
        ], ['welcome' => 'Welcome text']);
        $before = Portal::settings(Tenant::id());
        $sections = array_values(array_intersect(array_keys(Portal::SECTIONS), array_map('strval', array_filter((array) ($v['sections'] ?? []), 'is_scalar'))));
        $after = [
            'enabled' => !empty($v['enabled']) && (string) $v['enabled'] !== '0',
            'headline' => trim((string) ($v['headline'] ?? '')),
            'welcome' => trim((string) ($v['welcome'] ?? '')),
            'sections' => $sections,
            'allow_new_tickets' => !empty($v['allow_new_tickets']) && (string) $v['allow_new_tickets'] !== '0',
        ];
        Settings::setOrg('portal.enabled', $after['enabled'] ? '1' : '0');
        Settings::setOrg('portal.headline', $after['headline']);
        Settings::setOrg('portal.welcome', $after['welcome']);
        Settings::setOrg('portal.sections', $sections);
        Settings::setOrg('portal.allow_new_tickets', $after['allow_new_tickets'] ? '1' : '0');
        Audit::log('portal.settings_updated', 'settings', null, 'Updated customer portal settings', Audit::diff($before, $after));
        return $this->redirect('/portal-settings', $after['enabled'] ? 'Portal settings saved. Your client portal is live.' : 'Portal settings saved. The portal is switched off.');
    }
}
