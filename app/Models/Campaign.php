<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\Model;

final class Campaign extends Model
{
    protected static string $table = 'campaigns';
    protected static bool $softDeletes = true;
    protected static array $json = ['audience'];
    protected static array $fillable = [
        'name', 'channel', 'template_id', 'subject', 'body', 'audience', 'status', 'scheduled_at', 'started_at', 'finished_at',
        'total_recipients', 'sent_count', 'failed_count', 'skipped_count', 'created_by', 'sent_by',
    ];
}
