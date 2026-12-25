<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\Model;

/** Monthly target of one employee for one metric (see App\Services\SalesTargets). */
final class SalesTarget extends Model
{
    protected static string $table = 'sales_targets';
    protected static array $fillable = ['user_id', 'period_month', 'metric', 'target_value', 'created_by'];
}
