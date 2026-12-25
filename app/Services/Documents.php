<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\DB;
use App\Core\Tenant;
use App\Core\ValidationException;

/**
 * Documents & E-Signature domain logic shared by the CRM controllers and the public signing page:
 * numbering, share tokens, placeholder merging, content hashing, signature image validation/storage, statuses.
 */
final class Documents
{
    public const PREFIX = 'DOC-';

    /** Stored statuses: key => [label, colour]. */
    public const STATUSES = [
        'draft' => ['Draft', '#8f948c'], 'sent' => ['Sent', '#2f80d1'], 'viewed' => ['Viewed', '#7c5cd6'],
        'signed' => ['Signed', '#1f9d6b'], 'declined' => ['Declined', '#e2483d'], 'void' => ['Void', '#5c605a'],
    ];
    /** Computed (display only) status: sent / viewed but past expires_at. */
    public const DERIVED = ['expired' => ['Expired', '#d98a0b']];

    /** Statuses in which the client can still sign or decline (when not expired). */
    public const OPEN = ['sent', 'viewed'];

    public const MAX_BODY = 200000;
    public const MAX_SIGNATURE_BYTES = 307200; // 300 KB

    /** Placeholders available in templates and drafts: key => description. */
    public const PLACEHOLDERS = [
        'client_name' => 'Signer / client name', 'client_email' => 'Signer / client email', 'company' => 'Client company',
        'deal_title' => 'Deal title', 'deal_value' => 'Deal value', 'date' => 'Date the document is sent',
        'org_name' => 'Your organization', 'owner_name' => 'Document owner',
    ];

    /** One-click starter templates offered on the empty state: key => [name, category, body]. */
    public const STARTERS = [
        'service_agreement' => ['Service Agreement', 'Contract', <<<'MD'
# Service Agreement

This Service Agreement is entered into on **{{date}}** between **{{org_name}}** ("the Provider") and **{{client_name}}** ("the Client"), {{company}}.

## 1. Services
The Provider will deliver the services described in *{{deal_title}}*, with the care and skill expected of a professional provider.

## 2. Fees and payment
- Total fee: **{{deal_value}}**
- Invoices are payable within 14 days of the invoice date.
- Late payments may delay delivery of the services.

## 3. Term and termination
This agreement starts on the date it is signed and continues until the services are completed. Either party may end it with 14 days' written notice.

## 4. Confidentiality
Both parties will keep each other's confidential information private and use it only for the purpose of this agreement.

## 5. Acceptance
By signing below, the Client confirms they have read and agree to these terms.

Prepared by {{owner_name}}, {{org_name}}.
MD],
        'booking_confirmation' => ['Booking Confirmation', 'Confirmation', <<<'MD'
# Booking Confirmation

Dear {{client_name}},

Thank you for choosing **{{org_name}}**. This document confirms your booking for **{{deal_title}}**.

## Booking details
- Client: {{client_name}} ({{client_email}})
- Amount: **{{deal_value}}**
- Confirmed on: {{date}}
- Your contact: {{owner_name}}

## Terms
1. A booking is final once this confirmation is signed.
2. Changes can be requested in writing up to 7 days before the booked date.
3. Cancellations made less than 7 days before the booked date may be charged in full.

Please sign below to confirm your booking.
MD],
        'nda' => ['Mutual NDA', 'Legal', <<<'MD'
# Mutual Non-Disclosure Agreement

This agreement is made on **{{date}}** between **{{org_name}}** and **{{client_name}}** {{company}} (each a "Party").

## 1. Purpose
The Parties wish to share confidential information to evaluate and carry out *{{deal_title}}*.

## 2. Confidential information
Confidential information means any non-public business, technical or financial information disclosed by one Party to the other, in any form.

## 3. Obligations
Each Party will:
- use the other Party's confidential information only for the purpose above;
- not disclose it to anyone except employees and advisers who need to know it;
- protect it with at least reasonable care.

## 4. Duration
These obligations last for **two years** from the date of signature.

## 5. Return of information
On request, each Party will return or destroy the other Party's confidential information.

Signed electronically by the Parties.
MD],
    ];

    /** Long random, URL-safe token for the signing link (48 hex chars = 192 bits), never all digits. */
    public static function token(): string
    {
        do {
            $token = bin2hex(random_bytes(24));
        } while (ctype_digit($token));
        return $token;
    }

    public static function signUrl(array $doc): string
    {
        return url('/sign/' . $doc['public_token']);
    }

    /** SHA-256 of the exact body text the client sees and signs. */
    public static function hash(string $body): string
    {
        return hash('sha256', $body);
    }

