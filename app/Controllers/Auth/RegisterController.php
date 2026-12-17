<?php
declare(strict_types=1);

namespace App\Controllers\Auth;

use App\Controllers\Admin\OrganizationController;
use App\Controllers\Controller;
use App\Core\Auth;
use App\Core\DB;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Settings;
use App\Core\ValidationException;
use App\Core\Validator;
use App\Services\Audit;
use App\Services\OrgProvisioner;

/**
 * Public self sign-up ("Start a free trial"). Enabled by the super admin under Settings → General,
 * and only when a default plan is chosen there — a sign-up never gets an unlimited, plan-less workspace.
 */
final class RegisterController extends Controller
{
    protected string $layout = 'layouts/auth';

    /** The plan new sign-ups get, or null when self registration is unavailable. */
    public static function signupPlan(): ?array
    {
        if (Settings::platform('registration.enabled') !== '1') {
            return null;
        }
        $planId = (int) Settings::platform('registration.default_plan');
        return $planId ? DB::first('SELECT * FROM plans WHERE id = ? AND is_active = 1', [$planId]) : null;
    }

    private function plan(): array
    {
        return self::signupPlan() ?? throw new HttpException(404, 'Self registration is not available. Please contact us to get an account.');
    }

    public function show(Request $request): Response
    {
        $plan = $this->plan();
        return $this->view('auth/register', [
            'title' => 'Start your free trial', 'plan' => $plan,
            'templates' => DB::select('SELECT id, name, description FROM industry_templates WHERE is_active = 1 ORDER BY name'),
            'currencies' => OrganizationController::CURRENCIES,
            'defaultTz' => (string) Settings::platform('general.default_timezone', 'UTC'),
            'sideTitle' => 'Your CRM workspace in under a minute.',
            'sideText' => ((int) $plan['trial_days'] > 0 ? $plan['trial_days'] . '-day free trial of the ' : 'Get started on the ') . $plan['name'] . ' plan. No credit card required.',
        ]);
    }

    public function register(Request $request): Response
    {
        $plan = $this->plan();
        // Honeypot: real users never see or fill this field.
        if ($request->str('website') !== '') {
            return Response::redirect('/login');
        }
        $data = Validator::validate($request->all(), [
            'company' => 'required|max:190', 'name' => 'required|max:120', 'email' => 'required|email|max:190',
            'password' => 'required|password|confirmed', 'phone' => 'nullable|phone', 'industry_template_id' => 'nullable|integer',
            'timezone' => 'required|max:64', 'currency' => 'required|in:' . implode(',', OrganizationController::CURRENCIES),
        ], ['company' => 'Company name', 'name' => 'Your name']);
        $email = strtolower($data['email']);
        if (!in_array($data['timezone'], \DateTimeZone::listIdentifiers(), true)) {
            throw new ValidationException(['timezone' => 'Choose a valid timezone.'], $request->all());
        }
        if (DB::value('SELECT id FROM users WHERE email = ?', [$email])) {
            throw new ValidationException(['email' => 'An account with this email already exists. Sign in instead, or use “Forgot password”.'], $request->all());
        }
        $tpl = !empty($data['industry_template_id']) && DB::value('SELECT id FROM industry_templates WHERE id = ? AND is_active = 1', [$data['industry_template_id']])
            ? (int) $data['industry_template_id'] : null;

        $res = OrgProvisioner::create([
            'name' => $data['company'], 'email' => $email, 'phone' => $data['phone'] ?? null, 'timezone' => $data['timezone'],
            'currency' => $data['currency'], 'plan_id' => (int) $plan['id'], 'billing_cycle' => 'monthly', 'industry_template_id' => $tpl,
            'admin_name' => $data['name'], 'admin_email' => $email, 'admin_password' => $data['password'],
        ]);
        // Shows up in the super admin's audit log and organization list.
        Audit::log('organization.registered', 'organization', $res['organization_id'], 'Self sign-up: ' . $data['company'] . ' (' . $email . ') on plan ' . $plan['name'], [], $res['organization_id']);

        $user = DB::first('SELECT * FROM users WHERE id = ?', [$res['admin_user_id']]);
        Auth::login($user);
        flash('success', 'Welcome! Your workspace is ready.');
        return Response::redirect('/dashboard');
    }
}
