<?php
declare(strict_types=1);

/**
 * Messaging gaps:
 *  - WhatsApp approved templates for campaigns / message templates (wa_template JSON: {name, language, params[]}),
 *    and the per-campaign "Reply STOP to opt out" SMS suffix switch.
 *  - Unified Inbox per-user read state (inbox_thread_reads) with inbox_threads.last_inbound_id (newest inbound message)
 *    and read_baseline_id (messages up to this id count as read for users without a read row, so conversations that
 *    were already read before this migration do not all turn unread again).
 *  - inbox_events: system notes shown in a thread (e.g. "replied STOP: opted out of SMS marketing").
 */

use App\Core\DB;

return function (): void {
    $pdo = DB::pdo();
    $pdo->exec("ALTER TABLE campaigns
        ADD COLUMN wa_template JSON NULL AFTER body,
        ADD COLUMN sms_optout_suffix TINYINT(1) NOT NULL DEFAULT 1 AFTER wa_template");
    $pdo->exec('ALTER TABLE message_templates ADD COLUMN wa_template JSON NULL AFTER body');
    $pdo->exec('ALTER TABLE inbox_threads
        ADD COLUMN last_inbound_id BIGINT UNSIGNED NULL AFTER last_inbound_at,
        ADD COLUMN read_baseline_id BIGINT UNSIGNED NOT NULL DEFAULT 0 AFTER last_inbound_id');

    $pdo->exec('CREATE TABLE IF NOT EXISTS inbox_thread_reads (
        thread_id INT UNSIGNED NOT NULL,
        user_id INT UNSIGNED NOT NULL,
        last_read_message_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
        read_at DATETIME NOT NULL,
        PRIMARY KEY (thread_id, user_id),
        KEY idx_inbox_thread_reads_user (user_id),
        CONSTRAINT fk_inbox_thread_reads_thread FOREIGN KEY (thread_id) REFERENCES inbox_threads(id) ON DELETE CASCADE,
        CONSTRAINT fk_inbox_thread_reads_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');

    $pdo->exec('CREATE TABLE IF NOT EXISTS inbox_events (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        organization_id INT UNSIGNED NOT NULL,
        thread_id INT UNSIGNED NOT NULL,
        type VARCHAR(40) NOT NULL,
        body VARCHAR(500) NULL,
        created_at DATETIME NOT NULL,
        KEY idx_inbox_events_thread (thread_id, created_at),
        CONSTRAINT fk_inbox_events_org FOREIGN KEY (organization_id) REFERENCES organizations(id) ON DELETE CASCADE,
        CONSTRAINT fk_inbox_events_thread FOREIGN KEY (thread_id) REFERENCES inbox_threads(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');

    // Backfill: newest inbound message per thread; threads nobody had unread start fully read for everyone,
    // threads with N unread messages keep exactly their last N inbound messages unread.
    $pdo->exec("UPDATE inbox_threads t SET t.last_inbound_id = (SELECT MAX(m.id) FROM message_logs m WHERE m.thread_id = t.id AND m.direction = 'inbound')");
    $pdo->exec('UPDATE inbox_threads SET read_baseline_id = COALESCE(last_inbound_id, 0) WHERE unread_count = 0');
    foreach (DB::select('SELECT id, unread_count FROM inbox_threads WHERE unread_count > 0') as $t) {
        $ids = DB::column("SELECT id FROM message_logs WHERE thread_id = ? AND direction = 'inbound' ORDER BY id DESC LIMIT " . max(1, (int) $t['unread_count']), [$t['id']]);
        $baseline = $ids ? max(0, (int) min($ids) - 1) : 0;
        DB::query('UPDATE inbox_threads SET read_baseline_id = ? WHERE id = ?', [$baseline, $t['id']]);
    }
};
