<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('services', function (Blueprint $table): void {
            if (! Schema::hasColumn('services', 'image_path')) {
                $table->string('image_path')->nullable()->after('description');
            }

            if (! Schema::hasColumn('services', 'conditions')) {
                // Free-form conditions/instructions shown to users. Price stays
                // informational; no payment workflow is part of version one.
                $table->text('conditions')->nullable()->after('description');
            }

            if (! Schema::hasColumn('services', 'deleted_at')) {
                // SoftDeletes is the archive marker. A service that is removed
                // from the catalog keeps its form versions, submissions, and
                // answers; only its public visibility changes.
                $table->softDeletes()->index();
            }
        });

        if (! Schema::hasIndex('services', ['is_active'])) {
            Schema::table('services', function (Blueprint $table): void {
                $table->index('is_active');
            });
        }
    }

    public function down(): void
    {
        Schema::table('services', function (Blueprint $table): void {
            if (Schema::hasIndex('services', ['deleted_at'])) {
                $table->dropIndex(['deleted_at']);
            }

            if (Schema::hasIndex('services', ['is_active'])) {
                $table->dropIndex(['is_active']);
            }

            if (Schema::hasColumn('services', 'deleted_at')) {
                $table->dropSoftDeletes();
            }

            if (Schema::hasColumn('services', 'image_path')) {
                $table->dropColumn('image_path');
            }

            if (Schema::hasColumn('services', 'conditions')) {
                $table->dropColumn('conditions');
            }
        });
    }
};
