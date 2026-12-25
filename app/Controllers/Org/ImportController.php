<?php
declare(strict_types=1);

namespace App\Controllers\Org;

use App\Controllers\Controller;
use App\Core\Auth;
use App\Core\DB;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Tenant;
use App\Services\Audit;
use App\Services\Billing\PlanLimits;
use App\Services\CustomFields;
use App\Services\LeadService;
use App\Services\TenantGuard;

/** CSV / Excel (.xlsx) import for leads (with mapping preview & dedupe) and CSV import for contacts. */
final class ImportController extends Controller
{
    private const MAX_ROWS = 10000;

    public const LEAD_FIELDS = [
        'first_name' => 'First name', 'last_name' => 'Last name', 'full_name' => 'Full name', 'email' => 'Email', 'phone' => 'Phone',
        'company_name' => 'Company', 'job_title' => 'Job title', 'address' => 'Address', 'city' => 'City', 'state' => 'State / region',
        'country' => 'Country', 'postal_code' => 'Postal code', 'value' => 'Lead value', 'source' => 'Source (name)', 'status' => 'Status (name)',
        'priority' => 'Priority (low/medium/high/urgent)', 'owner_email' => 'Owner email', 'description' => 'Description / notes',
        'utm_source' => 'UTM source', 'utm_medium' => 'UTM medium', 'utm_campaign' => 'UTM campaign',
    ];

    private const ALIASES = [
        'first_name' => ['first name', 'firstname', 'first', 'given name'], 'last_name' => ['last name', 'lastname', 'surname', 'family name'],
        'full_name' => ['name', 'full name', 'fullname', 'contact name', 'lead name'], 'email' => ['email', 'e-mail', 'email address', 'mail'],
        'phone' => ['phone', 'mobile', 'phone number', 'contact number', 'mobile number', 'telephone', 'whatsapp'],
        'company_name' => ['company', 'company name', 'organization', 'organisation', 'business'], 'job_title' => ['title', 'job title', 'designation', 'position'],
        'city' => ['city', 'town'], 'state' => ['state', 'region', 'province'], 'country' => ['country'], 'postal_code' => ['zip', 'zip code', 'postal code', 'postcode', 'pin', 'pincode'],
        'value' => ['value', 'amount', 'budget', 'deal value'], 'source' => ['source', 'lead source'], 'status' => ['status', 'lead status', 'stage'],
        'priority' => ['priority'], 'owner_email' => ['owner', 'owner email', 'assigned to', 'assignee'], 'description' => ['notes', 'note', 'description', 'comments', 'message'],
        'address' => ['address', 'street'],
    ];

    public function form(Request $request): Response
    {
        Auth::authorize('leads.import');
        $this->requireModule();
        return $this->view('org/import/form', [
            'title' => 'Import leads', 'xlsx' => self::xlsxSupported(),
            'statuses' => \App\Models\LeadStatus::options('name', 'sort_order'), 'sources' => \App\Models\LeadSource::options('name', 'sort_order'),
        ]);
    }

    public function template(Request $request): Response
    {
        Auth::authorize('leads.import');
        $this->requireModule();
        $headers = ['first_name', 'last_name', 'email', 'phone', 'company_name', 'city', 'country', 'source', 'status', 'priority', 'value', 'owner_email', 'description'];
        foreach (CustomFields::for('lead') as $f) {
            $headers[] = $f['field_key'];
        }
        $csv = implode(',', $headers) . "\n" . 'Jane,Doe,jane@example.com,+15550100,Acme Inc,Austin,USA,Website,New,high,5000,,Interested in demo' . "\n";
        return Response::download($csv, 'lead-import-template.csv', 'text/csv; charset=UTF-8');
    }

    /** Parse an uploaded file into [headers, rows]. */
    public static function parse(array $file): array
    {
        if (($file['error'] ?? 1) !== UPLOAD_ERR_OK || !is_file($file['tmp_name'])) {
            throw new HttpException(422, 'Upload failed. Please choose a CSV or Excel file.');
        }
        if ((int) $file['size'] > 20 * 1048576) {
            throw new HttpException(422, 'Import files must be smaller than 20 MB.');
        }
        $ext = strtolower(pathinfo((string) $file['name'], PATHINFO_EXTENSION));
        if ($ext === 'xlsx') {
            if (!self::xlsxSupported()) {
                throw new HttpException(422, 'Excel import needs the PHP zlib extension. Please save the sheet as CSV and upload again.');
            }
            $rows = self::readXlsx($file['tmp_name']);
        } elseif (in_array($ext, ['csv', 'txt'], true)) {
            $rows = self::readCsv($file['tmp_name']);
        } else {
            throw new HttpException(422, 'Unsupported file type. Upload a .csv or .xlsx file.');
        }
        $rows = array_values(array_filter($rows, fn ($r) => array_filter($r, fn ($c) => trim((string) $c) !== '')));
        if (count($rows) < 2) {
            throw new HttpException(422, 'The file needs a header row and at least one data row.');
        }
        $headers = array_map(fn ($h) => trim(preg_replace('/^\xEF\xBB\xBF/', '', (string) $h)), array_shift($rows));
        return [$headers, array_slice($rows, 0, self::MAX_ROWS)];
    }

