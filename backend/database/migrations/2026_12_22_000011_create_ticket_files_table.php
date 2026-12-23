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
        $cast = $sqlite ? 'INTEGER' : 'UNSIGNED';
        $primary = $sqlite ? '' : ', PRIMARY KEY (id)';
        $storage = $sqlite ? '' : ' ENGINE=InnoDB ROW_FORMAT=DYNAMIC DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
        // Install covering indexes with the MariaDB FKs to avoid implicit duplicates.
        $indexes = $sqlite ? '' : ', KEY ix_v1_file_message (message_id), KEY ix_v1_file_value (correction_value_id), KEY ix_v1_file_result (result_id)';

        DB::statement(<<<SQL
            CREATE TABLE ticket_files (
                id {$id},
                message_id {$key} NULL,
                correction_value_id {$key} NULL,
                result_id {$key} NULL,
                disk VARCHAR(32) COLLATE {$collation} NOT NULL,
                path VARCHAR(255) COLLATE {$collation} NOT NULL,
                original_name VARCHAR(255) NOT NULL,
                mime_type VARCHAR(128) NOT NULL,
                size_bytes {$key} NOT NULL,
                created_at DATETIME NOT NULL,
                CONSTRAINT uq_v1_file_disk_path UNIQUE (disk, path),
                CONSTRAINT fk_v1_file_message FOREIGN KEY (message_id)
                    REFERENCES ticket_messages (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT fk_v1_file_value FOREIGN KEY (correction_value_id)
                    REFERENCES ticket_correction_values (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT fk_v1_file_result FOREIGN KEY (result_id)
                    REFERENCES ticket_results (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT ck_v1_file_one_parent CHECK (
                    (CASE WHEN message_id IS NULL THEN 0 ELSE 1 END)
                    + (CASE WHEN correction_value_id IS NULL THEN 0 ELSE 1 END)
                    + (CASE WHEN result_id IS NULL THEN 0 ELSE 1 END) = 1
                ),
                CONSTRAINT ck_v1_file_size CHECK (size_bytes >= 0 AND size_bytes = CAST(size_bytes AS {$cast})){$primary}{$indexes}
            ){$storage}
            SQL);

        if ($sqlite) {
            Schema::table('ticket_files', function (Blueprint $table): void {
                $table->index('message_id', 'ix_v1_file_message');
                $table->index('correction_value_id', 'ix_v1_file_value');
                $table->index('result_id', 'ix_v1_file_result');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('ticket_files');
    }
};
