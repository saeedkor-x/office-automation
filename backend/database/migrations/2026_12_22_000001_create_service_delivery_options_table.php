<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // SQLite needs CHECK constraints in the CREATE statement.
        $sqlite = DB::connection()->getDriverName() === 'sqlite';
        $key = $sqlite ? 'INTEGER' : 'BIGINT UNSIGNED';
        $collation = $sqlite ? 'BINARY' : 'utf8mb4_nopad_bin';
        $storage = $sqlite ? '' : ' ENGINE=InnoDB ROW_FORMAT=DYNAMIC DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

        DB::statement(<<<SQL
            CREATE TABLE service_delivery_options (
                service_id {$key} NOT NULL,
                method VARCHAR(16) COLLATE {$collation} NOT NULL,
                PRIMARY KEY (service_id, method),
                CONSTRAINT fk_v1_delivery_service FOREIGN KEY (service_id)
                    REFERENCES services (id) ON DELETE CASCADE ON UPDATE RESTRICT,
                CONSTRAINT ck_v1_delivery_method CHECK (method IN ('online', 'in_person'))
            ){$storage}
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('service_delivery_options');
    }
};
