<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ticket_messages', function (Blueprint $table): void {
            $table->engine('InnoDB');
            $table->charset('utf8mb4');
            $table->collation('utf8mb4_unicode_ci');

            $table->id();
            $table->foreignId('ticket_id');
            $table->foreignId('sender_id');
            $table->foreignId('reply_to_id')->nullable();
            $table->longText('body')->nullable();
            $table->dateTime('read_at')->nullable();
            $table->dateTime('created_at');
            $table->dateTime('updated_at');

            $table->unique(['ticket_id', 'id'], 'uq_v1_msg_ticket_id');
            $table->unique('reply_to_id', 'uq_v1_msg_single_reply');
            $table->index(['ticket_id', 'created_at', 'id'], 'ix_v1_msg_ticket_date');
            $table->index(['ticket_id', 'reply_to_id'], 'ix_v1_msg_reply_pair');
            $table->index('sender_id', 'ix_v1_msg_sender');

            $table->foreign('ticket_id', 'fk_v1_msg_ticket')
                ->references('id')->on('tickets')
                ->cascadeOnDelete()->restrictOnUpdate();
            $table->foreign('sender_id', 'fk_v1_msg_sender')
                ->references('id')->on('users')
                ->restrictOnDelete()->restrictOnUpdate();
            $table->foreign(['ticket_id', 'reply_to_id'], 'fk_v1_msg_reply')
                ->references(['ticket_id', 'id'])->on('ticket_messages')
                ->restrictOnDelete()->restrictOnUpdate();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ticket_messages');
    }
};
