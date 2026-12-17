<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\Model;

final class AssignmentRule extends Model
{
    protected static string $table = 'lead_assignment_rules';
    protected static bool $softDeletes = false;
    protected static array $json = ['conditions', 'user_ids'];
}
