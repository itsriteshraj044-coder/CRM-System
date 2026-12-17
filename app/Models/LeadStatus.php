<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\Model;

final class LeadStatus extends Model
{
    protected static string $table = 'lead_statuses';
    protected static bool $softDeletes = false;
    protected static array $json = [];
}
