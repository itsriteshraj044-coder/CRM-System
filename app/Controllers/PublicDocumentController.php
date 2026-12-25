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
use App\Models\Document;
use App\Services\Audit;
use App\Services\Comm\Mailer;
use App\Services\DocMarkdown;
use App\Services\Documents;
use App\Services\Notifier;
use App\Services\Uploads;

/**
 * Client signing page of a document: /sign/{token}. No login; the long random token is the only key. Everything runs
 * inside the document's own organization (Tenant::run). Unknown, deleted, draft or void documents and organizations
 * without the module answer 404; expired documents show a clear message. Signing re-verifies that the stored body
 * still matches the SHA-256 frozen when the document was sent AND the hash of the version the client was shown.
 */
final class PublicDocumentController extends Controller
{
    private function resolve(string $token): array
    {
        $doc = strlen($token) >= 32 && strlen($token) <= 64
            ? DB::first('SELECT * FROM documents WHERE public_token = ? AND deleted_at IS NULL', [$token])
            : null;
        if (!$doc || !hash_equals((string) $doc['public_token'], $token) || in_array($doc['status'], ['draft', 'void'], true)) {
            throw new HttpException(404, 'This document link is invalid or no longer available.');
        }
        $org = DB::first('SELECT id, status FROM organizations WHERE id = ? AND deleted_at IS NULL', [$doc['organization_id']]);
        if (!$org || in_array($org['status'], ['suspended', 'cancelled'], true) || !Modules::enabled('documents', (int) $org['id'])) {
            throw new HttpException(404, 'This document link is invalid or no longer available.');
        }
        return $doc;
    }

    private function noStore(Response $r): Response
    {
        return $r->withHeader('X-Robots-Tag', 'noindex, nofollow')->withHeader('Cache-Control', 'no-store')->withHeader('Referrer-Policy', 'no-referrer');
    }

    public function show(Request $request, int|string $token): Response
    {
        $doc = $this->resolve((string) $token);
        return Tenant::run((int) $doc['organization_id'], function () use ($doc) {
            $staff = \App\Core\Auth::user();
            $isStaff = $staff && (int) $staff['organization_id'] === (int) $doc['organization_id'];
            if (!$isStaff && !$doc['viewed_at'] && Documents::isOpen($doc)) {
                $upd = ['viewed_at' => DB::now()];
                if ($doc['status'] === 'sent') {
                    $upd['status'] = 'viewed';
                }
                Document::update((int) $doc['id'], $upd);
                Audit::log('document.viewed', 'document', (int) $doc['id'], $doc['number'] . ' opened by the client via the signing link');
                $doc = $upd + $doc;
            }
            $integrityOk = Documents::integrityOk($doc);
            $html = View::render('public/document_sign', [
                'title' => $doc['title'], 'doc' => $doc, 'org' => Tenant::org(), 'html' => DocMarkdown::render((string) $doc['body']),
                'integrityOk' => $integrityOk, 'canSign' => Documents::isOpen($doc) && $integrityOk, 'expired' => Documents::isExpired($doc),
                'signatureUrl' => $doc['status'] === 'signed' && Documents::signatureFile($doc) ? url('/sign/' . $doc['public_token'] . '/signature') : null,
            ]);
            return $this->noStore(Response::html($html));
        });
    }

