<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('service_form_fields', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('form_version_id')->constrained('service_form_versions')->cascadeOnDelete();
            $table->string('key', 64);
            $table->string('label');
            $table->string('type', 20);
            $table->boolean('is_required')->default(false);
            $table->string('placeholder')->nullable();
            $table->text('help_text')->nullable();
            $table->json('options')->nullable();
            $table->json('validation')->nullable();
            $table->unsignedInteger('sort_order');
            $table->timestamps();

            $table->unique(['form_version_id', 'key']);
            $table->index(['form_version_id', 'sort_order']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('service_form_fields');
    }
};
