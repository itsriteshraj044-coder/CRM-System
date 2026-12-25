<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\Model;

final class MessageTemplate extends Model
{
    protected static string $table = 'message_templates';
    protected static array $json = ['wa_template'];
    protected static array $fillable = ['name', 'channel', 'subject', 'body', 'wa_template', 'created_by'];
}
