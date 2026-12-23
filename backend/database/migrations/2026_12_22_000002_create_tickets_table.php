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
        $primary = $sqlite ? '' : ', PRIMARY KEY (id)';
        $storage = $sqlite ? '' : ' ENGINE=InnoDB ROW_FORMAT=DYNAMIC DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
        // Install covering indexes with the MariaDB FKs to avoid implicit duplicates.
        $indexes = $sqlite ? '' : ', KEY ix_v1_ticket_status_date (status, created_at, id), KEY ix_v1_ticket_wait_date (waiting_for, waiting_since, id)';

        DB::statement(<<<SQL
            CREATE TABLE tickets (
                id {$id},
                submission_id {$key} NOT NULL,
                tracking_code VARCHAR(32) NOT NULL,
                status VARCHAR(24) COLLATE {$collation} NOT NULL DEFAULT 'submitted',
                delivery_method VARCHAR(16) COLLATE {$collation} NOT NULL,
                is_paid BOOLEAN NOT NULL DEFAULT 0,
                started_at DATETIME NULL,
                waiting_for VARCHAR(12) COLLATE {$collation} NULL,
                waiting_since DATETIME NULL,
                closed_at DATETIME NULL,
                closure_kind VARCHAR(24) COLLATE {$collation} NULL,
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                CONSTRAINT uq_v1_ticket_submission UNIQUE (submission_id),
                CONSTRAINT uq_v1_ticket_tracking UNIQUE (tracking_code),
                CONSTRAINT fk_v1_ticket_submission FOREIGN KEY (submission_id)
                    REFERENCES service_submissions (id) ON DELETE CASCADE ON UPDATE RESTRICT,
                CONSTRAINT ck_v1_ticket_status CHECK (status IN ('submitted', 'under_review', 'awaiting_contact', 'ready', 'closed', 'rejected', 'cancelled')),
                CONSTRAINT ck_v1_ticket_delivery CHECK (delivery_method IN ('online', 'in_person')),
                CONSTRAINT ck_v1_ticket_paid CHECK (is_paid IN (0, 1)),
                CONSTRAINT ck_v1_ticket_waiting CHECK (
                    (waiting_for IS NULL AND waiting_since IS NULL)
                    OR (waiting_for IS NOT NULL AND waiting_for IN ('admin', 'customer')
                        AND waiting_since IS NOT NULL AND status NOT IN ('closed', 'rejected', 'cancelled'))
                ),
                CONSTRAINT ck_v1_ticket_closed_at CHECK (
                    (status IN ('closed', 'rejected', 'cancelled') AND closed_at IS NOT NULL)
                    OR (status NOT IN ('closed', 'rejected', 'cancelled') AND closed_at IS NULL)
                ),
                CONSTRAINT ck_v1_ticket_closure CHECK (
                    (status <> 'closed' AND closure_kind IS NULL)
                    OR (status = 'closed' AND closure_kind IS NOT NULL AND (
                        (delivery_method = 'online' AND closure_kind IN ('customer_confirmed', 'admin_manual'))
                        OR (delivery_method = 'in_person' AND closure_kind = 'in_person')
                    ))
                ){$primary}{$indexes}
            ){$storage}
            SQL);

        if ($sqlite) {
            Schema::table('tickets', function (Blueprint $table): void {
                $table->index(['status', 'created_at', 'id'], 'ix_v1_ticket_status_date');
                $table->index(['waiting_for', 'waiting_since', 'id'], 'ix_v1_ticket_wait_date');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('tickets');
    }
};
