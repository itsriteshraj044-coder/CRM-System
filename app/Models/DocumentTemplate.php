<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\Model;

/** Reusable document body (Markdown-lite with {{placeholders}}). */
final class DocumentTemplate extends Model
{
    protected static string $table = 'document_templates';
}
