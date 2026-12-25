<?php
declare(strict_types=1);

namespace App\Controllers\Org;

use App\Core\Auth;
use App\Core\DB;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\ValidationException;
use App\Core\Validator;
use App\Models\Payment;
use App\Models\SalesDocument;
use App\Services\Audit;
use App\Services\SalesDocs;

/** Invoices (/invoices) and their payments. */
final class InvoiceController extends SalesDocumentController
{
    protected string $type = 'invoice';

    public function recordPayment(Request $request, int $id): Response
    {
        Auth::authorize('invoices.edit');
        $this->findVisible($id);
        $data = Validator::validate($request->all(), [
            'amount' => 'required|numeric|minval:0.01', 'paid_at' => 'required|date',
            'method' => 'nullable|in:' . implode(',', array_keys(SalesDocs::METHODS)),
            'reference' => 'nullable|max:190', 'notes' => 'nullable|max:1000',
        ], ['paid_at' => 'Payment date']);
        $amount = round((float) $data['amount'], 2);
        [$doc, $from, $to] = DB::transaction(function () use ($id, $data, $amount, $request) {
            $doc = $this->lock($id);
            if (!in_array($doc['status'], ['draft', 'sent', 'partially_paid'], true)) {
                throw new HttpException(422, 'Payments can only be recorded on an unpaid invoice.');
            }
            $balance = SalesDocs::balance($doc);
            if ($amount > $balance + 0.004) {
                throw new ValidationException(['amount' => 'The amount exceeds the balance due (' . money($balance, $doc['currency']) . ').'], $request->all());
            }
            Payment::create([
                'document_id' => $id, 'amount' => $amount, 'paid_at' => date('Y-m-d', strtotime((string) $data['paid_at'])),
                'method' => $data['method'] ?? null, 'reference' => $data['reference'] ?? null, 'notes' => $data['notes'] ?? null,
                'created_by' => Auth::id(), 'created_at' => DB::now(),
            ]);
            [$from, $to] = SalesDocs::refreshPayments($id);
            return [$doc, $from, $to];
        });
        $money = money($amount, $doc['currency']);
        Audit::log('invoice.payment_recorded', 'invoice', $id, "{$doc['number']}: payment of $money recorded" . ($to === 'paid' ? ' (paid in full)' : ''),
            $from !== $to ? ['status' => ['from' => $from, 'to' => $to]] : []);
        SalesDocs::logRelated($doc, 'updated', "Payment of $money received for invoice {$doc['number']}" . ($to === 'paid' ? ' (paid in full)' : ''));
        return $this->done($request, "Payment of $money recorded." . ($to === 'paid' ? ' The invoice is now paid.' : ''), '/invoices/' . $id);
    }

    public function deletePayment(Request $request, int $id, int $paymentId): Response
    {
        Auth::authorize('invoices.edit');
        $doc = $this->findVisible($id);
        $payment = Payment::firstWhere(['id' => $paymentId, 'document_id' => $id]);
        if (!$payment) {
            throw new HttpException(404, 'Payment not found.');
        }
        if ($doc['status'] === 'void') {
            throw new HttpException(422, 'Restore the invoice before changing its payments.');
        }
        DB::transaction(function () use ($id, $paymentId) {
            $this->lock($id);
            Payment::delete($paymentId);
            SalesDocs::refreshPayments($id);
        });
        $fresh = SalesDocument::find($id);
        Audit::log('invoice.payment_deleted', 'invoice', $id, $doc['number'] . ': payment of ' . money($payment['amount'], $doc['currency']) . ' removed',
            $fresh['status'] !== $doc['status'] ? ['status' => ['from' => $doc['status'], 'to' => $fresh['status']]] : []);
        return $this->redirect('/invoices/' . $id, 'Payment removed.');
    }

    /** Voiding an invoice that has payments would hide money received: remove the payments first. */
    public function status(Request $request, int $id): Response
    {
        Auth::authorize('invoices.edit');
        $this->findVisible($id);
        if ($request->str('status') === 'void' && Payment::count(['document_id' => $id]) > 0) {
            return $this->redirect('/invoices/' . $id, 'Remove the recorded payments before voiding this invoice.', 'error');
        }
        return parent::status($request, $id);
    }
}
