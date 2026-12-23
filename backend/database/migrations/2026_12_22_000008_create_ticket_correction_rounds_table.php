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
        $collation = DB::connection()->getDriverName() === 'sqlite' ? 'BINARY' : 'utf8mb4_nopad_bin';

        Schema::create('ticket_correction_rounds', function (Blueprint $table) use ($collation): void {
            $table->engine('InnoDB');
            $table->charset('utf8mb4');
            $table->collation('utf8mb4_unicode_ci');

            $table->id();
            $table->foreignId('request_id');
            $table->foreignId('grant_id')->nullable();
            $table->string('client_key', 64)->collation($collation);
            $table->dateTime('created_at');

            $table->unique('grant_id', 'uq_v1_cr_round_grant');
            $table->unique(['request_id', 'client_key'], 'uq_v1_cr_round_key');
            $table->index(['request_id', 'created_at'], 'ix_v1_cr_round_date');
            $table->index(['request_id', 'grant_id'], 'ix_v1_cr_round_pair');

            $table->foreign('request_id', 'fk_v1_cr_round_req')
                ->references('id')->on('ticket_correction_requests')
                ->cascadeOnDelete()->restrictOnUpdate();
            $table->foreign(['request_id', 'grant_id'], 'fk_v1_cr_round_grant')
                ->references(['request_id', 'id'])->on('ticket_correction_grants')
                ->restrictOnDelete()->restrictOnUpdate();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ticket_correction_rounds');
    }
};
