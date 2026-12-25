<?php
declare(strict_types=1);

namespace App\Services\Pdf;

use App\Services\Documents;

/**
 * PDF version of an e-sign document (app/Views/org/documents/_paper.php): brand header, the Markdown-lite body
 * (same rules as DocMarkdown: # headings, **bold**, *italic*, - / 1. lists, --- rules, paragraphs and line breaks)
 * and, once signed, the signature (drawn PNG or typed name) with its certificate.
 */
final class DocumentPdf
{
    private const HEADING = [1 => 15.0, 2 => 12.5, 3 => 11.0];

    /**
     * @param array   $doc           documents row
     * @param string  $body          Markdown-lite source to print (placeholders already merged for drafts)
     * @param array   $org           organizations row
     * @param ?string $signatureFile absolute path of the drawn signature PNG, when there is one
     */
    public static function render(array $doc, string $body, array $org, ?string $signatureFile = null): string
    {
        $pdf = new PdfWriter(Documents::title($doc));
        $pdf->setFooter($doc['number'] . ' · ' . ($doc['title'] ?? ''));
        $pdf->setTextColor(SalesDocPdf::INK);
        $pdf->addPage();
        $m = $pdf->margin();
        $cw = $pdf->contentWidth();
        $right = $m + $cw;

        $leftBottom = SalesDocPdf::brandHeader($pdf, $org, $cw * 0.6);
        $status = Documents::displayStatus($doc);
        [$label, $color] = Documents::STATUSES[$status] ?? Documents::DERIVED[$status] ?? [ucfirst($status), '#8f948c'];
        $pdf->textRight($right, $m + 12, (string) $doc['number'], 'B', 11, SalesDocPdf::MUTED);
        $bw = $pdf->width($label, 'B', 8.5) + 14;
        $pdf->rect($right - $bw, $m + 20, $bw, 15, $color);
        $pdf->text($right - $bw + 7, $m + 30.5, $label, 'B', 8.5, '#ffffff');
        $pdf->y = max($leftBottom, $m + 40) + 10;
        $pdf->line($m, $pdf->y, $right, $pdf->y, SalesDocPdf::RULE, 0.8);
        $pdf->y += 16;

        self::body($pdf, $body);

        if (($doc['status'] ?? '') === 'signed') {
            self::signature($pdf, $doc, $signatureFile);
        }
        return $pdf->output();
    }

    /** Lay out the Markdown-lite body at the cursor. */
    public static function body(PdfWriter $pdf, string $text): void
    {
        $m = $pdf->margin();
        $cw = $pdf->contentWidth();
        $size = 10.0;
        $para = [];
        $list = null;
        $num = 0;

        $flush = function () use (&$para, $pdf, $m, $cw, $size): void {
            if (!$para) {
                return;
            }
            $runs = [];
            foreach ($para as $i => $line) {
                if ($i > 0) {
                    $runs[] = ["\n", 'R'];
                }
                array_push($runs, ...self::inline($line));
            }
            $pdf->richParagraph($runs, $m, $cw, $size, null, 1.45);
            $pdf->y += 6;
            $para = [];
        };
        $closeList = function () use (&$list, &$num, $pdf): void {
            if ($list !== null) {
                $pdf->y += 5;
            }
            $list = null;
            $num = 0;
        };

        foreach (preg_split('/\r\n|\r|\n/', $text) ?: [] as $line) {
            $line = rtrim($line);
            if (trim($line) === '') {
                $flush();
                $closeList();
                continue;
            }
            if (preg_match('/^\s{0,3}(#{1,3})\s+(.+)$/u', $line, $mm)) {
                $flush();
                $closeList();
                $level = strlen($mm[1]);
                $hs = self::HEADING[$level];
                $pdf->y += $level === 1 ? 8 : 5;
                $pdf->need($hs * 3); // keep a heading with the start of what follows
                $pdf->richParagraph(self::inline(rtrim($mm[2], ' #'), 'B'), $m, $cw, $hs, SalesDocPdf::INK, 1.3);
                $pdf->y += 4;
                continue;
            }
            if (preg_match('/^\s{0,3}(-{3,}|\*{3,}|_{3,})\s*$/', $line)) {
                $flush();
                $closeList();
                $pdf->need(14);
                $pdf->y += 5;
                $pdf->line($m, $pdf->y, $m + $cw, $pdf->y, SalesDocPdf::RULE, 0.8);
                $pdf->y += 9;
                continue;
            }
            $isUl = preg_match('/^\s*[-*+]\s+(.+)$/u', $line, $ul);
            $isOl = !$isUl && preg_match('/^\s*\d{1,3}[.)]\s+(.+)$/u', $line, $ol);
            if ($isUl || $isOl) {
                $flush();
                $type = $isUl ? 'ul' : 'ol';
                if ($list !== $type) {
                    $closeList();
                    $list = $type;
                }
                $num++;
                $marker = $isUl ? "\u{2022}" : $num . '.';
                $indent = 18.0;
                $pdf->need($size * 1.45);
                $pdf->textRight($m + $indent - 5, $pdf->y + $size * 0.95, $marker, 'R', $size, SalesDocPdf::INK);
                $pdf->richParagraph(self::inline($isUl ? $ul[1] : $ol[1]), $m + $indent, $cw - $indent, $size, null, 1.45);
                $pdf->y += 2;
                continue;
            }
            $closeList();
            $para[] = trim($line);
        }
        $flush();
    }