    /** True when the stored body still matches the hash frozen when the document was sent. */
    public static function integrityOk(array $doc): bool
    {
        return !empty($doc['content_hash']) && hash_equals((string) $doc['content_hash'], self::hash((string) $doc['body']));
    }

    public static function isExpired(array $doc): bool
    {
        return in_array($doc['status'], self::OPEN, true) && !empty($doc['expires_at']) && $doc['expires_at'] < DB::now();
    }

    /** The client can sign / decline right now. */
    public static function isOpen(array $doc): bool
    {
        return in_array($doc['status'], self::OPEN, true) && !self::isExpired($doc);
    }

    public static function displayStatus(array $doc): string
    {
        return self::isExpired($doc) ? 'expired' : (string) $doc['status'];
    }

    public static function statusLabel(string $status): string
    {
        return (self::STATUSES[$status] ?? self::DERIVED[$status] ?? [ucfirst($status)])[0];
    }

    public static function badge(array $doc): string
    {
        $s = self::displayStatus($doc);
        [$label, $color] = self::STATUSES[$s] ?? self::DERIVED[$s] ?? [ucfirst($s), '#8f948c'];
        return badge($label, $color);
    }

    /**
     * Next DOC-0001 number of the current organization. The sequence row is locked (SELECT ... FOR UPDATE);
     * call inside the transaction that inserts the document. Numbers already taken are skipped.
     */
    public static function nextNumber(): string
    {
        return DB::transaction(function () {
            $org = Tenant::id();
            DB::query('INSERT IGNORE INTO document_sequences (organization_id, last_number, updated_at) VALUES (?, 0, ?)', [$org, DB::now()]);
            $n = (int) DB::value('SELECT last_number FROM document_sequences WHERE organization_id = ? FOR UPDATE', [$org]);
            do {
                $n++;
                $number = self::PREFIX . str_pad((string) $n, 4, '0', STR_PAD_LEFT);
            } while (DB::value('SELECT 1 FROM documents WHERE organization_id = ? AND number = ?', [$org, $number]));
            DB::query('UPDATE document_sequences SET last_number = ?, updated_at = ? WHERE organization_id = ?', [$n, DB::now(), $org]);
            return $number;
        });
    }

    /** Linked customer / contact / company / deal / owner of a document (current tenant). */
    public static function related(array $doc): array
    {
        $org = Tenant::id();
        $customer = !empty($doc['customer_id']) ? DB::first('SELECT id, name, email, company_id FROM customers WHERE id = ? AND organization_id = ?', [$doc['customer_id'], $org]) : null;
        $contact = !empty($doc['contact_id']) ? DB::first("SELECT id, CONCAT_WS(' ', first_name, last_name) AS name, email, company_id FROM contacts WHERE id = ? AND organization_id = ?", [$doc['contact_id'], $org]) : null;
        $companyId = !empty($doc['company_id']) ? $doc['company_id'] : (($customer['company_id'] ?? null) ?: ($contact['company_id'] ?? null));
        $company = $companyId ? DB::first('SELECT id, name, email FROM companies WHERE id = ? AND organization_id = ?', [$companyId, $org]) : null;
        $deal = !empty($doc['deal_id']) ? DB::first('SELECT id, title, value, currency FROM deals WHERE id = ? AND organization_id = ?', [$doc['deal_id'], $org]) : null;
        $owner = !empty($doc['owner_id']) ? DB::first('SELECT id, name, email FROM users WHERE id = ? AND organization_id = ?', [$doc['owner_id'], $org]) : null;
        return compact('customer', 'contact', 'company', 'deal', 'owner');
    }

    /** Default signer name / email from the linked records (contact first, then customer, then company). */
    public static function defaultSigner(array $doc): array
    {
        $r = self::related($doc);
        $name = trim((string) ($doc['signer_name'] ?? ''));
        $email = trim((string) ($doc['signer_email'] ?? ''));
        foreach (['contact', 'customer', 'company'] as $k) {
            if ($name === '' && !empty($r[$k]['name'])) {
                $name = trim((string) $r[$k]['name']);
            }
            if ($email === '' && !empty($r[$k]['email'])) {
                $email = (string) $r[$k]['email'];
            }
        }
        return ['name' => $name, 'email' => $email];
    }

    /** Placeholder values for a document (current tenant). */
    public static function values(array $doc): array
    {
        $r = self::related($doc);
        $signer = self::defaultSigner($doc);
        $org = Tenant::org();
        return [
            'client_name' => $signer['name'],
            'client_email' => $signer['email'],
            'company' => (string) ($r['company']['name'] ?? ''),
            'deal_title' => (string) ($r['deal']['title'] ?? ''),
            'deal_value' => $r['deal'] ? money($r['deal']['value'], $r['deal']['currency']) : '',
            'date' => fmt_date(DB::now(), 'F j, Y'),
            'org_name' => (string) ($org['name'] ?? ''),
            'owner_name' => (string) ($r['owner']['name'] ?? ''),
        ];
    }

