<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\Model;

final class Task extends Model
{
    protected static string $table = 'tasks';
    protected static bool $softDeletes = false;
    protected static array $json = [];
}
