<?php
declare(strict_types=1);

namespace App\Jobs;

use App\Services\Inbox;

/** Unified Inbox: thread new message_logs rows (emails / WhatsApp / SMS sent anywhere in the CRM). Run by cron each minute. */
final class InboxSync
{
    public static function run(): array
    {
        return Inbox::syncAll(2000);
    }
}