    public static function readCsv(string $path): array
    {
        $fh = fopen($path, 'r');
        $first = (string) fgets($fh);
        $delims = [',' => substr_count($first, ','), ';' => substr_count($first, ';'), "\t" => substr_count($first, "\t")];
        arsort($delims);
        $d = (string) array_key_first($delims);
        rewind($fh);
        $rows = [];
        while (($r = fgetcsv($fh, 0, $d, '"', '')) !== false && count($rows) <= self::MAX_ROWS) {
            $rows[] = array_map(fn ($c) => mb_check_encoding((string) $c, 'UTF-8') ? (string) $c : mb_convert_encoding((string) $c, 'UTF-8', 'Windows-1252'), $r);
        }
        fclose($fh);
        return $rows;
    }

    /** .xlsx is read by the built-in Zip reader, which needs only zlib. */
    public static function xlsxSupported(): bool
    {
        return function_exists('gzinflate');
    }

    /** Minimal reader for the first worksheet of an .xlsx file (shared strings + inline strings + numbers). */
    public static function readXlsx(string $path): array
    {
        try {
            $parts = \App\Services\Zip::read($path);
        } catch (\RuntimeException $e) {
            throw new HttpException(422, 'Could not open the Excel file: ' . $e->getMessage());
        }
        $shared = [];
        if (($xml = $parts['xl/sharedStrings.xml'] ?? false) !== false) {
            $sx = simplexml_load_string($xml, \SimpleXMLElement::class, LIBXML_NONET);
            foreach ($sx->si as $si) {
                $t = '';
                if (isset($si->t)) {
                    $t = (string) $si->t;
                } else {
                    foreach ($si->r as $r) {
                        $t .= (string) $r->t;
                    }
                }
                $shared[] = $t;
            }
        }
        $sheet = $parts['xl/worksheets/sheet1.xml'] ?? false;
        if ($sheet === false) {
            // Workbooks whose first sheet is not named sheet1.xml: take the lowest-numbered worksheet.
            $names = array_values(array_filter(array_keys($parts), fn ($n) => preg_match('#^xl/worksheets/[^/]+\.xml$#', $n)));
            natsort($names);
            $sheet = $names ? $parts[reset($names)] : false;
        }
        if ($sheet === false) {
            throw new HttpException(422, 'The Excel file has no worksheet.');
        }
        $sx = simplexml_load_string($sheet, \SimpleXMLElement::class, LIBXML_NONET);
        $rows = [];
        foreach ($sx->sheetData->row as $row) {
            $out = [];
            foreach ($row->c as $c) {
                preg_match('/^([A-Z]+)/', (string) $c['r'], $m);
                $col = 0;
                foreach (str_split($m[1] ?? 'A') as $ch) {
                    $col = $col * 26 + (ord($ch) - 64);
                }
                $type = (string) $c['t'];
                $v = $type === 's' ? ($shared[(int) $c->v] ?? '') : ($type === 'inlineStr' ? (string) $c->is->t : (string) $c->v);
                $out[$col - 1] = $v;
            }
            if ($out) {
                $max = max(array_keys($out));
                $rows[] = array_map(fn ($i) => $out[$i] ?? '', range(0, $max));
            }
            if (count($rows) > self::MAX_ROWS) {
                break;
            }
        }
        return $rows;
    }

    public static function guessField(string $header, array $customKeys): string
    {
        $h = strtolower(trim(str_replace(['_', '-'], ' ', $header)));
        foreach (self::LEAD_FIELDS as $k => $l) {
            if ($h === str_replace('_', ' ', $k)) {
                return $k;
            }
        }
        foreach (self::ALIASES as $k => $aliases) {
            if (in_array($h, $aliases, true)) {
                return $k;
            }
        }
        foreach ($customKeys as $ck => $label) {
            if ($h === strtolower(str_replace('_', ' ', $ck)) || $h === strtolower($label)) {
                return 'custom.' . $ck;
            }
        }
        return '';
    }

