<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\Model;

final class Role extends Model
{
    protected static string $table = 'roles';
    protected static bool $softDeletes = false;
    protected static array $json = [];
}
