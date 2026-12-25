<?php
declare(strict_types=1);

namespace App\Services\Pdf;

use App\Services\SalesDocs;
use App\Services\Uploads;

/**
 * PDF version of a quotation / invoice, laid out like app/Views/org/sales_docs/_document.php:
 * brand bar, organization (logo or name), title + number + status, bill-to, dates, line items, totals, notes, terms.
 */
final class SalesDocPdf
{
    public const INK = '#1d1f1c';
    public const MUTED = '#6b7068';
    public const RULE = '#e3e5e0';
    public const HEAD_FILL = '#f3f4f1';

    /**
     * @param array $doc   sales_documents row
     * @param array $items sales_document_items rows
     * @param array $billTo SalesDocs::billTo()
     * @param array $org   organizations row (current tenant)
     */
    public static function render(array $doc, array $items, array $billTo, array $org): string
    {
        $isInvoice = $doc['type'] === 'invoice';
        $cur = (string) $doc['currency'];
        $amount = fn ($v) => money($v, $cur);
        $qty = fn ($q) => rtrim(rtrim(number_format((float) $q, 3, '.', ','), '0'), '.');
        $pct = fn ($p) => rtrim(rtrim(number_format((float) $p, 2), '0'), '.') . '%';

        $pdf = new PdfWriter(SalesDocs::title($doc));
        $pdf->setFooter($doc['number'] . ' · ' . ($org['name'] ?? ''));
        $pdf->setTextColor(self::INK);
        $pdf->addPage();
        $m = $pdf->margin();
        $cw = $pdf->contentWidth();
        $right = $m + $cw;

        // ---- header: brand (left), title / number / status (right)
        $leftBottom = self::brandHeader($pdf, $org, $cw * 0.55, array_filter([$org['address'] ?? null, $org['phone'] ?? null, $org['email'] ?? null, $org['website'] ?? null]));
        $status = SalesDocs::displayStatus($doc);
        [$statusLabel, $statusColor] = SalesDocs::STATUSES[$doc['type']][$status] ?? SalesDocs::DERIVED[$status] ?? [ucfirst($status), '#8f948c'];
        $pdf->textRight($right, $m + 20, strtoupper(SalesDocs::LABEL[$doc['type']]), 'B', 20, self::INK);
        $pdf->textRight($right, $m + 38, (string) $doc['number'], 'B', 11, self::MUTED);
        $bw = $pdf->width($statusLabel, 'B', 8.5) + 14;
        $pdf->rect($right - $bw, $m + 46, $bw, 15, $statusColor);
        $pdf->text($right - $bw + 7, $m + 56.5, $statusLabel, 'B', 8.5, '#ffffff');
        $pdf->y = max($leftBottom, $m + 66) + 22;

        // ---- parties (left) and meta (right)
        $top = $pdf->y;
        $colW = $cw * 0.5;
        $pdf->text($m, $pdf->y + 7, strtoupper($isInvoice ? 'Bill to' : 'Prepared for'), 'B', 7.5, self::MUTED);
        $pdf->y += 13;
        if ($billTo['name'] !== '') {
            $pdf->paragraph($billTo['name'], $m, $colW, 'B', 11, self::INK, 1.35);
            if ($billTo['attn'] !== '') {
                $pdf->paragraph('Attn: ' . $billTo['attn'], $m, $colW, 'R', 9, self::MUTED, 1.4);
            }
            foreach ($billTo['lines'] as $l) {
                $pdf->paragraph((string) $l, $m, $colW, 'R', 9, self::MUTED, 1.4);
            }
        } else {
            $pdf->paragraph('-', $m, $colW, 'R', 9, self::MUTED);
        }
        $leftEnd = $pdf->y;

        $meta = [['Issue date', SalesDocs::date($doc['issue_date'])]];
        $meta[] = $isInvoice ? ['Due date', SalesDocs::date($doc['due_date'])] : ['Valid until', SalesDocs::date($doc['valid_until'])];
        $meta[] = ['Currency', $cur];
        $meta[] = $isInvoice ? ['Balance due', $amount(SalesDocs::balance($doc))] : ['Total', $amount($doc['total'])];
        $my = $top + 7;
        $labelX = $right - 210;
        foreach ($meta as $i => [$k, $v]) {
            $last = $i === count($meta) - 1;
            $pdf->text($labelX, $my, $k, 'R', 9, self::MUTED);
            $pdf->textRight($right, $my, $v, $last ? 'B' : 'R', $last ? 10.5 : 9, self::INK);
            $my += $last ? 0 : 16;
        }
        $pdf->y = max($leftEnd, $my + 6) + 18;

        // ---- line items
        $showDisc = (bool) array_filter($items, fn ($i) => (float) $i['discount_pct'] > 0);
        $showTax = (bool) array_filter($items, fn ($i) => (float) $i['tax_pct'] > 0);
        $cols = [['#', 22, 'L']];
        $numeric = [['Qty', 42], ['Unit price', 78]];
        if ($showDisc) {
            $numeric[] = ['Discount', 52];
        }
        if ($showTax) {
            $numeric[] = ['Tax', 44];
        }
        $numeric[] = ['Amount', 84];
        $descW = $cw - 22 - array_sum(array_column($numeric, 1));
        $cols[] = ['Description', $descW, 'L'];
        foreach ($numeric as [$label, $w]) {
            $cols[] = [$label, $w, 'R'];
        }
        $pad = 6.0;
        $drawHead = function (PdfWriter $p) use ($cols, $m, $cw, $pad): void {
            $p->rect($m, $p->y, $cw, 20, self::HEAD_FILL);
            $x = $m;
            foreach ($cols as [$label, $w, $align]) {
                $align === 'R'
                    ? $p->textRight($x + $w - $pad, $p->y + 13, $label, 'B', 8.5, self::MUTED)
                    : $p->text($x + $pad, $p->y + 13, $label, 'B', 8.5, self::MUTED);
                $x += $w;
            }
            $p->y += 20;
        };
        $pdf->need(60);
        $drawHead($pdf);
        $pdf->onPageBreak($drawHead);

        $size = 9.0;
        $lh = $size * 1.4;
        foreach (array_values($items) as $n => $it) {
            $descLines = $pdf->wrap((string) $it['description'], $descW - 2 * $pad, 'R', $size);
            $cells = [(string) ($n + 1), null, $qty($it['quantity']), $amount($it['unit_price'])];
            if ($showDisc) {
                $cells[] = (float) $it['discount_pct'] > 0 ? $pct($it['discount_pct']) : '-';
            }
            if ($showTax) {
                $cells[] = (float) $it['tax_pct'] > 0 ? $pct($it['tax_pct']) : '-';
            }
            $cells[] = $amount($it['line_total']);

            // Long descriptions flow over pages line by line; the first chunk carries the numeric cells.
            $first = true;
            $remaining = $descLines;
            while ($remaining) {
                $fit = max(1, (int) floor(($pdf->bottom() - $pdf->y - 2 * $pad) / $lh));
                if ($first && count($remaining) > $fit && $fit < min(3, count($remaining))) {
                    $pdf->need(PdfWriter::PAGE_H); // not even a few lines fit: start the row on a new page
                    $fit = max(1, (int) floor(($pdf->bottom() - $pdf->y - 2 * $pad) / $lh));
                }
                $chunk = array_splice($remaining, 0, $fit);
                $rowH = count($chunk) * $lh + 2 * $pad;
                $pdf->need($rowH);
                $base = $pdf->y + $pad + $size * 0.95;
                $x = $m;
                foreach ($cols as $ci => [$label, $w, $align]) {
                    if ($ci === 1) {
                        foreach ($chunk as $li => $line) {
                            $pdf->text($x + $pad, $base + $li * $lh, $line, 'R', $size, self::INK);
                        }
                    } elseif ($first) {
                        $val = (string) $cells[$ci];
                        $fs = $pdf->fitSize($val, $w - 2 * $pad, $ci === count($cols) - 1 ? 'B' : 'R', $size);
                        $align === 'R'
                            ? $pdf->textRight($x + $w - $pad, $base, $val, $ci === count($cols) - 1 ? 'B' : 'R', $fs, $ci === 0 ? self::MUTED : self::INK)
                            : $pdf->text($x + $pad, $base, $val, 'R', $fs, self::MUTED);
                    }
                    $x += $w;
                }
                $pdf->y += $rowH;
                $first = false;
            }
            $pdf->line($m, $pdf->y, $right, $pdf->y, self::RULE, 0.6);
        }
        $pdf->onPageBreak(null);

        // ---- totals
        $rows = [['Subtotal', $amount($doc['subtotal']), false]];
        if ((float) $doc['discount_total'] > 0) {
            $rows[] = ['Discount', '-' . $amount($doc['discount_total']), false];
        }
        if ((float) $doc['tax_total'] > 0 || $showTax) {
            $rows[] = ['Tax', $amount($doc['tax_total']), false];
        }
        $rows[] = ['Total', $amount($doc['total']), true];
        if ($isInvoice && (float) $doc['amount_paid'] > 0) {
            $rows[] = ['Paid', '-' . $amount($doc['amount_paid']), false];
            $rows[] = ['Balance due', $amount(SalesDocs::balance($doc)), true];
        }
        $pdf->y += 10;
        $pdf->need(count($rows) * 20 + 10);
        $sumX = $right - 230;
        foreach ($rows as [$label, $val, $grand]) {
            if ($grand) {
                $pdf->line($sumX, $pdf->y, $right, $pdf->y, self::INK, 0.8);
                $pdf->y += 4;
            }
            $fs = $grand ? 11 : 9.5;
            $pdf->text($sumX, $pdf->y + 12, $label, $grand ? 'B' : 'R', $fs, $grand ? self::INK : self::MUTED);
            $pdf->textRight($right, $pdf->y + 12, $val, $grand ? 'B' : 'R', $pdf->fitSize($val, 140, $grand ? 'B' : 'R', $fs), self::INK);
            $pdf->y += $grand ? 22 : 18;
        }

        // ---- notes & terms
        foreach (['notes' => 'Notes', 'terms' => 'Terms & conditions'] as $col => $label) {
            $text = trim((string) ($doc[$col] ?? ''));
            if ($text === '') {
                continue;
            }
            $pdf->y += 12;
            $pdf->need(40);
            $pdf->text($m, $pdf->y + 7, strtoupper($label), 'B', 7.5, self::MUTED);
            $pdf->y += 14;
            $pdf->paragraph($text, $m, $cw, 'R', 9, self::INK, 1.45);
        }

        // ---- client response (quotes)
        if (!$isInvoice && in_array($doc['status'], ['accepted', 'declined', 'converted'], true) && ($doc['accepted_at'] || $doc['declined_at'])) {
            $line = $doc['status'] === 'declined' ? 'Declined on ' . fmt_date($doc['declined_at']) : 'Accepted on ' . fmt_date($doc['accepted_at']);
            if (!empty($doc['response_note'])) {
                $line .= ' · ' . $doc['response_note'];
            }
            $pdf->y += 14;
            $pdf->need(30);
            $pdf->line($m, $pdf->y, $right, $pdf->y, self::RULE, 0.6);
            $pdf->y += 8;
            $pdf->paragraph($line, $m, $cw, 'I', 9, self::MUTED);
        }

        return $pdf->output();
    }

