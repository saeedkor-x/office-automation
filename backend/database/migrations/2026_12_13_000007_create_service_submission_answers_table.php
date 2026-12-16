<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('service_submission_answers', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('submission_id')->constrained('service_submissions')->cascadeOnDelete();
            $table->foreignId('field_id')->constrained('service_form_fields')->restrictOnDelete();
            $table->json('value')->nullable();
            $table->timestamps();

            $table->unique(['submission_id', 'field_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('service_submission_answers');
    }
};
