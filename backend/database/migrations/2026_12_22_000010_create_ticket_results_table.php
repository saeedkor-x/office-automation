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
        $version = $sqlite ? 'INTEGER' : 'INT UNSIGNED';
        $cast = $sqlite ? 'INTEGER' : 'UNSIGNED';
        $primary = $sqlite ? '' : ', PRIMARY KEY (id)';
        $storage = $sqlite ? '' : ' ENGINE=InnoDB ROW_FORMAT=DYNAMIC DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
        // Install covering indexes with the MariaDB FKs to avoid implicit duplicates.
        $indexes = $sqlite ? '' : ', KEY ix_v1_result_publisher (published_by)';

        DB::statement(<<<SQL
            CREATE TABLE ticket_results (
                id {$id},
                ticket_id {$key} NOT NULL,
                version_number {$version} NOT NULL,
                published_by {$key} NOT NULL,
                body LONGTEXT NULL,
                created_at DATETIME NOT NULL,
                CONSTRAINT uq_v1_result_ticket_version UNIQUE (ticket_id, version_number),
                CONSTRAINT fk_v1_result_ticket FOREIGN KEY (ticket_id)
                    REFERENCES tickets (id) ON DELETE CASCADE ON UPDATE RESTRICT,
                CONSTRAINT fk_v1_result_publisher FOREIGN KEY (published_by)
                    REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT ck_v1_result_positive_version CHECK (version_number BETWEEN 1 AND 4294967295 AND version_number = CAST(version_number AS {$cast})){$primary}{$indexes}
            ){$storage}
            SQL);

        if ($sqlite) {
            Schema::table('ticket_results', function (Blueprint $table): void {
                $table->index('published_by', 'ix_v1_result_publisher');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('ticket_results');
    }
};