    public function preview(Request $request): Response
    {
        Auth::authorize('leads.import');
        $this->requireModule();
        $file = $request->file('file');
        if (!$file) {
            return $this->redirect('/leads/import', 'Choose a file to import.', 'error');
        }
        [$headers, $rows] = self::parse($file);
        $token = bin2hex(random_bytes(16));
        $dir = BASE_PATH . '/storage/cache';
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        file_put_contents("$dir/import-$token.json", json_encode(['org' => Tenant::id(), 'user' => Auth::id(), 'headers' => $headers, 'rows' => $rows], JSON_UNESCAPED_UNICODE));
        $custom = [];
        foreach (CustomFields::for('lead') as $f) {
            $custom[$f['field_key']] = $f['label'];
        }
        $mapping = array_map(fn ($h) => self::guessField($h, $custom), $headers);
        return $this->view('org/import/preview', [
            'title' => 'Map columns', 'token' => $token, 'headers' => $headers, 'sample' => array_slice($rows, 0, 20), 'total' => count($rows),
            'mapping' => $mapping, 'fields' => self::LEAD_FIELDS, 'custom' => $custom,
            'statuses' => \App\Models\LeadStatus::options('name', 'sort_order'), 'sources' => \App\Models\LeadSource::options('name', 'sort_order'),
            'defaultSource' => LeadService::sourceIdBySlug('csv-import'), 'defaultStatus' => LeadService::defaultStatusId(),
            'remaining' => PlanLimits::limit('leads') === null ? null : max(0, PlanLimits::limit('leads') - PlanLimits::usage('leads')),
        ]);
    }

