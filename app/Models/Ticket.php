<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\Model;

final class Ticket extends Model
{
    protected static string $table = 'tickets';
    protected static bool $softDeletes = true;
    protected static array $json = [];
}
