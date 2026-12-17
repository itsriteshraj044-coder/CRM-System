<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\Model;

final class CustomField extends Model
{
    protected static string $table = 'custom_fields';
    protected static bool $softDeletes = false;
    protected static array $json = ['options'];
}
