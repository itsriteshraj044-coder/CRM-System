<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\Model;

/** A task on a project board (separate from the CRM follow-up tasks in `tasks`). */
final class ProjectTask extends Model
{
    protected static string $table = 'project_tasks';
    protected static array $fillable = [
        'project_id', 'milestone_id', 'title', 'description', 'assigned_to', 'status', 'priority', 'due_date',
        'estimate_hours', 'completed_at', 'sort_order', 'created_by',
    ];
}
