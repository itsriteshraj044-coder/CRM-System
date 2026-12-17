<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\Model;

final class Lead extends Model
{
    protected static string $table = 'leads';
    protected static bool $softDeletes = true;
    protected static array $json = ['custom', 'meta_answers'];
}