    /**
     * Replace {{placeholders}} with $values. Values are flattened to one line so they cannot add headings or lists;
     * unknown placeholders are left untouched. The renderer escapes everything, so values are never HTML.
     */
    public static function merge(string $body, array $values): string
    {
        return (string) preg_replace_callback('/\{\{\s*([a-z_]{1,40})\s*\}\}/', function (array $m) use ($values) {
            if (!array_key_exists($m[1], $values)) {
                return $m[0];
            }
            return trim((string) preg_replace('/\s+/u', ' ', (string) $values[$m[1]]));
        }, $body);
    }

    /**
     * Decode and validate a drawn signature: a data:image/png;base64 URL whose content really is a PNG image
     * (magic bytes, image header and MIME sniffing) of at most 300 KB. Returns the PNG bytes.
     */
    public static function decodeSignature(string $dataUrl): string
    {
        $prefix = 'data:image/png;base64,';
        $invalid = new ValidationException(['signature' => 'Please draw your signature in the box (or switch to "Type").']);
        if (!str_starts_with($dataUrl, $prefix)) {
            throw $invalid;
        }
        $b64 = substr($dataUrl, strlen($prefix));
        if (strlen($b64) > intdiv(self::MAX_SIGNATURE_BYTES + 2, 3) * 4 + 8) {
            throw new ValidationException(['signature' => 'The signature image is too large.']);
        }
        $png = base64_decode($b64, true);
        if ($png === false || strlen($png) < 60) {
            throw $invalid;
        }
        if (strlen($png) > self::MAX_SIGNATURE_BYTES) {
            throw new ValidationException(['signature' => 'The signature image is too large.']);
        }
        if (!str_starts_with($png, "\x89PNG\r\n\x1a\n")) {
            throw $invalid;
        }
        $info = @getimagesizefromstring($png);
        if (!$info || ($info[2] ?? null) !== IMAGETYPE_PNG || $info[0] < 1 || $info[1] < 1 || $info[0] > 4000 || $info[1] > 4000) {
            throw $invalid;
        }
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($png);
        if ($mime !== 'image/png') {
            throw $invalid;
        }
        return $png;
    }

    /** Store PNG bytes under storage/uploads/org-{id}/signatures with a random name; returns the relative path. */
    public static function storeSignature(int $orgId, string $png): string
    {
        $dir = 'org-' . $orgId . '/signatures';
        $abs = Uploads::absolute($dir);
        if (!is_dir($abs) && !mkdir($abs, 0755, true) && !is_dir($abs)) {
            throw new \RuntimeException('Cannot create the signature directory.');
        }
        $name = bin2hex(random_bytes(16)) . '.png';
        if (file_put_contents($abs . '/' . $name, $png, LOCK_EX) !== strlen($png)) {
            throw new \RuntimeException('Failed to store the signature.');
        }
        return $dir . '/' . $name;
    }

    /** Absolute path of a document's stored signature, or null when there is none / it is missing. */
    public static function signatureFile(array $doc): ?string
    {
        $path = (string) ($doc['signature_path'] ?? '');
        if ($path === '' || !preg_match('#^org-' . (int) $doc['organization_id'] . '/signatures/[a-f0-9]{32}\.png$#', $path)) {
            return null;
        }
        $abs = Uploads::absolute($path);
        return is_file($abs) ? $abs : null;
    }

    /** Add an entry to the timeline of the records the document is linked to. */
    public static function logRelated(array $doc, string $activityType, string $title, ?string $body = null): void
    {
        foreach (['deal_id' => 'deal', 'customer_id' => 'customer', 'contact_id' => 'contact', 'company_id' => 'company'] as $col => $subject) {
            if (!empty($doc[$col])) {
                try {
                    Activity::log($subject, (int) $doc[$col], $activityType, $title, $body, ['document_id' => (int) $doc['id']]);
                } catch (\Throwable $e) {
                    \App\Core\Logger::exception($e);
                }
            }
        }
    }

    /** "DOC-0001 · Service Agreement" */
    public static function title(array $doc): string
    {
        return $doc['number'] . ' · ' . $doc['title'];
    }

    /** Signed time in UTC for the certificate. */
    public static function utc(?string $datetime): string
    {
        return $datetime ? gmdate('Y-m-d H:i:s', (int) strtotime($datetime . ' UTC')) . ' UTC' : '—';
    }
}