    /**
     * One line of Markdown-lite into styled runs: **bold**, *italic* (italic inside bold = bold italic).
     * @return array<int, array{0: string, 1: string}>
     */
    public static function inline(string $text, string $base = 'R'): array
    {
        $runs = [];
        $parts = preg_split('/\*\*(?=\S)(.+?)(?<=\S)\*\*/u', $text, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$text];
        foreach ($parts as $i => $part) {
            if ($part === '') {
                continue;
            }
            $bold = $i % 2 === 1 || $base === 'B';
            $sub = preg_split('/(?<![*\w])\*(?=[^\s*])(.+?)(?<=[^\s*])\*(?![*\w])/u', $part, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$part];
            foreach ($sub as $j => $piece) {
                if ($piece === '') {
                    continue;
                }
                $italic = $j % 2 === 1;
                $runs[] = [$piece, $bold ? ($italic ? 'BI' : 'B') : ($italic ? 'I' : 'R')];
            }
        }
        return $runs ?: [['', $base]];
    }

    /** Signature (image or typed name) on the left, certificate on the right; kept together on one page. */
    private static function signature(PdfWriter $pdf, array $doc, ?string $signatureFile): void
    {
        $m = $pdf->margin();
        $cw = $pdf->contentWidth();
        $pdf->y += 14;
        $pdf->need(190);
        $top = $pdf->y;
        $pdf->line($m, $top, $m + $cw, $top, SalesDocPdf::RULE, 0.8);
        $top += 14;
        $name = (string) ($doc['signature_name_typed'] ?? '');

        // Left: signature box
        $boxW = 200.0;
        $boxH = 78.0;
        $pdf->rect($m, $top, $boxW, $boxH, '#fbfbfa', 'FS', SalesDocPdf::RULE);
        $drawn = null;
        if ($signatureFile && is_file($signatureFile) && filesize($signatureFile) <= 2 * 1024 * 1024) {
            $png = (string) @file_get_contents($signatureFile);
            $drawn = $png !== '' ? $pdf->image($png, $m + 8, $top + 6, $boxW - 16, $boxH - 12) : null;
        }
        if (!$drawn) {
            $fs = $pdf->fitSize($name, $boxW - 20, 'I', 22, 9);
            $pdf->text($m + 10, $top + $boxH / 2 + $fs * 0.35, $name, 'I', $fs, SalesDocPdf::INK);
        }
        $pdf->y = $top + $boxH + 6;
        $pdf->paragraph('Signed by ' . $name, $m, $boxW, 'R', 8.5, SalesDocPdf::MUTED);
        $leftEnd = $pdf->y;

        // Right: certificate
        $x = $m + $boxW + 24;
        $w = $m + $cw - $x;
        $labelW = 62.0;
        $pdf->y = $top;
        $pdf->paragraph('Signature certificate', $x, $w, 'B', 10, SalesDocPdf::INK, 1.4);
        $pdf->y += 3;
        $rows = [
            ['Document', $doc['number'] . ' · ' . ($doc['title'] ?? '')],
            ['Signer', $name . (!empty($doc['signer_email']) ? ' <' . $doc['signer_email'] . '>' : '')],
            ['Signed at', Documents::utc($doc['signed_at'] ?? null)],
            ['Method', (($doc['signature_method'] ?? '') === 'type' ? 'Typed signature' : 'Drawn signature') . ' · agreed to sign electronically'],
            ['IP address', (string) (($doc['signer_ip'] ?? '') ?: '-')],
        ];
        if (!empty($doc['sent_at'])) {
            $rows[] = ['Sent at', Documents::utc($doc['sent_at'])];
        }
        foreach ($rows as [$k, $v]) {
            $pdf->text($x, $pdf->y + 8, $k, 'R', 8, SalesDocPdf::MUTED);
            $pdf->paragraph($v, $x + $labelW, $w - $labelW, 'R', 8.5, SalesDocPdf::INK, 1.35);
            $pdf->y += 2;
        }
        // The SHA-256 fingerprint gets the full width so the 64 hex characters stay on one line.
        $pdf->y = max($pdf->y, $leftEnd) + 6;
        $pdf->text($m, $pdf->y + 8, 'Document fingerprint (SHA-256):', 'R', 8, SalesDocPdf::MUTED);
        $hx = $m + $pdf->width('Document fingerprint (SHA-256):', 'R', 8) + 6;
        $hash = (string) ($doc['content_hash'] ?? '');
        $pdf->text($hx, $pdf->y + 8, $hash, 'R', $pdf->fitSize($hash, $m + $cw - $hx, 'R', 8, 5), SalesDocPdf::INK);
        $pdf->y += 14;
    }
}