    /**
     * Brand bar + organization logo / name + "from" lines in the top-left. Returns the y below the block.
     * Shared with DocumentPdf.
     */
    public static function brandHeader(PdfWriter $pdf, array $org, float $width, array $lines = []): float
    {
        $color = preg_match('/^#[0-9a-fA-F]{6}$/', (string) ($org['primary_color'] ?? '')) ? $org['primary_color'] : '#4f46e5';
        $pdf->rect(0, 0, PdfWriter::PAGE_W, 6, $color);
        $m = $pdf->margin();
        $y = $m;
        $logo = self::logo($org);
        $drawn = $logo !== null ? $pdf->image($logo, $m, $y, 150, 46) : null;
        if ($drawn) {
            $y += $drawn[1] + 8;
        }
        $pdf->y = $y;
        $pdf->paragraph((string) ($org['name'] ?? ''), $m, $width, 'B', 14, self::INK, 1.3);
        foreach ($lines as $l) {
            $pdf->paragraph((string) $l, $m, $width, 'R', 8.5, self::MUTED, 1.4);
        }
        return $pdf->y;
    }

    /** Raw bytes of the organization's logo when it is a readable PNG / JPEG inside the uploads folder, else null. */
    public static function logo(array $org): ?string
    {
        $path = (string) ($org['logo_path'] ?? '');
        if ($path === '' || !preg_match('#^[A-Za-z0-9._/-]+\.(png|jpe?g)$#i', $path) || str_contains($path, '..')) {
            return null;
        }
        $abs = Uploads::absolute($path);
        if (!is_file($abs) || filesize($abs) > 5 * 1024 * 1024) {
            return null;
        }
        $bytes = @file_get_contents($abs);
        return is_string($bytes) && $bytes !== '' ? $bytes : null;
    }
}