    public function sign(Request $request, int|string $token): Response
    {
        $doc = $this->resolve((string) $token);
        $back = '/sign/' . $doc['public_token'];
        try {
            $data = Validator::validate($request->all(), [
                'signer_name' => 'required|max:120', 'agree' => 'required|in:1,on,yes', 'sign_mode' => 'nullable|in:draw,type',
                'signature' => 'nullable|string', 'hash' => 'required|regex:/^[a-f0-9]{64}$/',
            ], ['signer_name' => 'Your full name', 'agree' => 'Your agreement', 'hash' => 'Document fingerprint']);
            $mode = $data['sign_mode'] ?? 'draw';
            $png = $mode === 'draw' ? Documents::decodeSignature((string) ($data['signature'] ?? '')) : null;
        } catch (ValidationException $e) {
            $errors = $e->errors;
            return $this->redirect($back, (string) reset($errors), 'error');
        }
        return Tenant::run((int) $doc['organization_id'], function () use ($request, $doc, $data, $mode, $png, $back) {
            $orgId = (int) $doc['organization_id'];
            $path = null;
            try {
                $result = DB::transaction(function () use ($request, $doc, $data, $mode, $png, $orgId, &$path) {
                    $row = DB::first('SELECT * FROM documents WHERE id = ? AND organization_id = ? AND deleted_at IS NULL FOR UPDATE', [$doc['id'], $orgId]);
                    if (!$row || !Documents::isOpen($row)) {
                        return 'closed';
                    }
                    if (!Documents::integrityOk($row) || !hash_equals((string) $row['content_hash'], (string) $data['hash'])) {
                        return 'tampered';
                    }
                    if ($png !== null) {
                        $path = Documents::storeSignature($orgId, $png);
                    }
                    Document::update((int) $row['id'], [
                        'status' => 'signed', 'signed_at' => DB::now(), 'signature_path' => $path, 'signature_method' => $mode,
                        'signature_name_typed' => mb_substr((string) $data['signer_name'], 0, 120),
                        'signer_name' => $row['signer_name'] ?: mb_substr((string) $data['signer_name'], 0, 120),
                        'signer_ip' => mb_substr($request->ip(), 0, 45), 'signer_user_agent' => $request->userAgent(),
                    ]);
                    return 'ok';
                });
            } catch (\Throwable $e) {
                Uploads::delete($path);
                throw $e;
            }
            if ($result === 'closed') {
                return $this->redirect($back, 'This document can no longer be signed. Please contact the sender.', 'error');
            }
            if ($result === 'tampered') {
                Audit::log('document.integrity_failed', 'document', (int) $doc['id'], $doc['number'] . ': signing refused, the document text does not match the version that was sent');
                return $this->redirect($back, 'This document has changed since it was sent to you, so it cannot be signed. Please ask the sender for a new copy.', 'error');
            }
            $doc = Document::find((int) $doc['id']);
            $name = (string) $doc['signature_name_typed'];
            Audit::log('document.signed', 'document', (int) $doc['id'], $doc['number'] . ' signed by ' . $name . ' · SHA-256 ' . $doc['content_hash'],
                ['status' => ['from' => 'sent', 'to' => 'signed'], 'signer_ip' => $doc['signer_ip']]);
            Documents::logRelated($doc, 'status_change', 'Document ' . Documents::title($doc) . ' signed by ' . $name);
            if ($doc['owner_id']) {
                Notifier::notify((int) $doc['owner_id'], 'document_signed', 'Document ' . $doc['number'] . ' signed',
                    $name . ' signed "' . $doc['title'] . '" (' . $doc['number'] . ').', '/documents/' . $doc['id']);
            }
            if (!empty($doc['signer_email'])) {
                $org = Tenant::org();
                $orgName = $org['custom_crm_name'] ?: $org['name'];
                $link = Documents::signUrl($doc);
                Mailer::send((string) $doc['signer_email'], 'Signed: ' . $doc['title'] . ' (' . $orgName . ')',
                    '<p>Hello ' . e($name) . ',</p><p>Thank you for signing <strong>' . e($doc['title']) . '</strong> (' . e($doc['number']) . ') from ' . e($orgName) . '.</p>'
                    . '<table role="presentation" cellpadding="0" cellspacing="0" style="margin:16px 0;border-collapse:collapse">'
                    . '<tr><td style="padding:4px 16px 4px 0;color:#64748b">Signed at</td><td style="padding:4px 0">' . e(Documents::utc($doc['signed_at'])) . '</td></tr>'
                    . '<tr><td style="padding:4px 16px 4px 0;color:#64748b">Document SHA-256</td><td style="padding:4px 0;font-family:monospace;font-size:12px;word-break:break-all">' . e($doc['content_hash']) . '</td></tr>'
                    . '</table>'
                    . '<p><a href="' . e($link) . '" style="display:inline-block;padding:11px 20px;background:#151618;color:#ffffff;border-radius:999px;text-decoration:none;font-weight:bold">View signed copy</a></p>'
                    . '<p style="color:#64748b;font-size:12px">Keep this email for your records. Signed copy: ' . e($link) . '</p>',
                    ['related_type' => 'document', 'related_id' => (int) $doc['id']]);
            }
            return $this->redirect($back, 'Thank you! The document has been signed.');
        });
    }

