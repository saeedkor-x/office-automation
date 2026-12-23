<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ticket_correction_grants', function (Blueprint $table): void {
            $table->engine('InnoDB');
            $table->charset('utf8mb4');
            $table->collation('utf8mb4_unicode_ci');

            $table->id();
            $table->foreignId('request_id');
            $table->foreignId('granted_by');
            $table->dateTime('revoked_at')->nullable();
            $table->dateTime('created_at');
            $table->dateTime('updated_at');

            $table->unique(['request_id', 'id'], 'uq_v1_cr_grant_pair');
            $table->index('granted_by', 'ix_v1_cr_grant_actor');

            $table->foreign('request_id', 'fk_v1_cr_grant_req')
                ->references('id')->on('ticket_correction_requests')
                ->cascadeOnDelete()->restrictOnUpdate();
            $table->foreign('granted_by', 'fk_v1_cr_grant_actor')
                ->references('id')->on('users')
                ->restrictOnDelete()->restrictOnUpdate();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ticket_correction_grants');
    }
};
