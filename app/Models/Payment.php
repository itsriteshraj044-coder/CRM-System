<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\Model;

/** A payment recorded against an invoice. */
final class Payment extends Model
{
    protected static string $table = 'payments';
    protected static bool $timestamps = false;
}
