<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Response;

/**
 * CSV and Excel export. Excel files are real Office Open XML workbooks (.xlsx), zipped by the built-in
 * App\Services\Zip so no PHP zip extension is needed (shared-hosting friendly).
 * Cells (headers included) whose first non-blank character is = + - @, or that start with a control character,
 * are prefixed with ' to prevent CSV/formula injection.
 */
final class Exporter
{
    /** @param array $headers  column key => heading;  $rows list of assoc arrays */
    public static function download(string $format, string $basename, array $headers, iterable $rows): Response
    {
        // "xls"/"excel" are accepted for old bookmarked links and produce the modern format.
        $format = in_array($format, ['xlsx', 'xls', 'excel'], true) ? 'xlsx' : 'csv';
        $name = $basename . '-' . gmdate('Ymd-His') . '.' . $format;
        $content = $format === 'xlsx' ? self::xlsx($headers, $rows, $basename) : self::csv($headers, $rows);
        return Response::download($content, $name, $format === 'xlsx' ? 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' : 'text/csv; charset=UTF-8');
    }

    /** Single-sheet .xlsx with a bold, frozen header row. Strings are written inline (no shared-strings table). */
    public static function xlsx(array $headers, iterable $rows, string $sheet = 'Export'): string
    {
        $x = fn ($v) => htmlspecialchars(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', (string) $v), ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $col = function (int $i): string {
            $s = '';
            for ($i++; $i > 0; $i = intdiv($i - 1, 26)) {
                $s = chr(65 + ($i - 1) % 26) . $s;
            }
            return $s;
        };
        $cell = function (string $ref, mixed $v, bool $header = false) use ($x): string {
            $isNum = !$header && (is_int($v) || is_float($v) || (is_string($v) && preg_match('/^-?\d{1,15}(\.\d+)?$/', $v) && !preg_match('/^-?0\d/', $v)));
            if ($isNum) {
                return '<c r="' . $ref . '"><v>' . $x($v) . '</v></c>';
            }
            return '<c r="' . $ref . '" t="inlineStr"' . ($header ? ' s="1"' : '') . '><is><t xml:space="preserve">' . $x(self::safe($v)) . '</t></is></c>';
        };
        $keys = array_keys($headers);
        $data = '<row r="1">';
        foreach (array_values($headers) as $i => $h) {
            $data .= $cell($col($i) . '1', $h, true);
        }
        $data .= '</row>';
        $r = 1;
        foreach ($rows as $row) {
            $r++;
            $data .= '<row r="' . $r . '">';
            foreach ($keys as $i => $k) {
                $v = $row[$k] ?? '';
                if ($v !== '' && $v !== null) {
                    $data .= $cell($col($i) . $r, is_array($v) ? implode(', ', $v) : $v);
                }
            }
            $data .= '</row>';
        }
        $name = $x(mb_substr(trim((string) preg_replace('/[\\\\\/?*\[\]:]/', '', $sheet)) ?: 'Export', 0, 31));
        $ns = 'http://schemas.openxmlformats.org';
        return Zip::build([
            '[Content_Types].xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="' . $ns . '/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/></Types>',
            '_rels/.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="' . $ns . '/package/2006/relationships"><Relationship Id="rId1" Type="' . $ns . '/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>',
            'xl/workbook.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="' . $ns . '/spreadsheetml/2006/main" xmlns:r="' . $ns . '/officeDocument/2006/relationships"><sheets><sheet name="' . $name . '" sheetId="1" r:id="rId1"/></sheets></workbook>',
            'xl/_rels/workbook.xml.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="' . $ns . '/package/2006/relationships"><Relationship Id="rId1" Type="' . $ns . '/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/><Relationship Id="rId2" Type="' . $ns . '/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>',
            'xl/styles.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><styleSheet xmlns="' . $ns . '/spreadsheetml/2006/main"><fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts><fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FFEEF0F5"/></patternFill></fill></fills><borders count="1"><border/></borders><cellStyleXfs count="1"><xf/></cellStyleXfs><cellXfs count="2"><xf/><xf fontId="1" fillId="2" applyFont="1" applyFill="1"/></cellXfs></styleSheet>',
            'xl/worksheets/sheet1.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet xmlns="' . $ns . '/spreadsheetml/2006/main"><sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews><sheetData>' . $data . '</sheetData></worksheet>',
        ]);
    }

    public static function csv(array $headers, iterable $rows): string
    {
        $fh = fopen('php://temp', 'r+');
        fwrite($fh, "\xEF\xBB\xBF"); // UTF-8 BOM for Excel
        // Headers can contain user text (custom field labels), so they are sanitised like any other cell.
        fputcsv($fh, array_map([self::class, 'safe'], array_values($headers)), ',', '"', '');
        foreach ($rows as $row) {
            $line = [];
            foreach (array_keys($headers) as $k) {
                $line[] = self::safe($row[$k] ?? '');
            }
            fputcsv($fh, $line, ',', '"', '');
        }
        rewind($fh);
        $out = (string) stream_get_contents($fh);
        fclose($fh);
        return $out;
    }

    /**
     * Neutralise spreadsheet formulas: a cell whose first non-whitespace/control character is = + - @ (or that
     * starts with a tab / CR / LF / other control character) is prefixed with an apostrophe. Plain numbers such as
     * "-5" or "+15551234567" stay untouched.
     */
    public static function safe(mixed $v): string
    {
        $s = is_array($v) ? implode(', ', $v) : (string) $v;
        if ($s === '' || is_numeric($s)) {
            return $s;
        }
        $hit = preg_match('/^[\x00-\x20\x7F\x{00A0}\x{3000}]*[=+\-@]|^[\x00-\x1F\x7F]/u', $s);
        if ($hit === false) { // not valid UTF-8: byte-wise check
            $hit = preg_match('/^[\x00-\x20\x7F]*[=+\-@]|^[\x00-\x1F\x7F]/', $s);
        }
        return $hit ? "'" . $s : $s;
    }
}
