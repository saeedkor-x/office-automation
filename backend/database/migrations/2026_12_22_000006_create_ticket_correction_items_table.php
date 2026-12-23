<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ticket_correction_items', function (Blueprint $table): void {
            $table->engine('InnoDB');
            $table->charset('utf8mb4');
            $table->collation('utf8mb4_unicode_ci');

            $table->id();
            $table->foreignId('request_id');
            $table->foreignId('field_id');
            $table->text('reason');
            $table->string('state', 20);
            $table->dateTime('created_at');
            $table->dateTime('updated_at');

            $table->unique(['request_id', 'field_id'], 'uq_v1_cr_item_field');
            $table->index('field_id', 'ix_v1_cr_item_field');

            $table->foreign('request_id', 'fk_v1_cr_item_req')
                ->references('id')->on('ticket_correction_requests')
                ->cascadeOnDelete()->restrictOnUpdate();
            $table->foreign('field_id', 'fk_v1_cr_item_field')
                ->references('id')->on('service_form_fields')
                ->restrictOnDelete()->restrictOnUpdate();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ticket_correction_items');
    }
};
