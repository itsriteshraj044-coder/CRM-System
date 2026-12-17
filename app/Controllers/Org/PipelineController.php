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
use App\Core\Validator;
use App\Services\Audit;
use App\Services\Billing\PlanLimits;

/** Manage sales pipelines and their stages. */
final class PipelineController extends Controller
{
    private function pipeline(int $id): array
    {
        $p = \App\Models\Pipeline::find($id);
        if (!$p) {
            throw new HttpException(404, 'Pipeline not found.');
        }
        return $p;
    }

    public function index(Request $request): Response
    {
        Auth::authorize('pipelines.manage');
        $org = Tenant::id();
        $pipelines = DB::select('SELECT p.*, (SELECT COUNT(*) FROM deals d WHERE d.pipeline_id = p.id AND d.deleted_at IS NULL) AS deals_count FROM pipelines p WHERE p.organization_id = ? ORDER BY p.sort_order, p.id', [$org]);
        $stages = [];
        foreach (DB::select('SELECT s.*, (SELECT COUNT(*) FROM deals d WHERE d.stage_id = s.id AND d.deleted_at IS NULL) AS deals_count FROM pipeline_stages s WHERE s.organization_id = ? ORDER BY s.sort_order, s.id', [$org]) as $s) {
            $stages[$s['pipeline_id']][] = $s;
        }
        $limit = PlanLimits::limit('pipelines');
        return $this->view('org/pipelines/index', ['title' => 'Pipelines', 'pipelines' => $pipelines, 'stages' => $stages, 'limit' => $limit]);
    }

    public function store(Request $request): Response
    {
        Auth::authorize('pipelines.manage');
        $data = Validator::validate($request->all(), ['name' => 'required|max:120']);
        PlanLimits::ensure('pipelines');
        $isFirst = !DB::value('SELECT COUNT(*) FROM pipelines WHERE organization_id = ?', [Tenant::id()]);
        $id = \App\Models\Pipeline::create(['name' => $data['name'], 'is_default' => $isFirst ? 1 : 0, 'sort_order' => (int) DB::value('SELECT COALESCE(MAX(sort_order),0)+1 FROM pipelines WHERE organization_id = ?', [Tenant::id()])]);
        $defaults = [['New', 10, '#3b82f6'], ['Qualified', 30, '#8b5cf6'], ['Proposal', 60, '#6366f1'], ['Negotiation', 80, '#f59e0b'], ['Won', 100, '#10b981', 'won'], ['Lost', 0, '#ef4444', 'lost']];
        foreach ($defaults as $i => $s) {
            \App\Models\PipelineStage::create(['pipeline_id' => $id, 'name' => $s[0], 'probability' => $s[1], 'color' => $s[2], 'sort_order' => $i, 'is_won' => ($s[3] ?? '') === 'won' ? 1 : 0, 'is_lost' => ($s[3] ?? '') === 'lost' ? 1 : 0]);
        }
        Audit::log('pipeline.created', 'pipeline', $id, $data['name']);
        return $this->redirect('/pipelines#pipeline-' . $id, 'Pipeline created with default stages — customise them below.');
    }

    public function update(Request $request, int $id): Response
    {
        Auth::authorize('pipelines.manage');
        $this->pipeline($id);
        $data = Validator::validate($request->all(), ['name' => 'required|max:120', 'is_default' => 'nullable|boolean']);
        DB::transaction(function () use ($id, $data) {
            if (!empty($data['is_default'])) {
                DB::update('pipelines', ['is_default' => 0], ['organization_id' => Tenant::id()]);
            }
            \App\Models\Pipeline::update($id, ['name' => $data['name']] + (!empty($data['is_default']) ? ['is_default' => 1] : []));
        });
        return $this->redirect('/pipelines', 'Pipeline saved.');
    }

