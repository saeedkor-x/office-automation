<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // SQLite needs CHECK constraints in the CREATE statement.
        $sqlite = DB::connection()->getDriverName() === 'sqlite';
        $id = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT';
        $key = $sqlite ? 'INTEGER' : 'BIGINT UNSIGNED';
        $collation = $sqlite ? 'BINARY' : 'utf8mb4_nopad_bin';
        $json = $sqlite ? 'TEXT' : 'JSON';
        $primary = $sqlite ? '' : ', PRIMARY KEY (id)';
        $storage = $sqlite ? '' : ' ENGINE=InnoDB ROW_FORMAT=DYNAMIC DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
        // Install covering indexes with the MariaDB FKs to avoid implicit duplicates.
        $indexes = $sqlite ? '' : ', KEY ix_v1_event_ticket_date (ticket_id, created_at, id), KEY ix_v1_event_actor (actor_id)';

        DB::statement(<<<SQL
            CREATE TABLE ticket_events (
                id {$id},
                ticket_id {$key} NOT NULL,
                actor_id {$key} NULL,
                kind VARCHAR(48) NOT NULL,
                from_status VARCHAR(24) COLLATE {$collation} NULL,
                to_status VARCHAR(24) COLLATE {$collation} NULL,
                reason TEXT NULL,
                visibility VARCHAR(12) COLLATE {$collation} NOT NULL DEFAULT 'internal',
                details {$json} NULL,
                created_at DATETIME NOT NULL,
                CONSTRAINT fk_v1_event_ticket FOREIGN KEY (ticket_id)
                    REFERENCES tickets (id) ON DELETE CASCADE ON UPDATE RESTRICT,
                CONSTRAINT fk_v1_event_actor FOREIGN KEY (actor_id)
                    REFERENCES users (id) ON DELETE SET NULL ON UPDATE RESTRICT,
                CONSTRAINT ck_v1_event_visibility CHECK (visibility IN ('internal', 'public')){$primary}{$indexes}
            ){$storage}
            SQL);

        if ($sqlite) {
            Schema::table('ticket_events', function (Blueprint $table): void {
                $table->index(['ticket_id', 'created_at', 'id'], 'ix_v1_event_ticket_date');
                $table->index('actor_id', 'ix_v1_event_actor');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('ticket_events');
    }
};
