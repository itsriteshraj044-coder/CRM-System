<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\Model;

final class Product extends Model
{
    protected static string $table = 'products';
    protected static bool $softDeletes = false;
    protected static array $json = [];
}
