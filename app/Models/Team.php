<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\Model;

final class Team extends Model
{
    protected static string $table = 'teams';
    protected static bool $softDeletes = false;
    protected static array $json = [];
}
