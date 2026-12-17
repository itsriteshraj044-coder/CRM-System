<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\Model;

final class Notification extends Model
{
    protected static string $table = 'notifications';
    protected static bool $softDeletes = false;
    protected static array $json = [];
}
