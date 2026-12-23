<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ticket_correction_values', function (Blueprint $table): void {
            $table->engine('InnoDB');
            $table->charset('utf8mb4');
            $table->collation('utf8mb4_unicode_ci');

            $table->id();
            $table->foreignId('round_id');
            $table->foreignId('item_id');
            $table->json('value')->nullable();
            $table->string('decision', 16)->nullable();
            $table->foreignId('reviewed_by')->nullable();
            $table->dateTime('reviewed_at')->nullable();
            $table->text('review_note')->nullable();
            $table->dateTime('created_at');
            $table->dateTime('updated_at');

            $table->unique(['round_id', 'item_id'], 'uq_v1_cr_value_round_item');
            $table->index('item_id', 'ix_v1_cr_value_item');
            $table->index('reviewed_by', 'ix_v1_cr_value_actor');

            $table->foreign('round_id', 'fk_v1_cr_value_round')
                ->references('id')->on('ticket_correction_rounds')
                ->cascadeOnDelete()->restrictOnUpdate();
            $table->foreign('item_id', 'fk_v1_cr_value_item')
                ->references('id')->on('ticket_correction_items')
                ->restrictOnDelete()->restrictOnUpdate();
            $table->foreign('reviewed_by', 'fk_v1_cr_value_actor')
                ->references('id')->on('users')
                ->nullOnDelete()->restrictOnUpdate();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ticket_correction_values');
    }
};
