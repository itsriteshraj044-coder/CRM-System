<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\Model;

final class PipelineStage extends Model
{
    protected static string $table = 'pipeline_stages';
    protected static bool $softDeletes = false;
    protected static array $json = [];
}
