<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('service_submission_files', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('submission_id')->constrained('service_submissions')->cascadeOnDelete();
            $table->foreignId('field_id')->constrained('service_form_fields')->restrictOnDelete();
            $table->string('disk', 50)->default('local');
            $table->string('path');
            $table->string('original_name');
            $table->string('mime_type')->nullable();
            $table->unsignedBigInteger('size_bytes');
            $table->timestamps();

            // One file-upload field may accept multiple files, so there is no
            // unique constraint on (submission_id, field_id). The non-unique
            // index keeps per-field lookups efficient.
            $table->index(['submission_id', 'field_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('service_submission_files');
    }
};
