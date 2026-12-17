<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\Model;

final class MetaPage extends Model
{
    protected static string $table = 'meta_pages';
    protected static bool $softDeletes = false;
    protected static array $json = [];
}
