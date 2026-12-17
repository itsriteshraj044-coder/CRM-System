<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\Model;

final class Note extends Model
{
    protected static string $table = 'notes';
    protected static bool $softDeletes = false;
    protected static array $json = [];
}