    public function import(Request $request): Response
    {
        Auth::authorize('leads.import');
        $this->requireModule();
        $token = preg_replace('/[^a-f0-9]/', '', $request->str('token'));
        $path = BASE_PATH . "/storage/cache/import-$token.json";
        $payload = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
        if (!$token || !$payload || (int) $payload['org'] !== Tenant::id() || (int) $payload['user'] !== Auth::id()) {
            return $this->redirect('/leads/import', 'The import session expired. Please upload the file again.', 'error');
        }
        $map = (array) $request->input('mapping', []);
        $customKeys = array_column(CustomFields::for('lead'), 'field_key');
        $allowed = array_merge(array_keys(self::LEAD_FIELDS), array_map(fn ($k) => 'custom.' . $k, $customKeys));
        $map = array_filter($map, fn ($f) => in_array($f, $allowed, true));
        if (!array_intersect($map, ['email', 'phone', 'full_name', 'first_name'])) {
            return $this->redirect('/leads/import', 'Map at least a name, email or phone column.', 'error');
        }
        $dedupe = in_array($request->str('dedupe'), ['skip', 'update', 'create'], true) ? $request->str('dedupe') : 'skip';
        $autoAssign = $request->bool('auto_assign') && Auth::can('leads.assign');
        $defSource = TenantGuard::id('lead_sources', $request->input('source_id'), 'source_id', 'Source') ?? LeadService::sourceIdBySlug('csv-import');
        $defStatus = TenantGuard::id('lead_statuses', $request->input('status_id'), 'status_id', 'Status');

        $org = Tenant::id();
        $sources = [];
        foreach (DB::select('SELECT id, name, slug FROM lead_sources WHERE organization_id = ?', [$org]) as $s) {
            $sources[mb_strtolower($s['name'])] = (int) $s['id'];
            $sources[$s['slug']] = (int) $s['id'];
        }
        $statuses = [];
        foreach (DB::select('SELECT id, name, slug FROM lead_statuses WHERE organization_id = ?', [$org]) as $s) {
            $statuses[mb_strtolower($s['name'])] = (int) $s['id'];
            $statuses[$s['slug']] = (int) $s['id'];
        }
        $owners = [];
        foreach (DB::select("SELECT id, email FROM users WHERE organization_id = ? AND status = 'active' AND deleted_at IS NULL", [$org]) as $u) {
            $owners[mb_strtolower($u['email'])] = (int) $u['id'];
        }

        $stats = ['created' => 0, 'updated' => 0, 'skipped' => 0, 'failed' => 0, 'limit' => 0];
        $errors = [];
        foreach ($payload['rows'] as $n => $row) {
            $d = [];
            $custom = [];
            foreach ($map as $col => $field) {
                $v = trim((string) ($row[(int) $col] ?? ''));
                if ($v === '') {
                    continue;
                }
                if (str_starts_with($field, 'custom.')) {
                    $custom[substr($field, 7)] = $v;
                } else {
                    $d[$field] = $v;
                }
            }
            if (empty($d['email']) && empty($d['phone']) && empty($d['full_name']) && empty($d['first_name'])) {
                $stats['skipped']++;
                continue;
            }
            if (!empty($d['email']) && !filter_var($d['email'], FILTER_VALIDATE_EMAIL)) {
                $errors[] = 'Row ' . ($n + 2) . ': invalid email "' . $d['email'] . '"';
                unset($d['email']);
            }
            $lead = array_intersect_key($d, array_flip(['first_name', 'last_name', 'full_name', 'email', 'phone', 'company_name', 'job_title', 'address', 'city', 'state', 'country', 'postal_code', 'description', 'utm_source', 'utm_medium', 'utm_campaign']));
            foreach ($lead as $k => $v) {
                $lead[$k] = mb_substr($v, 0, $k === 'description' ? 5000 : 190);
            }
            if (isset($d['value'])) {
                $lead['value'] = is_numeric(str_replace([',', ' '], '', $d['value'])) ? (float) str_replace([',', ' '], '', $d['value']) : null;
            }
            $lead['source_id'] = isset($d['source']) ? ($sources[mb_strtolower($d['source'])] ?? $sources[slugify($d['source'])] ?? $defSource) : $defSource;
            if (isset($d['status'])) {
                $lead['status_id'] = $statuses[mb_strtolower($d['status'])] ?? $statuses[slugify($d['status'])] ?? $defStatus;
            } elseif ($defStatus) {
                $lead['status_id'] = $defStatus;
            }
            if (isset($d['priority']) && in_array(strtolower($d['priority']), ['low', 'medium', 'high', 'urgent'], true)) {
                $lead['priority'] = strtolower($d['priority']);
            }
            if (isset($d['owner_email']) && isset($owners[mb_strtolower($d['owner_email'])]) && Auth::can('leads.assign')) {
                $lead['owner_id'] = $owners[mb_strtolower($d['owner_email'])];
            }
            if ($custom) {
                $lead['custom'] = $custom;
            }
            try {
                $dups = $dedupe === 'create' ? [] : LeadService::findDuplicates($lead['email'] ?? null, $lead['phone'] ?? null);
                if ($dups) {
                    if ($dedupe === 'skip') {
                        $stats['skipped']++;
                        continue;
                    }
                    $existing = \App\Models\Lead::find((int) $dups[0]['id']);
                    // updating existing leads is an edit: it needs leads.edit on top of leads.import
                    if ($existing && Auth::can('leads.edit') && Auth::canSeeOwner($existing['owner_id'] !== null ? (int) $existing['owner_id'] : null)) {
                        if (isset($lead['custom'])) {
                            $lead['custom'] = array_merge($existing['custom'] ?: [], $lead['custom']);
                        }
                        unset($lead['source_id']);
                        LeadService::update((int) $existing['id'], array_filter($lead, fn ($v) => $v !== null && $v !== ''));
                        $stats['updated']++;
                    } else {
                        $stats['skipped']++;
                    }
                    continue;
                }
                if (!PlanLimits::canAdd('leads')) {
                    $stats['limit']++;
                    continue;
                }
                if (empty($lead['owner_id']) && !$autoAssign && !Auth::can('leads.assign')) {
                    $lead['owner_id'] = Auth::id();
                }
                LeadService::create($lead, ['channel' => 'import', 'notify' => false, 'auto_assign' => $autoAssign]);
                $stats['created']++;
            } catch (\Throwable $e) {
                $stats['failed']++;
                if (count($errors) < 20) {
                    $errors[] = 'Row ' . ($n + 2) . ': ' . $e->getMessage();
                }
            }
        }
        @unlink($path);
        Audit::log('lead.imported', 'lead', null, "Import: {$stats['created']} created, {$stats['updated']} updated, {$stats['skipped']} skipped, {$stats['failed']} failed", $stats);
        $msg = "Import finished: {$stats['created']} created, {$stats['updated']} updated, {$stats['skipped']} skipped" . ($stats['failed'] ? ", {$stats['failed']} failed" : '')
            . ($stats['limit'] ? ", {$stats['limit']} not imported (plan lead limit reached)" : '') . '.';
        if ($errors) {
            $msg .= ' ' . implode(' | ', array_slice($errors, 0, 5));
        }
        return $this->redirect('/leads', $msg, $stats['failed'] || $stats['limit'] ? 'warning' : 'success');
    }

