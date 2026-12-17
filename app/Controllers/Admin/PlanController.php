<?php
declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\Config;
use App\Core\DB;
use App\Core\HttpException;
use App\Core\Modules;
use App\Core\Request;
use App\Core\Response;
use App\Core\ValidationException;
use App\Services\Audit;

/** Subscription plans: pricing, trial, limits and included modules. */
final class PlanController extends AdminController
{
    public const LIMITS = [
        'max_users' => 'Users', 'max_leads' => 'Leads', 'max_storage_mb' => 'Storage (MB)', 'max_meta_pages' => 'Facebook pages',
        'max_workflows' => 'Automation workflows', 'max_pipelines' => 'Pipelines',
    ];

    public function index(Request $request): Response
    {
        $plans = DB::select('SELECT p.*, (SELECT COUNT(*) FROM organizations o WHERE o.plan_id = p.id AND o.deleted_at IS NULL) AS orgs_count FROM plans p ORDER BY p.sort_order, p.id');
        return $this->view('admin/plans/index', ['title' => 'Plans', 'plans' => $plans, 'features' => Config::get('modules.features')]);
    }

    public function create(Request $request): Response
    {
        return $this->view('admin/plans/form', ['title' => 'New plan', 'plan' => ['modules' => '[]'] , 'features' => Config::get('modules.features')]);
    }

    public function edit(Request $request, int $id): Response
    {
        return $this->view('admin/plans/form', ['title' => 'Edit plan', 'plan' => $this->find($id), 'features' => Config::get('modules.features')]);
    }

    private function find(int $id): array
    {
        return DB::first('SELECT * FROM plans WHERE id = ?', [$id]) ?? throw new HttpException(404, 'Plan not found.');
    }

    private function data(Request $request, ?int $id = null): array
    {
        $rules = [
            'name' => 'required|max:120', 'slug' => 'required|slug|max:120', 'description' => 'nullable|max:500',
            'price_monthly' => 'required|numeric|minval:0', 'price_yearly' => 'required|numeric|minval:0', 'currency' => 'required|regex:/^[A-Z]{3}$/',
            'trial_days' => 'required|integer|minval:0|maxval:365', 'sort_order' => 'nullable|integer', 'is_active' => 'boolean', 'is_public' => 'boolean',
        ];
        foreach (array_keys(self::LIMITS) as $k) {
            $rules[$k] = 'nullable|integer|minval:0';
        }
        $data = $this->validate($request, $rules, ['currency' => 'Currency (3-letter code)']);
        if (DB::value('SELECT id FROM plans WHERE slug = ? AND id <> ?', [$data['slug'], $id ?? 0])) {
            throw new ValidationException(['slug' => 'This slug is already used by another plan.'], $request->all());
        }
        foreach (array_keys(self::LIMITS) as $k) {
            $data[$k] = isset($data[$k]) && $data[$k] !== null ? (int) $data[$k] : null;
        }
        $mods = array_keys((array) $request->input('modules', []));
        $features = Config::get('modules.features');
        $core = array_keys(array_filter($features, fn ($f) => $f[2]));
        $data['modules'] = array_values(array_unique(array_merge($core, array_intersect($mods, array_keys($features)))));
        $data['features'] = array_values(array_filter(array_map('trim', preg_split('/\r?\n/', (string) $request->input('features_text', ''))), 'strlen'));
        $data['sort_order'] = (int) ($data['sort_order'] ?? 0);
        $data['updated_at'] = DB::now();
        return $data;
    }

    public function store(Request $request): Response
    {
        $data = $this->data($request);
        $data['created_at'] = DB::now();
        $id = DB::insert('plans', $data);
        Audit::log('plan.created', 'plan', $id, 'Created plan ' . $data['name']);
        return $this->redirect('/admin/plans', 'Plan created.');
    }

    public function update(Request $request, int $id): Response
    {
        $before = $this->find($id);
        $data = $this->data($request, $id);
        DB::update('plans', $data, ['id' => $id]);
        Modules::flush();
        Audit::log('plan.updated', 'plan', $id, 'Updated plan ' . $data['name'], Audit::diff($before, array_map(fn ($v) => is_array($v) ? json_encode($v) : $v, $data)));
        return $this->redirect('/admin/plans', 'Plan updated. Changes apply to every organization on this plan.');
    }

    public function destroy(Request $request, int $id): Response
    {
        $plan = $this->find($id);
        $inUse = (int) DB::value('SELECT COUNT(*) FROM organizations WHERE plan_id = ? AND deleted_at IS NULL', [$id]);
        if ($inUse) {
            return $this->redirect('/admin/plans', "This plan is used by $inUse organization(s). Move them to another plan or deactivate the plan instead.", 'error');
        }
        DB::delete('plans', ['id' => $id]);
        Audit::log('plan.deleted', 'plan', $id, 'Deleted plan ' . $plan['name']);
        return $this->redirect('/admin/plans', 'Plan deleted.');
    }
}
