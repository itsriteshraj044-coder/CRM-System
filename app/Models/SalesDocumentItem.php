<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\Model;

/** One line of a quotation / invoice. */
final class SalesDocumentItem extends Model
{
    protected static string $table = 'sales_document_items';
    protected static bool $timestamps = false;
}