    public function importContacts(Request $request): Response
    {
        Auth::authorize('contacts.import');
        $this->requireModule();
        $file = $request->file('file');
        if (!$file) {
            return $this->redirect('/contacts', 'Choose a CSV file.', 'error');
        }
        [$headers, $rows] = self::parse($file);
        $cols = [];
        $alias = ['first_name' => ['first name', 'firstname', 'first'], 'last_name' => ['last name', 'lastname', 'surname'], 'full_name' => ['name', 'full name'],
            'email' => ['email', 'e-mail'], 'phone' => ['phone', 'telephone'], 'mobile' => ['mobile', 'whatsapp', 'cell'], 'job_title' => ['job title', 'title', 'designation'],
            'company' => ['company', 'company name', 'organization'], 'category' => ['category', 'type'], 'city' => ['city'], 'state' => ['state', 'region'],
            'country' => ['country'], 'postal_code' => ['postal code', 'zip', 'postcode']];
        foreach ($headers as $i => $h) {
            $hn = strtolower(trim(str_replace(['_', '-'], ' ', $h)));
            foreach ($alias as $k => $names) {
                if ($hn === str_replace('_', ' ', $k) || in_array($hn, $names, true)) {
                    $cols[$k] = $i;
                }
            }
        }
        if (!isset($cols['first_name']) && !isset($cols['full_name']) && !isset($cols['email'])) {
            return $this->redirect('/contacts', 'The CSV needs a first_name, name or email column.', 'error');
        }
        $created = $skipped = 0;
        foreach ($rows as $row) {
            $g = fn (string $k) => isset($cols[$k]) ? mb_substr(trim((string) ($row[$cols[$k]] ?? '')), 0, 190) : '';
            $email = mb_strtolower($g('email'));
            if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $email = '';
            }
            $first = $g('first_name');
            $last = $g('last_name');
            if ($first === '' && $g('full_name') !== '') {
                [$first, $last] = array_pad(explode(' ', $g('full_name'), 2), 2, '');
            }
            if ($first === '' && $email === '') {
                $skipped++;
                continue;
            }
            if ($email !== '' && DB::value('SELECT id FROM contacts WHERE organization_id = ? AND email = ? AND deleted_at IS NULL', [Tenant::id(), $email])) {
                $skipped++;
                continue;
            }
            $companyId = null;
            if ($g('company') !== '') {
                $companyId = DB::value('SELECT id FROM companies WHERE organization_id = ? AND name = ? AND deleted_at IS NULL', [Tenant::id(), $g('company')]);
                if ($companyId) {
                    $companyId = (int) $companyId;
                } elseif (Auth::can('companies.create')) {
                    $companyId = \App\Models\Company::create(['name' => $g('company'), 'owner_id' => Auth::id(), 'created_by' => Auth::id()]);
                } else {
                    $companyId = null; // no right to create companies: import the contact without one
                }
            }
            $id = \App\Models\Contact::create([
                'first_name' => $first ?: $email, 'last_name' => $last ?: null, 'email' => $email ?: null, 'phone' => LeadService::normalizePhone($g('phone')),
                'mobile' => LeadService::normalizePhone($g('mobile')), 'job_title' => $g('job_title') ?: null, 'company_id' => $companyId, 'category' => $g('category') ?: null,
                'city' => $g('city') ?: null, 'state' => $g('state') ?: null, 'country' => $g('country') ?: null, 'postal_code' => $g('postal_code') ?: null,
                'owner_id' => Auth::id(), 'created_by' => Auth::id(), 'custom' => [],
            ]);
            \App\Services\Activity::log('contact', $id, 'created', 'Contact imported');
            $created++;
        }
        Audit::log('contact.imported', 'contact', null, "$created contacts imported, $skipped skipped");
        return $this->redirect('/contacts', "Imported $created contact(s); $skipped skipped (duplicates or missing name/email).");
    }

    /** Import is a plan feature (module "import_export"), like export. */
    private function requireModule(): void
    {
        if (!\App\Core\Modules::enabled('import_export')) {
            throw new \App\Core\HttpException(403, 'Import / export is not included in your plan. Contact your administrator to upgrade.');
        }
    }
}
