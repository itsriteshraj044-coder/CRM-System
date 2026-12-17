<?php
declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\DB;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Settings;
use App\Core\ValidationException;
use App\Core\View;
use App\Services\Audit;
use App\Services\Cron;

/** Subscriptions and invoices across all organizations (manual / offline payments are recorded here). */
final class BillingController extends AdminController
{
    public function index(Request $request): Response
    {
        $subs = DB::table('subscriptions', 's')
            ->select('s.*', 'o.name AS org_name', 'o.status AS org_status', 'p.name AS plan_name')
            ->join('JOIN organizations o ON o.id = s.organization_id AND o.deleted_at IS NULL')
            ->join('LEFT JOIN plans p ON p.id = s.plan_id')
            ->whereRaw('s.id = (SELECT MAX(s2.id) FROM subscriptions s2 WHERE s2.organization_id = s.organization_id)');
        if (in_array($request->str('sub_status'), ['trialing', 'active', 'past_due', 'expired', 'cancelled'], true)) {
            $subs->where('s.status', $request->str('sub_status'));
        }
        $subs->orderBy('s.current_period_end');

        $inv = DB::table('invoices', 'i')->select('i.*', 'o.name AS org_name')->join('JOIN organizations o ON o.id = i.organization_id');
        if ($request->int('org')) {
            $inv->where('i.organization_id', $request->int('org'));
        }
        if (in_array($request->str('status'), ['draft', 'open', 'paid', 'void'], true)) {
            $inv->where('i.status', $request->str('status'));
        }
        $inv->orderBy('i.id', 'DESC');

        $totals = DB::first("SELECT COALESCE(SUM(CASE WHEN status='paid' THEN total END),0) paid, COALESCE(SUM(CASE WHEN status='open' THEN total END),0) outstanding,
            COALESCE(SUM(CASE WHEN status='paid' AND paid_at >= ? THEN total END),0) paid_30d FROM invoices", [gmdate('Y-m-d H:i:s', time() - 30 * 86400)]);
        return $this->view('admin/billing/index', [
            'title' => 'Subscriptions & invoices', 'subs' => $subs->get(), 'p' => $inv->paginate($request->int('page', 1), 25), 'totals' => $totals,
            'orgs' => DB::select('SELECT id, name FROM organizations WHERE deleted_at IS NULL ORDER BY name'),
            'filters' => $request->only(['org', 'status', 'sub_status']),
        ]);
    }

    public static function nextNumber(): string
    {
        $prefix = 'INV-' . gmdate('Ym') . '-';
        $last = DB::value('SELECT number FROM invoices WHERE number LIKE ? ORDER BY id DESC LIMIT 1', [$prefix . '%']);
        $n = $last ? (int) substr((string) $last, strlen($prefix)) + 1 : 1;
        return $prefix . str_pad((string) $n, 5, '0', STR_PAD_LEFT);
    }

    public function createInvoice(Request $request): Response
    {
        $data = $this->validate($request, [
            'organization_id' => 'required|integer', 'amount' => 'nullable|numeric|minval:0', 'description' => 'nullable|max:255', 'due_days' => 'nullable|integer|minval:0',
        ]);
        $org = DB::first('SELECT * FROM organizations WHERE id = ? AND deleted_at IS NULL', [$data['organization_id']]);
        if (!$org) {
            throw new ValidationException(['organization_id' => 'Organization not found.'], $request->all());
        }
        $sub = DB::first('SELECT s.*, p.name AS plan_name FROM subscriptions s LEFT JOIN plans p ON p.id = s.plan_id WHERE s.organization_id = ? ORDER BY s.id DESC LIMIT 1', [$org['id']]);
        $amount = $data['amount'] ?? null;
        if ($amount === null) {
            if (!$sub) {
                throw new ValidationException(['amount' => 'Enter an amount (organization has no subscription).'], $request->all());
            }
            $amount = (float) $sub['amount'];
        }
        $taxPct = (float) Settings::platform('billing.tax_percent', 0);
        $tax = round($amount * $taxPct / 100, 2);
        $cycle = $sub['billing_cycle'] ?? 'monthly';
        $start = $sub && $sub['current_period_end'] && strtotime($sub['current_period_end']) > time() ? $sub['current_period_end'] : DB::now();
        $id = DB::insert('invoices', [
            'organization_id' => $org['id'], 'subscription_id' => $sub['id'] ?? null, 'number' => self::nextNumber(),
            'description' => $data['description'] ?: (($sub['plan_name'] ?? 'Subscription') . ' plan – ' . $cycle),
            'amount' => $amount, 'tax' => $tax, 'total' => round($amount + $tax, 2), 'currency' => $sub['currency'] ?? $org['currency'] ?? 'USD',
            'status' => 'open', 'period_start' => $start, 'period_end' => gmdate('Y-m-d H:i:s', strtotime($start . ' UTC ' . ($cycle === 'yearly' ? '+1 year' : '+1 month'))),
            'due_at' => gmdate('Y-m-d H:i:s', time() + 86400 * (int) ($data['due_days'] ?? 7)), 'created_at' => DB::now(), 'updated_at' => DB::now(),
        ]);
        Audit::log('invoice.created', 'invoice', $id, 'Created invoice for ' . $org['name'], [], (int) $org['id']);
        return $this->redirect('/admin/billing/invoices/' . $id, 'Invoice created.');
    }

    private function invoice(int $id): array
    {
        return DB::first('SELECT i.*, o.name AS org_name, o.email AS org_email, o.address AS org_address, o.country AS org_country, o.status AS org_status FROM invoices i JOIN organizations o ON o.id = i.organization_id WHERE i.id = ?', [$id])
            ?? throw new HttpException(404, 'Invoice not found.');
    }

    public function showInvoice(Request $request, int $id): Response
    {
        $inv = $this->invoice($id);
        return $this->view('admin/billing/invoice', ['title' => $inv['number'], 'inv' => $inv, 'isAdmin' => true]);
    }

    public function markPaid(Request $request, int $id): Response
    {
        $inv = $this->invoice($id);
        if ($inv['status'] !== 'open' && $inv['status'] !== 'draft') {
            return $this->redirect('/admin/billing/invoices/' . $id, 'Only open invoices can be marked as paid.', 'error');
        }
        $data = $this->validate($request, ['payment_method' => 'required|max:60', 'payment_reference' => 'nullable|max:190']);
        DB::transaction(function () use ($inv, $data) {
            DB::update('invoices', ['status' => 'paid', 'paid_at' => DB::now(), 'payment_method' => $data['payment_method'], 'payment_reference' => $data['payment_reference'] ?? null, 'updated_at' => DB::now()], ['id' => $inv['id']]);
            if ($inv['subscription_id']) {
                $sub = DB::first('SELECT * FROM subscriptions WHERE id = ?', [$inv['subscription_id']]);
                if ($sub) {
                    $from = $sub['current_period_end'] && strtotime($sub['current_period_end'] . ' UTC') > time() ? $sub['current_period_end'] : DB::now();
                    $end = gmdate('Y-m-d H:i:s', strtotime($from . ' UTC ' . ($sub['billing_cycle'] === 'yearly' ? '+1 year' : '+1 month')));
                    DB::update('subscriptions', ['status' => 'active', 'current_period_start' => $from, 'current_period_end' => $end, 'trial_ends_at' => null, 'updated_at' => DB::now()], ['id' => $sub['id']]);
                }
            }
            $org = DB::first('SELECT status, suspended_reason FROM organizations WHERE id = ?', [$inv['organization_id']]);
            // Payment lifts only a billing suspension; an org suspended by an admin for another reason stays suspended.
            $billingSuspension = $org && $org['status'] === 'suspended' && $org['suspended_reason'] === Cron::BILLING_SUSPENSION_REASON;
            if ($org && ($org['status'] === 'trial' || $billingSuspension)) {
                DB::update('organizations', ['status' => 'active', 'suspended_reason' => null, 'updated_at' => DB::now()], ['id' => $inv['organization_id']]);
            }
        });
        Audit::log('invoice.paid', 'invoice', $id, "Invoice {$inv['number']} marked paid via {$data['payment_method']}", [], (int) $inv['organization_id']);
        $still = DB::value("SELECT status FROM organizations WHERE id = ?", [$inv['organization_id']]) === 'suspended';
        return $this->redirect('/admin/billing/invoices/' . $id, $still
            ? 'Payment recorded and subscription extended. The organization stays suspended because it was suspended manually — reactivate it from its page if appropriate.'
            : 'Payment recorded. Subscription extended and organization activated.', $still ? 'warning' : 'success');
    }

    public function void(Request $request, int $id): Response
    {
        $inv = $this->invoice($id);
        if ($inv['status'] === 'paid') {
            return $this->redirect('/admin/billing/invoices/' . $id, 'Paid invoices cannot be voided.', 'error');
        }
        DB::update('invoices', ['status' => 'void', 'updated_at' => DB::now()], ['id' => $id]);
        Audit::log('invoice.void', 'invoice', $id, "Voided invoice {$inv['number']}", [], (int) $inv['organization_id']);
        return $this->redirect('/admin/billing/invoices/' . $id, 'Invoice voided.');
    }
}
