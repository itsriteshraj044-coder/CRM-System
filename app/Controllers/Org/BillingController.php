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
use App\Services\Audit;
use App\Services\Billing\PlanLimits;
use App\Services\Comm\Mailer;

/** Organization-side billing: current plan, usage vs limits, subscription history, invoices, plan change requests. */
final class BillingController extends Controller
{
    private function guard(): void
    {
        if (!Auth::isOrgAdmin() && !Auth::can('billing.view')) {
            throw new HttpException(403, 'Only organization administrators can view billing.');
        }
    }

    public function index(Request $request): Response
    {
        $this->guard();
        $org = Tenant::org();
        return $this->view('org/billing/index', [
            'title' => 'Billing',
            'org' => $org,
            'plan' => $org['plan_id'] ? DB::first('SELECT * FROM plans WHERE id = ?', [$org['plan_id']]) : null,
            'usage' => PlanLimits::summary(),
            'subscription' => DB::first('SELECT s.*, p.name AS plan_name FROM subscriptions s LEFT JOIN plans p ON p.id = s.plan_id WHERE s.organization_id = ? ORDER BY s.id DESC LIMIT 1', [Tenant::id()]),
            'history' => DB::select('SELECT s.*, p.name AS plan_name FROM subscriptions s LEFT JOIN plans p ON p.id = s.plan_id WHERE s.organization_id = ? ORDER BY s.id DESC LIMIT 20', [Tenant::id()]),
            'invoices' => DB::select("SELECT * FROM invoices WHERE organization_id = ? AND status <> 'draft' ORDER BY id DESC LIMIT 50", [Tenant::id()]),
            'plans' => DB::select('SELECT * FROM plans WHERE is_active = 1 AND is_public = 1 ORDER BY sort_order, price_monthly'),
            'pendingRequest' => DB::first("SELECT * FROM audit_logs WHERE organization_id = ? AND action = 'billing.change_requested' AND created_at >= ? ORDER BY id DESC LIMIT 1", [Tenant::id(), gmdate('Y-m-d H:i:s', time() - 7 * 86400)]),
        ]);
    }

    public function requestChange(Request $request): Response
    {
        $this->guard();
        if (!Auth::isOrgAdmin()) {
            throw new HttpException(403, 'Only organization administrators can request plan changes.');
        }
        $data = $this->validate($request, ['plan_id' => 'required|integer', 'billing_cycle' => 'required|in:monthly,yearly', 'message' => 'nullable|max:1000']);
        $plan = DB::first('SELECT * FROM plans WHERE id = ? AND is_active = 1 AND is_public = 1', [$data['plan_id']]);
        if (!$plan) {
            throw new ValidationException(['plan_id' => 'Choose an available plan.'], $request->all());
        }
        $org = Tenant::org();
        $user = Auth::user();
        $desc = "{$user['name']} requested a change to the {$plan['name']} plan ({$data['billing_cycle']})" . (!empty($data['message']) ? ': ' . $data['message'] : '');
        Audit::log('billing.change_requested', 'organization', (int) $org['id'], $desc, ['plan_id' => (int) $plan['id'], 'billing_cycle' => $data['billing_cycle']]);
        $to = Settings::platform('branding.support_email') ?: Settings::platform('mail.from_email');
        if ($to) {
            Mailer::send((string) $to, 'Plan change request: ' . $org['name'], '<p><strong>' . e($org['name']) . '</strong> (#' . (int) $org['id'] . ') requested a plan change.</p>'
                . '<p>Requested plan: <strong>' . e($plan['name']) . '</strong> (' . e($data['billing_cycle']) . ')<br>Requested by: ' . e($user['name']) . ' &lt;' . e($user['email']) . '&gt;</p>'
                . (!empty($data['message']) ? '<p>Message:<br>' . nl2br(e($data['message'])) . '</p>' : '')
                . '<p><a href="' . e(url('/admin/organizations/' . $org['id'] . '#billing')) . '">Open in super admin</a></p>', ['organization_id' => null]);
        }
        return $this->redirect('/billing', 'Your request has been sent. Our team will update your subscription and send an invoice.');
    }

    public function invoice(Request $request, int $id): Response
    {
        $this->guard();
        $inv = DB::first(
            "SELECT i.*, o.name AS org_name, o.email AS org_email, o.address AS org_address, o.country AS org_country FROM invoices i JOIN organizations o ON o.id = i.organization_id
             WHERE i.id = ? AND i.organization_id = ? AND i.status <> 'draft'",
            [$id, Tenant::id()]
        );
        if (!$inv) {
            throw new HttpException(404, 'Invoice not found.');
        }
        return $this->view('admin/billing/invoice', ['title' => 'Invoice ' . $inv['number'], 'inv' => $inv, 'isAdmin' => false]);
    }
}
