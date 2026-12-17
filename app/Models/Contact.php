<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\Model;

final class Contact extends Model
{
    protected static string $table = 'contacts';
    protected static bool $softDeletes = true;
    protected static array $json = ['custom'];
}
