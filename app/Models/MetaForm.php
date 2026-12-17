<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\Model;

final class MetaForm extends Model
{
    protected static string $table = 'meta_forms';
    protected static bool $softDeletes = false;
    protected static array $json = ['questions', 'field_mapping'];
}
