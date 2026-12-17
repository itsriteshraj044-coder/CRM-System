<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\Model;

final class Integration extends Model
{
    protected static string $table = 'integrations';
    protected static bool $softDeletes = false;
    protected static array $json = [];
}
