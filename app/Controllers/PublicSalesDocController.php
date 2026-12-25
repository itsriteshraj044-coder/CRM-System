<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\DB;
use App\Core\HttpException;
use App\Core\Modules;
use App\Core\Request;
use App\Core\Response;
use App\Core\Tenant;
use App\Core\ValidationException;
use App\Core\Validator;
use App\Core\View;
use App\Models\SalesDocument;
use App\Services\Audit;
use App\Services\Notifier;
use App\Services\SalesDocs;

/**
 * Client-facing share page of a quotation / invoice: /q/{token}. No login; the long random token is the only key.
 * Everything is resolved inside the document's own organization (Tenant::run), so nothing of another tenant can be
 * reached. Unknown, deleted or void documents, and organizations without the module, answer 404.
 */
final class PublicSalesDocController extends Controller
{
    private function resolve(string $token): array
    {
        $doc = strlen($token) >= 32
            ? DB::first('SELECT * FROM sales_documents WHERE public_token = ? AND deleted_at IS NULL', [$token])
            : null;
        if (!$doc || !hash_equals((string) $doc['public_token'], $token) || $doc['status'] === 'void') {
            throw new HttpException(404, 'This document link is invalid or no longer available.');
        }
        $org = DB::first('SELECT id, status FROM organizations WHERE id = ? AND deleted_at IS NULL', [$doc['organization_id']]);
        if (!$org || in_array($org['status'], ['suspended', 'cancelled'], true) || !Modules::enabled('sales_docs', (int) $org['id'])) {
            throw new HttpException(404, 'This document link is invalid or no longer available.');
        }
        return $doc;
    }

    private function canRespond(array $doc): bool
    {
        return $doc['type'] === 'quote' && in_array($doc['status'], ['draft', 'sent'], true)
            && (!$doc['valid_until'] || $doc['valid_until'] >= SalesDocs::today());
    }

    public function show(Request $request, int|string $token): Response
    {
        $doc = $this->resolve((string) $token);
        return Tenant::run((int) $doc['organization_id'], function () use ($doc) {
            $staff = \App\Core\Auth::user();
            $isStaff = $staff && (int) $staff['organization_id'] === (int) $doc['organization_id'];
            if (!$doc['viewed_at'] && !$isStaff) {
                SalesDocument::update((int) $doc['id'], ['viewed_at' => DB::now()]);
                Audit::log($doc['type'] . '.viewed', $doc['type'], (int) $doc['id'], $doc['number'] . ' opened by the client via the share link');
            }
            $html = View::render('public/sales_doc', [
                'title' => SalesDocs::title($doc), 'doc' => $doc, 'items' => SalesDocs::items((int) $doc['id']),
                'billTo' => SalesDocs::billTo($doc), 'org' => Tenant::org(), 'canRespond' => $this->canRespond($doc),
                // Online Payments module: gateways that can collect this invoice's balance ([] = no "Pay now").
                'payGateways' => \App\Services\OnlinePayments::available($doc),
            ]);
            return Response::html($html)->withHeader('X-Robots-Tag', 'noindex, nofollow')->withHeader('Cache-Control', 'no-store');
        });
    }

    /** PDF of the shared document (same rules as the page: unknown / void / module off => 404). Not counted as a view. */
    public function pdf(Request $request, int|string $token): Response
    {
        $doc = $this->resolve((string) $token);
        return Tenant::run((int) $doc['organization_id'], function () use ($doc) {
            $pdf = \App\Services\Pdf\SalesDocPdf::render($doc, SalesDocs::items((int) $doc['id']), SalesDocs::billTo($doc), Tenant::org());
            return Response::download($pdf, $doc['number'] . '.pdf', 'application/pdf')->withHeader('X-Robots-Tag', 'noindex, nofollow');
        });
    }

    /** Client accepts or declines a quotation. */
    public function respond(Request $request, int|string $token): Response
    {
        $doc = $this->resolve((string) $token);
        $back = '/q/' . $doc['public_token'];
        try {
            $data = Validator::validate($request->all(), [
                'decision' => 'required|in:accept,decline', 'name' => 'nullable|max:120', 'note' => 'nullable|max:800',
            ], ['name' => 'Your name', 'note' => 'Comment']);
        } catch (ValidationException $e) {
            $errors = $e->errors;
            return $this->redirect($back, (string) reset($errors), 'error');
        }
        return Tenant::run((int) $doc['organization_id'], function () use ($doc, $data, $back) {
            $accepted = $data['decision'] === 'accept';
            $changed = DB::transaction(function () use ($doc, $accepted, $data) {
                $row = DB::first('SELECT * FROM sales_documents WHERE id = ? AND organization_id = ? FOR UPDATE', [$doc['id'], $doc['organization_id']]);
                if (!$row || !$this->canRespond($row)) {
                    return false;
                }
                $note = trim(($data['name'] ? ($accepted ? 'Accepted by ' : 'Declined by ') . $data['name'] . '. ' : '') . ($data['note'] ?? ''));
                SalesDocument::update((int) $doc['id'], [
                    'status' => $accepted ? 'accepted' : 'declined',
                    'accepted_at' => $accepted ? DB::now() : null, 'declined_at' => $accepted ? null : DB::now(),
                    'response_note' => $note !== '' ? mb_substr($note, 0, 1000) : null,
                    'sent_at' => $row['sent_at'] ?: DB::now(),
                ]);
                return true;
            });
            if (!$changed) {
                return $this->redirect($back, 'This quotation can no longer be accepted or declined online. Please contact us.', 'error');
            }
            $verb = $accepted ? 'accepted' : 'declined';
            $who = $data['name'] ? ' by ' . $data['name'] : '';
            Audit::log('quote.' . $verb, 'quote', (int) $doc['id'], $doc['number'] . " $verb by the client$who via the share link", ['status' => ['from' => $doc['status'], 'to' => $verb]]);
            SalesDocs::logRelated($doc, 'status_change', 'Quotation ' . $doc['number'] . " $verb by the client$who", $data['note'] ?? null);
            if ($doc['owner_id']) {
                Notifier::notify((int) $doc['owner_id'], 'quote_' . $verb, 'Quotation ' . $doc['number'] . ' ' . $verb,
                    'Your client ' . $verb . ' quotation ' . $doc['number'] . ' (' . money($doc['total'], $doc['currency']) . ')' . $who . '.' . (!empty($data['note']) ? "\n\n“" . $data['note'] . '”' : ''),
                    '/quotes/' . $doc['id']);
            }
            return $this->redirect($back, $accepted ? 'Thank you! The quotation has been accepted.' : 'The quotation has been declined. Thank you for letting us know.');
        });
    }
}
