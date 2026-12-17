<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\Model;

final class Attachment extends Model
{
    protected static string $table = 'attachments';
    protected static bool $softDeletes = false;
    protected static array $json = [];
}