    public function decline(Request $request, int|string $token): Response
    {
        $doc = $this->resolve((string) $token);
        $back = '/sign/' . $doc['public_token'];
        try {
            $data = Validator::validate($request->all(), ['reason' => 'nullable|max:1000', 'name' => 'nullable|max:120'], ['reason' => 'Reason', 'name' => 'Your name']);
        } catch (ValidationException $e) {
            $errors = $e->errors;
            return $this->redirect($back, (string) reset($errors), 'error');
        }
        return Tenant::run((int) $doc['organization_id'], function () use ($doc, $data, $back) {
            $changed = DB::transaction(function () use ($doc, $data) {
                $row = DB::first('SELECT * FROM documents WHERE id = ? AND organization_id = ? AND deleted_at IS NULL FOR UPDATE', [$doc['id'], $doc['organization_id']]);
                if (!$row || !Documents::isOpen($row)) {
                    return false;
                }
                $reason = trim(($data['name'] ? 'Declined by ' . $data['name'] . '. ' : '') . ($data['reason'] ?? ''));
                Document::update((int) $row['id'], ['status' => 'declined', 'declined_at' => DB::now(), 'decline_reason' => $reason !== '' ? mb_substr($reason, 0, 1000) : null]);
                return true;
            });
            if (!$changed) {
                return $this->redirect($back, 'This document can no longer be declined online. Please contact the sender.', 'error');
            }
            $who = $data['name'] ? ' by ' . $data['name'] : '';
            Audit::log('document.declined', 'document', (int) $doc['id'], $doc['number'] . " declined by the client$who", ['status' => ['from' => $doc['status'], 'to' => 'declined']]);
            Documents::logRelated($doc, 'status_change', 'Document ' . Documents::title($doc) . " declined$who", $data['reason'] ?? null);
            if ($doc['owner_id']) {
                Notifier::notify((int) $doc['owner_id'], 'document_declined', 'Document ' . $doc['number'] . ' declined',
                    'Your client declined "' . $doc['title'] . '" (' . $doc['number'] . ')' . $who . '.' . (!empty($data['reason']) ? "\n\n“" . $data['reason'] . '”' : ''),
                    '/documents/' . $doc['id']);
            }
            return $this->redirect($back, 'You declined this document. The sender has been notified.');
        });
    }

    /** The drawn signature of a signed document, for whoever holds the signing link. */
    /** PDF of the document as the client sees it (draft / void / unknown => 404). Not counted as a view. */
    public function pdf(Request $request, int|string $token): Response
    {
        $doc = $this->resolve((string) $token);
        return Tenant::run((int) $doc['organization_id'], function () use ($doc) {
            $sig = $doc['status'] === 'signed' ? Documents::signatureFile($doc) : null;
            $pdf = \App\Services\Pdf\DocumentPdf::render($doc, (string) $doc['body'], Tenant::org(), $sig);
            return $this->noStore(Response::download($pdf, $doc['number'] . '.pdf', 'application/pdf'));
        });
    }

    public function signature(Request $request, int|string $token): Response
    {
        $doc = $this->resolve((string) $token);
        $file = $doc['status'] === 'signed' ? Documents::signatureFile($doc) : null;
        if (!$file) {
            throw new HttpException(404, 'No signature image.');
        }
        return Response::file($file, 'signature.png', 'image/png', true)
            ->withHeader('Content-Security-Policy', "default-src 'none'; sandbox")
            ->withHeader('Cache-Control', 'private, no-store')
            ->withHeader('X-Robots-Tag', 'noindex, nofollow');
    }
}
