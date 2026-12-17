<?php
declare(strict_types=1);

namespace App\Controllers\Org;

use App\Controllers\Controller;
use App\Core\Auth;
use App\Core\Crypto;
use App\Core\DB;
use App\Core\HttpException;
use App\Core\Modules;
use App\Core\RateLimiter;
use App\Core\Request;
use App\Core\Response;
use App\Core\Settings;
use App\Core\Tenant;
use App\Services\Audit;
use App\Services\Billing\PlanLimits;
use App\Services\LeadService;

/**
 * Website lead-capture endpoint. Each organization gets a secret form key (Settings → Web form);
 * any HTML form can POST to /f/{key}. Includes honeypot spam protection and IP rate limiting.
 */
final class WebFormController extends Controller
{
    public function regenerate(Request $request): Response
    {
        Auth::authorize('settings.manage');
        $key = Crypto::randomToken(18);
        Settings::setOrg('webform.key', $key);
        if ($request->has('redirect_url')) {
            $u = $request->str('redirect_url');
            Settings::setOrg('webform.redirect_url', filter_var($u, FILTER_VALIDATE_URL) && preg_match('#^https?://#', $u) ? $u : '');
        }
        Audit::log('webform.key_regenerated', 'organization', Tenant::id(), 'Web form key regenerated (old embeds stop working)');
        return $this->done($request, 'New web form key generated. Update the form action on your website.', '/settings#webform', ['key' => $key, 'action' => url('/f/' . $key)]);
    }

    /** Embed snippet for the settings page. */
    public static function snippet(string $key): string
    {
        $action = url('/f/' . $key);
        return <<<HTML
<form method="post" action="$action">
  <input name="full_name" placeholder="Your name" required>
  <input name="email" type="email" placeholder="Email">
  <input name="phone" placeholder="Phone">
  <textarea name="message" placeholder="How can we help?"></textarea>
  <label><input type="checkbox" name="consent" value="1"> I agree to be contacted</label>
  <input name="website_url" style="display:none" tabindex="-1" autocomplete="off">
  <input type="hidden" name="redirect" value="https://your-site.com/thank-you">
  <button type="submit">Send</button>
</form>
HTML;
    }

    public function submit(Request $request, string $key): Response
    {
        $orgId = DB::value(
            "SELECT s.organization_id FROM organization_settings s JOIN organizations o ON o.id = s.organization_id
             WHERE s.`key` = 'webform.key' AND s.`value` = ? AND o.deleted_at IS NULL AND o.status IN ('active','trial')",
            [$key]
        );
        if (!$orgId || strlen($key) < 16) {
            throw new HttpException(404, 'Form not found.');
        }
        if (!RateLimiter::attempt('webform:' . $request->ip() . ':' . $key, 20, 3600)) {
            throw new HttpException(429, 'Too many submissions. Please try again later.');
        }
        $orgId = (int) $orgId;
        Tenant::set($orgId);

        // Honeypot: bots fill hidden fields. Pretend success, store nothing.
        if ($request->str('website_url') !== '') {
            return $this->thanks($request, $orgId);
        }
        $s = fn (string $k, int $max = 190) => mb_substr(strip_tags($request->str($k)), 0, $max);
        $email = $s('email');
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return $this->fail($request, 'Please enter a valid email address.');
        }
        $data = [
            'full_name' => $s('full_name') ?: trim($s('first_name') . ' ' . $s('last_name')),
            'first_name' => $s('first_name') ?: null, 'last_name' => $s('last_name') ?: null,
            'email' => $email ?: null, 'phone' => $s('phone', 40) ?: null, 'company_name' => $s('company') ?: null,
            'city' => $s('city', 120) ?: null, 'description' => $s('message', 5000) ?: null,
            'utm_source' => $s('utm_source', 120) ?: null, 'utm_medium' => $s('utm_medium', 120) ?: null, 'utm_campaign' => $s('utm_campaign') ?: null,
            'source_id' => LeadService::sourceIdBySlug('website'), 'created_by' => null,
        ];
        if (!$data['email'] && !$data['phone']) {
            return $this->fail($request, 'Please provide an email address or phone number.');
        }
        if ($request->bool('consent')) {
            $data += ['consent_marketing' => 1, 'consent_at' => DB::now(), 'consent_source' => 'web form'];
        }
        if (!Modules::enabled('leads', $orgId)) {
            throw new HttpException(404, 'Form not found.');
        }
        if (!PlanLimits::canAdd('leads')) {
            \App\Services\Notifier::notifyAdmins('plan.limit', 'Website lead rejected: plan lead limit reached', 'A website form submission from ' . ($data['email'] ?? $data['phone']) . ' could not be saved because your plan lead limit was reached.', '/billing');
            return $this->fail($request, 'We could not process your request right now. Please contact us directly.');
        }
        $id = LeadService::create(array_filter($data, fn ($v) => $v !== null), ['channel' => 'form', 'auto_assign' => true]);
        Audit::log('lead.web_form', 'lead', $id, 'Website form submission', [], $orgId);
        return $this->thanks($request, $orgId);
    }

    private function fail(Request $request, string $message): Response
    {
        if ($request->wantsJson()) {
            return $this->json(['ok' => false, 'message' => $message], 422);
        }
        return Response::html('<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width"><title>Error</title><body style="font-family:system-ui;max-width:520px;margin:15vh auto;padding:0 20px;text-align:center"><h2>Something is missing</h2><p>' . e($message) . '</p><p><a href="javascript:history.back()">Go back</a></p></body>', 422);
    }

    private function thanks(Request $request, int $orgId): Response
    {
        if ($request->wantsJson()) {
            return $this->json(['ok' => true, 'message' => 'Thank you! We will be in touch shortly.']);
        }
        $redirect = $request->str('redirect');
        $allowed = (string) Settings::org('webform.redirect_url', '', $orgId);
        if ($redirect && $allowed && parse_url($redirect, PHP_URL_HOST) && parse_url($redirect, PHP_URL_HOST) === parse_url($allowed, PHP_URL_HOST)
            && in_array(parse_url($redirect, PHP_URL_SCHEME), ['http', 'https'], true)) {
            return Response::redirect($redirect);
        }
        if ($allowed) {
            return Response::redirect($allowed);
        }
        $name = e(Tenant::org()['name'] ?? '');
        return Response::html('<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width"><title>Thank you</title><body style="font-family:system-ui;max-width:520px;margin:15vh auto;padding:0 20px;text-align:center"><h2>Thank you!</h2><p>Your details were sent to ' . $name . '. We will be in touch shortly.</p></body>');
    }
}
