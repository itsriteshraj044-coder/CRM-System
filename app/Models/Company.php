<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\Model;

final class Company extends Model
{
    protected static string $table = 'companies';
    protected static bool $softDeletes = true;
    protected static array $json = ['custom'];
}
