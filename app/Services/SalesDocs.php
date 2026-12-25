<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\DB;
use App\Core\Settings;
use App\Core\Tenant;
use App\Core\ValidationException;
use App\Models\SalesDocument;
use App\Models\SalesDocumentItem;

/**
 * Quotes & invoices domain logic shared by the CRM controllers and the public share page:
 * numbering, server-side totals, payment status, display status and timeline logging.
 */
final class SalesDocs
{
    public const PREFIX = ['quote' => 'QT-', 'invoice' => 'INV-'];
    public const LABEL = ['quote' => 'Quotation', 'invoice' => 'Invoice'];
    public const SEGMENT = ['quote' => 'quotes', 'invoice' => 'invoices'];

    /** Stored statuses per type: key => [label, colour]. */
    public const STATUSES = [
        'quote' => [
            'draft' => ['Draft', '#8f948c'], 'sent' => ['Sent', '#2f80d1'], 'accepted' => ['Accepted', '#1f9d6b'],
            'declined' => ['Declined', '#e2483d'], 'converted' => ['Invoiced', '#7c5cd6'], 'void' => ['Void', '#5c605a'],
        ],
        'invoice' => [
            'draft' => ['Draft', '#8f948c'], 'sent' => ['Sent', '#2f80d1'], 'partially_paid' => ['Partially paid', '#d98a0b'],
            'paid' => ['Paid', '#1f9d6b'], 'void' => ['Void', '#5c605a'],
        ],
    ];
    /** Computed (display only) statuses. */
    public const DERIVED = ['overdue' => ['Overdue', '#e2483d'], 'expired' => ['Expired', '#d98a0b']];

    /** Manual status changes allowed from each stored status (payments drive partially_paid / paid). */
    public const TRANSITIONS = [
        'quote' => [
            'draft' => ['sent', 'accepted', 'declined', 'void'],
            'sent' => ['accepted', 'declined', 'void'],
            'accepted' => ['void'],
            'declined' => ['sent', 'void'],
            'converted' => [],
            'void' => ['draft'],
        ],
        'invoice' => [
            'draft' => ['sent', 'void'],
            'sent' => ['void'],
            'partially_paid' => [],
            'paid' => [],
            'void' => ['draft'],
        ],
    ];

    /** Statuses in which the document content may still be edited. */
    public const EDITABLE = ['quote' => ['draft', 'sent', 'declined'], 'invoice' => ['draft', 'sent', 'partially_paid']];

    public const METHODS = [
        'bank_transfer' => 'Bank transfer', 'cash' => 'Cash', 'card' => 'Card', 'cheque' => 'Cheque',
        'upi' => 'UPI', 'online' => 'Online gateway', 'other' => 'Other',
    ];

    public const MAX_LINES = 200;

    /** Today's date in the organization's / viewer's timezone (Y-m-d). */
    public static function today(): string
    {
        try {
            return (new \DateTimeImmutable('now', new \DateTimeZone(org_tz())))->format('Y-m-d');
        } catch (\Throwable) {
            return gmdate('Y-m-d');
        }
    }

    public static function addDays(string $date, int $days): string
    {
        return date('Y-m-d', strtotime($date . ' +' . $days . ' days'));
    }

    /** A DATE column formatted for display. */
    public static function date(?string $date): string
    {
        return $date ? date('M d, Y', strtotime($date)) : '—';
    }

    /** Long random, URL-safe token for the public share link (48 hex chars = 192 bits). */
    public static function token(): string
    {
        do {
            $token = bin2hex(random_bytes(24));
        } while (ctype_digit($token)); // the router turns all-digit parameters into integers
        return $token;
    }

    public static function shareUrl(array $doc): string
    {
        return url('/q/' . $doc['public_token']);
    }

    public static function defaultTerms(string $type): string
    {
        return (string) Settings::org('sales_docs.' . $type . '_terms', '');
    }

    /** Number prefix of the organization for $type (Settings → quotation & invoice settings), e.g. "INV-". */
    public static function prefix(string $type): string
    {
        $p = (string) Settings::org('sales_docs.' . $type . '_prefix', '');
        return preg_match('~^[A-Za-z0-9/-]{1,12}$~', $p) ? $p : self::PREFIX[$type];
    }

    public static function paymentDays(): int
    {
        return max(0, min(365, (int) Settings::org('sales_docs.payment_days', 14)));
    }

