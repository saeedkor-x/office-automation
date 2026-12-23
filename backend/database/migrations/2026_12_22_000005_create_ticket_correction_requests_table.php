<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ticket_correction_requests', function (Blueprint $table): void {
            $table->engine('InnoDB');
            $table->charset('utf8mb4');
            $table->collation('utf8mb4_unicode_ci');

            $table->id();
            $table->foreignId('ticket_id');
            $table->foreignId('requested_by');
            $table->text('instructions');
            $table->dateTime('due_at');
            $table->dateTime('ended_at')->nullable();
            $table->dateTime('created_at');
            $table->dateTime('updated_at');

            $table->index(['ended_at', 'due_at'], 'ix_v1_cr_req_expiry');
            $table->index('ticket_id', 'ix_v1_cr_req_ticket');
            $table->index('requested_by', 'ix_v1_cr_req_issuer');

            $table->foreign('ticket_id', 'fk_v1_cr_req_ticket')
                ->references('id')->on('tickets')
                ->cascadeOnDelete()->restrictOnUpdate();
            $table->foreign('requested_by', 'fk_v1_cr_req_issuer')
                ->references('id')->on('users')
                ->restrictOnDelete()->restrictOnUpdate();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ticket_correction_requests');
    }
};
