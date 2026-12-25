<?php
declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\Request;
use App\Core\Response;
use App\Core\Settings;
use App\Core\ValidationException;
use App\Services\Audit;
use App\Services\Comm\Mailer;
use App\Services\Uploads;

/** Platform-wide settings: white-label branding, outgoing mail, registration and billing defaults. */
final class SettingsController extends AdminController
{
    public function index(Request $request): Response
    {
        $s = fn ($k, $d = '') => Settings::platform($k, $d);
        return $this->view('admin/settings/index', [
            'title' => 'Platform settings',
            'branding' => ['name' => $s('branding.name', platform_name()), 'primary_color' => $s('branding.primary_color', '#4f46e5'), 'logo' => $s('branding.logo'), 'favicon' => $s('branding.favicon'), 'support_email' => $s('branding.support_email')],
            'mail' => [
                'driver' => $s('mail.driver', 'none'), 'host' => $s('mail.host'), 'port' => $s('mail.port', '587'), 'encryption' => $s('mail.encryption', 'tls'),
                'username' => $s('mail.username'), 'has_password' => (bool) $s('mail.password'), 'from_email' => $s('mail.from_email'), 'from_name' => $s('mail.from_name'),
            ],
            'general' => ['registration' => $s('registration.enabled', '0'), 'grace_days' => $s('billing.grace_days', '7'), 'tax_percent' => $s('billing.tax_percent', '0'), 'timezone' => $s('general.default_timezone', 'UTC'), 'default_plan' => $s('registration.default_plan')],
            'plans' => \App\Core\DB::select('SELECT id, name FROM plans WHERE is_active = 1 ORDER BY sort_order'),
        ]);
    }

    public function updateBranding(Request $request): Response
    {
        $data = $this->validate($request, ['name' => 'required|max:80', 'primary_color' => 'required|color', 'support_email' => 'nullable|email']);
        Settings::setPlatform('branding.name', $data['name']);
        Settings::setPlatform('branding.primary_color', $data['primary_color']);
        Settings::setPlatform('branding.support_email', (string) ($data['support_email'] ?? ''));
        $images = Uploads::BRANDING_IMAGES; // no SVG (script-capable) and no GIF
        foreach (['logo' => [$images, 2], 'favicon' => [[...$images, 'ico'], 1]] as $key => [$ext, $mb]) {
            if ($f = $request->file($key)) {
                $up = Uploads::store($f, 'branding', $ext, $mb);
                Uploads::delete(Settings::platform("branding.$key"));
                Settings::setPlatform("branding.$key", $up['path']);
            } elseif ($request->bool("remove_$key")) {
                Uploads::delete(Settings::platform("branding.$key"));
                Settings::setPlatform("branding.$key", '');
            }
        }
        Audit::log('platform.branding', 'platform', null, 'Updated platform branding');
        return $this->redirect('/admin/settings', 'Branding saved.');
    }

    public function updateMail(Request $request): Response
    {
        $data = $this->validate($request, [
            'driver' => 'required|in:none,smtp,mail', 'host' => 'nullable|max:190', 'port' => 'nullable|integer|minval:1|maxval:65535',
            'encryption' => 'required|in:tls,ssl,none', 'username' => 'nullable|max:190', 'password' => 'nullable|max:255',
            'from_email' => 'nullable|email', 'from_name' => 'nullable|max:120',
        ]);
        if ($data['driver'] !== 'none' && empty($data['from_email'])) {
            throw new ValidationException(['from_email' => 'From email is required to send mail.'], $request->all());
        }
        if ($data['driver'] === 'smtp' && empty($data['host'])) {
            throw new ValidationException(['host' => 'SMTP host is required.'], $request->all());
        }
        foreach (['driver', 'host', 'port', 'encryption', 'username', 'from_email', 'from_name'] as $k) {
            Settings::setPlatform("mail.$k", (string) ($data[$k] ?? ''));
        }
        if (!empty($data['password'])) {
            Settings::setPlatform('mail.password', $data['password'], true);
        } elseif ($request->bool('clear_password')) {
            Settings::setPlatform('mail.password', '');
        }
        Audit::log('platform.mail', 'platform', null, 'Updated platform mail settings (driver: ' . $data['driver'] . ')');
        return $this->redirect('/admin/settings#mail', 'Mail settings saved.');
    }

    public function testMail(Request $request): Response
    {
        $data = $this->validate($request, ['to' => 'required|email']);
        $res = Mailer::send($data['to'], 'Test email from ' . platform_name(), '<p>This is a test email confirming that outgoing mail is configured correctly.</p><p>Sent ' . gmdate('Y-m-d H:i') . ' UTC.</p>', ['organization_id' => null]);
        return $res['ok'] ? $this->redirect('/admin/settings#mail', 'Test email sent to ' . $data['to'] . '.') : $this->redirect('/admin/settings#mail', 'Sending failed: ' . $res['error'], 'error');
    }

    public function updateGeneral(Request $request): Response
    {
        $data = $this->validate($request, [
            'registration' => 'boolean', 'grace_days' => 'required|integer|minval:0|maxval:90', 'tax_percent' => 'required|numeric|minval:0|maxval:100',
            'timezone' => 'required|max:64', 'default_plan' => 'nullable|integer',
        ]);
        if (!in_array($data['timezone'], \DateTimeZone::listIdentifiers(), true)) {
            throw new ValidationException(['timezone' => 'Invalid timezone.'], $request->all());
        }
        Settings::setPlatform('registration.enabled', $data['registration'] ? '1' : '0');
        Settings::setPlatform('billing.grace_days', (string) $data['grace_days']);
        Settings::setPlatform('billing.tax_percent', (string) $data['tax_percent']);
        Settings::setPlatform('general.default_timezone', $data['timezone']);
        Settings::setPlatform('registration.default_plan', (string) ($data['default_plan'] ?? ''));
        Audit::log('platform.general', 'platform', null, 'Updated general platform settings', $data);
        return $this->redirect('/admin/settings#general', 'Settings saved.');
    }
}
