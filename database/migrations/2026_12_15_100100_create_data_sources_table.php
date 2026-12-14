<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Source Registry (PRD §11). Automated workers only use approved + enabled sources.
        Schema::create('data_sources', function (Blueprint $table) {
            $table->id();
            $table->string('name', 150);
            $table->string('domain', 190)->nullable()->index();
            $table->string('type', 40)->index();
            $table->char('country_code', 2)->nullable();   // null = global
            $table->foreign('country_code')->references('code')->on('countries')->nullOnDelete();
            $table->string('adapter', 60)->nullable();     // discovery adapter key (Phase 2)
            $table->string('terms_url', 500)->nullable();
            $table->string('permission_status', 20)->default('pending')->index();
            $table->string('robots_status', 30)->default('not_reviewed');
            $table->unsignedInteger('crawl_delay_seconds')->default(10);
            $table->unsignedInteger('max_pages_per_day')->default(500);
            $table->json('config')->nullable();            // adapter-specific settings, selectors
            $table->text('review_notes')->nullable();
            $table->timestamp('last_reviewed_at')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->boolean('is_enabled')->default(false)->index();
            $table->boolean('is_system')->default(false);   // built-in (CSV, manual) — cannot be deleted
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('data_sources');
    }
};
