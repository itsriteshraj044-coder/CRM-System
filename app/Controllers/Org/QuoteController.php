<?php
declare(strict_types=1);

namespace App\Controllers\Org;

use App\Core\Auth;
use App\Core\DB;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Models\SalesDocument;
use App\Services\Audit;
use App\Services\SalesDocs;

/** Quotations (/quotes). */
final class QuoteController extends SalesDocumentController
{
    protected string $type = 'quote';

    /** Create an invoice from the quote (same client, links and line items) and mark the quote as invoiced. */
    public function convert(Request $request, int $id): Response
    {
        Auth::authorize('quotes.edit');
        Auth::authorize('invoices.create');
        $this->findVisible($id);
        [$quote, $invoiceId] = DB::transaction(function () use ($id) {
            $quote = $this->lock($id);
            if (!in_array($quote['status'], ['draft', 'sent', 'accepted'], true) || $quote['converted_invoice_id']) {
                throw new HttpException(422, 'Only a draft, sent or accepted quotation that has not been invoiced yet can be converted.');
            }
            $today = SalesDocs::today();
            $copy = array_intersect_key($quote, array_flip(['customer_id', 'contact_id', 'company_id', 'deal_id', 'owner_id', 'currency',
                'subtotal', 'discount_total', 'tax_total', 'total', 'notes']));
            $invoiceId = SalesDocument::create($copy + [
                'type' => 'invoice', 'number' => SalesDocs::nextNumber('invoice'), 'status' => 'draft',
                'issue_date' => $today, 'due_date' => SalesDocs::addDays($today, SalesDocs::paymentDays()),
                'terms' => SalesDocs::defaultTerms('invoice') ?: $quote['terms'], 'public_token' => SalesDocs::token(),
                'converted_from_id' => $id, 'created_by' => Auth::id(),
            ]);
            $items = array_map(fn (array $i) => array_intersect_key($i, array_flip(['product_id', 'description', 'quantity', 'unit_price', 'discount_pct', 'tax_pct', 'line_total', 'sort_order'])), SalesDocs::items($id));
            SalesDocs::saveItems($invoiceId, $items);
            SalesDocument::update($id, ['status' => 'converted', 'converted_invoice_id' => $invoiceId, 'accepted_at' => $quote['accepted_at'] ?: DB::now()]);
            return [$quote, $invoiceId];
        });
        $invoice = SalesDocument::find($invoiceId);
        Audit::log('quote.converted', 'quote', $id, $quote['number'] . ' converted to invoice ' . $invoice['number']);
        Audit::log('invoice.created', 'invoice', $invoiceId, $invoice['number'] . ' · from quotation ' . $quote['number'] . ' · ' . money($invoice['total'], $invoice['currency']));
        SalesDocs::logRelated($invoice, 'converted', 'Quotation ' . $quote['number'] . ' converted to invoice ' . $invoice['number']);
        return $this->redirect('/invoices/' . $invoiceId, 'Invoice ' . $invoice['number'] . ' created from quotation ' . $quote['number'] . '.');
    }
}