    /**
     * Next number of the organization's sequence for $type ("QT-0001"). The sequence row is locked with
     * SELECT ... FOR UPDATE, so concurrent requests are serialized; call it inside the transaction that inserts the
     * document so the lock is held until the number is stored. Numbers already in use (e.g. imported data) are skipped.
     */
    public static function nextNumber(string $type): string
    {
        return DB::transaction(function () use ($type) {
            $org = Tenant::id();
            DB::query('INSERT IGNORE INTO sales_document_sequences (organization_id, type, last_number, updated_at) VALUES (?, ?, 0, ?)', [$org, $type, DB::now()]);
            $n = (int) DB::value('SELECT last_number FROM sales_document_sequences WHERE organization_id = ? AND type = ? FOR UPDATE', [$org, $type]);
            do {
                $n++;
                $number = self::prefix($type) . str_pad((string) $n, 4, '0', STR_PAD_LEFT);
            } while (DB::value('SELECT 1 FROM sales_documents WHERE organization_id = ? AND type = ? AND number = ?', [$org, $type, $number]));
            DB::query('UPDATE sales_document_sequences SET last_number = ?, updated_at = ? WHERE organization_id = ? AND type = ?', [$n, DB::now(), $org, $type]);
            return $number;
        });
    }

    /**
     * Validate submitted line items and compute every amount on the server (client totals are never trusted).
     * Blank rows are ignored. Line total = quantity x price - discount (before tax).
     *
     * @return array{items: array<int, array>, totals: array{subtotal: float, discount_total: float, tax_total: float, total: float}}
     */
    public static function computeLines(array $raw): array
    {
        $rows = [];
        foreach (array_values($raw) as $r) {
            if (!is_array($r)) {
                continue;
            }
            $desc = trim((string) (is_scalar($r['description'] ?? null) ? $r['description'] : ''));
            $pid = is_scalar($r['product_id'] ?? null) ? (int) $r['product_id'] : 0;
            if ($desc === '' && $pid <= 0) {
                continue;
            }
            $rows[] = $r + ['_desc' => $desc, '_pid' => $pid];
        }
        if (count($rows) > self::MAX_LINES) {
            throw new ValidationException(['items' => 'A document can have at most ' . self::MAX_LINES . ' lines.']);
        }
        $allowed = TenantGuard::ids('products', array_filter(array_column($rows, '_pid')));
        $names = [];
        if ($allowed) {
            $in = implode(',', array_fill(0, count($allowed), '?'));
            foreach (DB::select("SELECT id, name FROM products WHERE organization_id = ? AND id IN ($in)", [Tenant::id(), ...$allowed]) as $p) {
                $names[(int) $p['id']] = $p['name'];
            }
        }
        $num = static fn (mixed $v, float $default = 0.0): ?float => $v === null || $v === '' ? $default : (is_scalar($v) && is_numeric($v) ? (float) $v : null);

        $items = [];
        $sub = $disc = $tax = 0.0;
        foreach ($rows as $i => $r) {
            $line = $i + 1;
            $pid = $r['_pid'] > 0 ? $r['_pid'] : null;
            if ($pid !== null && !in_array($pid, $allowed, true)) {
                throw new ValidationException(['items' => "Line $line: the selected product is invalid."]);
            }
            $desc = $r['_desc'] !== '' ? $r['_desc'] : (string) ($names[$pid] ?? '');
            if (mb_strlen($desc) > 1000) {
                throw new ValidationException(['items' => "Line $line: the description may not exceed 1000 characters."]);
            }
            $qty = $num($r['quantity'] ?? null, 1.0);
            $price = $num($r['unit_price'] ?? null);
            $dPct = $num($r['discount_pct'] ?? null);
            $tPct = $num($r['tax_pct'] ?? null);
            if ($qty === null || $qty <= 0 || $qty > 1e9) {
                throw new ValidationException(['items' => "Line $line: quantity must be a number greater than 0."]);
            }
            if ($price === null || $price < 0 || $price > 1e12) {
                throw new ValidationException(['items' => "Line $line: unit price must be a number of 0 or more."]);
            }
            if ($dPct === null || $dPct < 0 || $dPct > 100 || $tPct === null || $tPct < 0 || $tPct > 100) {
                throw new ValidationException(['items' => "Line $line: discount and tax must be between 0 and 100%."]);
            }
            $qty = round($qty, 3);
            $price = round($price, 2);
            $gross = round($qty * $price, 2);
            $lineDisc = round($gross * $dPct / 100, 2);
            $net = round($gross - $lineDisc, 2);
            $lineTax = round($net * $tPct / 100, 2);
            $sub += $gross;
            $disc += $lineDisc;
            $tax += $lineTax;
            $items[] = [
                'product_id' => $pid, 'description' => $desc, 'quantity' => $qty, 'unit_price' => $price,
                'discount_pct' => round($dPct, 2), 'tax_pct' => round($tPct, 2), 'line_total' => $net, 'sort_order' => $i,
            ];
        }
        $sub = round($sub, 2);
        $disc = round($disc, 2);
        $tax = round($tax, 2);
        return ['items' => $items, 'totals' => [
            'subtotal' => $sub, 'discount_total' => $disc, 'tax_total' => $tax, 'total' => round($sub - $disc + $tax, 2),
        ]];
    }

    /** Replace a document's lines with the computed $items. */
    public static function saveItems(int $documentId, array $items): void
    {
        SalesDocumentItem::query()->where('document_id', $documentId)->delete();
        foreach ($items as $item) {
            SalesDocumentItem::create(['document_id' => $documentId] + $item);
        }
    }