    public function destroy(Request $request, int $id): Response
    {
        Auth::authorize('pipelines.manage');
        $p = $this->pipeline($id);
        if (DB::value('SELECT COUNT(*) FROM deals WHERE organization_id = ? AND pipeline_id = ? AND deleted_at IS NULL', [Tenant::id(), $id]) > 0) {
            return $this->redirect('/pipelines', 'This pipeline still has deals. Move or delete them first.', 'error');
        }
        DB::transaction(function () use ($id, $p) {
            // soft-deleted deals keep FK references; remove them with the pipeline
            DB::delete('deals', ['organization_id' => Tenant::id(), 'pipeline_id' => $id]);
            \App\Models\Pipeline::delete($id);
            if ($p['is_default']) {
                $next = DB::value('SELECT id FROM pipelines WHERE organization_id = ? ORDER BY sort_order, id LIMIT 1', [Tenant::id()]);
                if ($next) {
                    DB::update('pipelines', ['is_default' => 1], ['id' => $next, 'organization_id' => Tenant::id()]);
                }
            }
        });
        Audit::log('pipeline.deleted', 'pipeline', $id, $p['name']);
        return $this->redirect('/pipelines', 'Pipeline deleted.');
    }

    /**
     * stages[n][id|name|probability|color|flag|delete], move_to[stageId] = target stage for deals of deleted stages.
     * Array order = stage order.
     */
    public function saveStages(Request $request, int $id): Response
    {
        Auth::authorize('pipelines.manage');
        $this->pipeline($id);
        $rows = (array) $request->input('stages', []);
        $moveTo = (array) $request->input('move_to', []);
        $existing = [];
        foreach (DB::select('SELECT * FROM pipeline_stages WHERE organization_id = ? AND pipeline_id = ?', [Tenant::id(), $id]) as $s) {
            $existing[(int) $s['id']] = $s;
        }
        $errors = [];
        $keep = [];
        foreach ($rows as $i => $r) {
            if (!is_array($r)) {
                continue;
            }
            $sid = (int) ($r['id'] ?? 0);
            if ($sid && !isset($existing[$sid])) {
                throw new HttpException(422, 'Invalid stage.');
            }
            if (!empty($r['delete'])) {
                continue;
            }
            $name = trim((string) ($r['name'] ?? ''));
            if ($name === '') {
                if (!$sid) {
                    continue; // blank new row
                }
                $errors["stages.$i.name"] = 'Stage names cannot be empty.';
            }
            $keep[] = $r + ['_id' => $sid];
        }
        if ($errors) {
            throw new \App\Core\ValidationException($errors);
        }
        if (!$keep) {
            return $this->redirect('/pipelines', 'A pipeline needs at least one stage.', 'error');
        }
        $keptIds = array_filter(array_column($keep, '_id'));
        DB::transaction(function () use ($keep, $existing, $keptIds, $moveTo, $id) {
            $pos = 0;
            $newIds = [];
            foreach ($keep as $r) {
                $flag = $r['flag'] ?? '';
                $color = preg_match('/^#[0-9a-fA-F]{6}$/', (string) ($r['color'] ?? '')) ? $r['color'] : '#6366f1';
                $row = [
                    'name' => mb_substr(trim((string) $r['name']), 0, 120), 'probability' => max(0, min(100, (int) ($r['probability'] ?? 0))),
                    'color' => $color, 'sort_order' => $pos++, 'is_won' => $flag === 'won' ? 1 : 0, 'is_lost' => $flag === 'lost' ? 1 : 0,
                ];
                if ($r['_id']) {
                    \App\Models\PipelineStage::update((int) $r['_id'], $row);
                    $newIds[] = (int) $r['_id'];
                } else {
                    $newIds[] = \App\Models\PipelineStage::create($row + ['pipeline_id' => $id]);
                }
            }
            foreach (array_diff(array_keys($existing), $keptIds) as $deleted) {
                $count = (int) DB::value('SELECT COUNT(*) FROM deals WHERE organization_id = ? AND stage_id = ?', [Tenant::id(), $deleted]);
                if ($count) {
                    $target = (int) ($moveTo[$deleted] ?? 0);
                    if (!in_array($target, $newIds, true)) {
                        throw new \App\Core\ValidationException(['stages' => 'Stage "' . $existing[$deleted]['name'] . '" has ' . $count . ' deal(s). Choose a stage to move them to.']);
                    }
                    $t = DB::first('SELECT * FROM pipeline_stages WHERE id = ?', [$target]);
                    DB::query('UPDATE deals SET stage_id = ?, probability = ?, updated_at = ? WHERE organization_id = ? AND stage_id = ?', [$target, $t['probability'], DB::now(), Tenant::id(), $deleted]);
                }
                \App\Models\PipelineStage::delete($deleted);
            }
        });
        Audit::log('pipeline.stages_saved', 'pipeline', $id, count($keep) . ' stages');
        return $this->redirect('/pipelines#pipeline-' . $id, 'Stages saved.');
    }
}
