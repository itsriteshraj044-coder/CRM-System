<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\Model;

final class MetaAccount extends Model
{
    protected static string $table = 'meta_accounts';
    protected static bool $softDeletes = false;
    protected static array $json = [];
}
