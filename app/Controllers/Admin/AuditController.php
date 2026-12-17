<?php
declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\DB;
use App\Core\Request;
use App\Core\Response;

/** Platform-wide audit trail. */
final class AuditController extends AdminController
{
    public function index(Request $request): Response
    {
        $q = DB::table('audit_logs', 'a')->select('a.*', 'o.name AS org_name')->join('LEFT JOIN organizations o ON o.id = a.organization_id');
        if ($request->int('org')) {
            $q->where('a.organization_id', $request->int('org'));
        } elseif ($request->str('scope') === 'platform') {
            $q->whereNull('a.organization_id');
        }
        if (in_array($request->str('actor'), ['super_admin', 'user', 'system', 'api'], true)) {
            $q->where('a.actor_type', $request->str('actor'));
        }
        if ($request->str('action') !== '') {
            $q->where('a.action', 'LIKE', addcslashes($request->str('action'), '%_\\') . '%');
        }
        if ($from = strtotime($request->str('from'))) {
            $q->where('a.created_at', '>=', gmdate('Y-m-d 00:00:00', $from));
        }
        if ($to = strtotime($request->str('to'))) {
            $q->where('a.created_at', '<=', gmdate('Y-m-d 23:59:59', $to));
        }
        $q->search(['a.description', 'a.actor_name', 'a.ip'], $request->str('q'))->orderBy('a.id', 'DESC');
        return $this->view('admin/audit/index', [
            'title' => 'Audit log', 'p' => $q->paginate($request->int('page', 1), 50),
            'orgs' => DB::select('SELECT id, name FROM organizations ORDER BY name'),
            'actions' => DB::column('SELECT DISTINCT SUBSTRING_INDEX(action, ".", 1) FROM audit_logs ORDER BY 1'),
            'filters' => $request->only(['org', 'scope', 'actor', 'action', 'from', 'to', 'q']),
        ]);
    }
}
