<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\Model;

final class Pipeline extends Model
{
    protected static string $table = 'pipelines';
    protected static bool $softDeletes = false;
    protected static array $json = [];
}
