<?php
declare(strict_types=1);

namespace App\Controllers\Org;

use App\Controllers\Controller;
use App\Core\Auth;
use App\Core\Request;
use App\Core\Response;
use App\Core\Settings;
use App\Services\Audit;

/** Numbering prefixes, payment terms and default terms & conditions for quotations and invoices. */
final class SalesDocSettingsController extends Controller
{
    public function save(Request $request): Response
    {
        Auth::authorize('settings.manage');
        $data = $this->validate($request, [
            'quote_prefix' => 'required|max:12|regex:/^[A-Za-z0-9\/-]+$/', 'invoice_prefix' => 'required|max:12|regex:/^[A-Za-z0-9\/-]+$/',
            'payment_days' => 'required|integer|minval:0|maxval:365', 'quote_terms' => 'nullable|max:4000', 'invoice_terms' => 'nullable|max:4000',
        ], ['quote_prefix' => 'Quotation prefix', 'invoice_prefix' => 'Invoice prefix']);
        foreach (['quote_prefix', 'invoice_prefix', 'payment_days', 'quote_terms', 'invoice_terms'] as $k) {
            Settings::setOrg('sales_docs.' . $k, trim((string) ($data[$k] ?? '')));
        }
        Audit::log('sales_docs.settings', 'organization', null, 'Updated quotation & invoice settings');
        $back = str_starts_with((string) $request->header('Referer'), url('/invoices')) ? '/invoices' : '/quotes';
        return $this->redirect($back, 'Quotation & invoice settings saved. New numbers use the new prefixes.');
    }
}
