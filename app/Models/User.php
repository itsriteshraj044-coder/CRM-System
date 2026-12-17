<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\Model;

final class User extends Model
{
    protected static string $table = 'users';
    protected static bool $softDeletes = true;
    protected static array $json = ['preferences'];
}
