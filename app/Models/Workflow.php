<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\Model;

final class Workflow extends Model
{
    protected static string $table = 'automation_workflows';
    protected static bool $softDeletes = false;
    protected static array $json = ['trigger_config', 'conditions', 'actions'];
}
