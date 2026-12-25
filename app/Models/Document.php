<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\Model;

/** A document sent to a client for e-signature. Owned record: visibility follows owner_id + data scope. */
final class Document extends Model
{
    protected static string $table = 'documents';
    protected static bool $softDeletes = true;
}
