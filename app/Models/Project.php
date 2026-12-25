<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\Model;

/** Delivery project (feature "projects"); see App\Services\Projects for visibility and statistics. */
final class Project extends Model
{
    protected static string $table = 'projects';
    protected static bool $softDeletes = true;
    protected static array $fillable = [
        'code', 'name', 'customer_id', 'contact_id', 'company_id', 'deal_id', 'owner_id', 'status', 'priority',
        'start_date', 'due_date', 'completed_at', 'budget', 'currency', 'description', 'created_by',
    ];
}
