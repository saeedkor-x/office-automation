<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('service_submissions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('service_id')->constrained('services')->restrictOnDelete();
            // Version one policy: deleting a user deletes that user's
            // submissions (answers/files cascade from the submission row).
            // Do not use nullOnDelete for this relationship.
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('form_version_id')->constrained('service_form_versions')->restrictOnDelete();
            $table->timestamps();

            $table->index(['user_id', 'created_at']);
            $table->index(['service_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('service_submissions');
    }
};
