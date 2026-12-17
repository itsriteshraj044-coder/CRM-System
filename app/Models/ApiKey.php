<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\Model;

final class ApiKey extends Model
{
    protected static string $table = 'api_keys';
    protected static bool $softDeletes = false;
    protected static array $json = [];
}
