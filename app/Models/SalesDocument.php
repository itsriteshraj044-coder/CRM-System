<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\Model;

/** A quotation or an invoice (column `type`). Owned records: visibility follows owner_id + data scope. */
final class SalesDocument extends Model
{
    protected static string $table = 'sales_documents';
    protected static bool $softDeletes = true;
}
