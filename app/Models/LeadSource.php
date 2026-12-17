<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\Model;

final class LeadSource extends Model
{
    protected static string $table = 'lead_sources';
    protected static bool $softDeletes = false;
    protected static array $json = [];
}
