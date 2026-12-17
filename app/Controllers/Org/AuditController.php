<?php
declare(strict_types=1);

namespace App\Controllers\Org;

use App\Controllers\Controller;
use App\Core\Auth;
use App\Core\DB;
use App\Core\Request;
use App\Core\Response;
use App\Core\Tenant;

final class AuditController extends Controller
{
    public function index(Request $request): Response
    {
        Auth::authorize('audit.view');
        $q = DB::table('audit_logs')->where('organization_id', Tenant::id());
        if ($request->str('actor')) {
            $q->search(['actor_name'], $request->str('actor'));
        }
        if ($request->str('action')) {
            $q->where('action', 'LIKE', addcslashes($request->str('action'), '%_\\') . '%');
        }
        if ($request->str('entity')) {
            $q->where('entity_type', $request->str('entity'));
        }
        $tz = new \DateTimeZone(org_tz());
        foreach (['from' => '00:00:00', 'to' => '23:59:59'] as $k => $time) {
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $request->str($k))) {
                $d = new \DateTime($request->str($k) . ' ' . $time, $tz);
                $d->setTimezone(new \DateTimeZone('UTC'));
                $q->where('created_at', $k === 'from' ? '>=' : '<=', $d->format('Y-m-d H:i:s'));
            }
        }
        $p = $q->orderBy('id', 'DESC')->paginate($request->int('page', 1), 50);
        $entities = DB::column('SELECT DISTINCT entity_type FROM audit_logs WHERE organization_id = ? AND entity_type IS NOT NULL ORDER BY entity_type', [Tenant::id()]);
        return $this->view('org/audit/index', ['title' => 'Audit log', 'p' => $p, 'entities' => $entities, 'filters' => $request->query]);
    }
}