    public static function items(int $documentId): array
    {
        return SalesDocumentItem::query()->where('document_id', $documentId)->orderBy('sort_order')->orderBy('id')->get();
    }

    /**
     * Recalculate amount_paid from the payments table and derive the invoice status from it.
     * @return array{0: string, 1: string} [old status, new status]
     */
    public static function refreshPayments(int $documentId): array
    {
        $doc = SalesDocument::find($documentId);
        if (!$doc || $doc['type'] !== 'invoice') {
            return ['', ''];
        }
        $paid = round((float) DB::value('SELECT COALESCE(SUM(amount), 0) FROM payments WHERE organization_id = ? AND document_id = ?', [Tenant::id(), $documentId]), 2);
        $status = $doc['status'];
        if ($status !== 'void') {
            if ($paid > 0 && $paid + 0.004 >= (float) $doc['total']) {
                $status = 'paid';
            } elseif ($paid > 0) {
                $status = 'partially_paid';
            } elseif (in_array($status, ['paid', 'partially_paid'], true)) {
                $status = $doc['sent_at'] ? 'sent' : 'draft';
            }
        }
        SalesDocument::update($documentId, ['amount_paid' => $paid, 'status' => $status]);
        return [$doc['status'], $status];
    }

    /** Status to show: adds "overdue" for unpaid invoices past due and "expired" for sent quotes past validity. */
    public static function displayStatus(array $doc): string
    {
        $today = self::today();
        if ($doc['type'] === 'invoice' && in_array($doc['status'], ['sent', 'partially_paid'], true) && $doc['due_date'] && $doc['due_date'] < $today) {
            return 'overdue';
        }
        if ($doc['type'] === 'quote' && $doc['status'] === 'sent' && $doc['valid_until'] && $doc['valid_until'] < $today) {
            return 'expired';
        }
        return $doc['status'];
    }

    public static function statusLabel(string $type, string $status): string
    {
        return (self::STATUSES[$type][$status] ?? self::DERIVED[$status] ?? [ucfirst($status)])[0];
    }

    public static function badge(array $doc): string
    {
        $s = self::displayStatus($doc);
        [$label, $color] = self::STATUSES[$doc['type']][$s] ?? self::DERIVED[$s] ?? [ucfirst($s), '#8f948c'];
        return badge($label, $color);
    }

    public static function balance(array $doc): float
    {
        return max(0.0, round((float) $doc['total'] - (float) $doc['amount_paid'], 2));
    }

    /** "Bill to" block: name, address lines and email of the customer / company / contact (current tenant). */
    public static function billTo(array $doc): array
    {
        $org = Tenant::id();
        $out = ['name' => '', 'attn' => '', 'lines' => [], 'email' => ''];
        $customer = $doc['customer_id'] ? DB::first('SELECT name, email, phone, NULL AS address FROM customers WHERE id = ? AND organization_id = ?', [$doc['customer_id'], $org]) : null;
        $company = $doc['company_id'] ? DB::first('SELECT name, email, phone, address FROM companies WHERE id = ? AND organization_id = ?', [$doc['company_id'], $org]) : null;
        $contact = $doc['contact_id'] ? DB::first("SELECT CONCAT_WS(' ', first_name, last_name) AS name, email, phone, address FROM contacts WHERE id = ? AND organization_id = ?", [$doc['contact_id'], $org]) : null;
        $main = $customer ?? $company ?? $contact;
        if (!$main) {
            return $out;
        }
        $out['name'] = (string) $main['name'];
        if ($contact && ($customer || $company)) {
            $out['attn'] = (string) $contact['name'];
        }
        foreach ([$main['address'] ?? null, $main['phone'] ?? null] as $l) {
            if ($l) {
                $out['lines'][] = (string) $l;
            }
        }
        foreach ([$contact, $customer, $company] as $src) {
            if ($src && !empty($src['email'])) {
                $out['email'] = (string) $src['email'];
                break;
            }
        }
        if ($out['email'] !== '') {
            $out['lines'][] = $out['email'];
        }
        return $out;
    }

    /**
     * Add an entry to the timeline of every record the document is linked to (deal, customer, contact, company),
     * so a quote sent / accepted / paid shows up where the salesperson works.
     */
    public static function logRelated(array $doc, string $activityType, string $title, ?string $body = null): void
    {
        foreach (['deal_id' => 'deal', 'customer_id' => 'customer', 'contact_id' => 'contact', 'company_id' => 'company'] as $col => $subject) {
            if (!empty($doc[$col])) {
                try {
                    Activity::log($subject, (int) $doc[$col], $activityType, $title, $body, ['sales_document_id' => (int) $doc['id']]);
                } catch (\Throwable $e) {
                    \App\Core\Logger::exception($e);
                }
            }
        }
    }

    /** "Quotation QT-0001" */
    public static function title(array $doc): string
    {
        return self::LABEL[$doc['type']] . ' ' . $doc['number'];
    }
}
