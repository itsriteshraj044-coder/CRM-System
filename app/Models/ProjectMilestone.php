<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\Model;

final class ProjectMilestone extends Model
{
    protected static string $table = 'project_milestones';
    protected static array $fillable = ['project_id', 'name', 'due_date', 'completed_at', 'sort_order'];
}
