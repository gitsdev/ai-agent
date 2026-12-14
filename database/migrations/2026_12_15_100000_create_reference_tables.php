<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('countries', function (Blueprint $table) {
            $table->char('code', 2)->primary();           // ISO 3166-1 alpha-2
            $table->string('name', 100);
            $table->string('region', 50)->nullable();      // e.g. Europe, Middle East
            $table->string('timezone', 64)->default('UTC');
            $table->boolean('is_active')->default(true)->index();
            $table->timestamps();
        });

        // Country-specific outreach rules (PRD §11). Defaults are conservative and need legal review.
        Schema::create('country_compliance_rules', function (Blueprint $table) {
            $table->id();
            $table->char('country_code', 2)->unique();
            $table->foreign('country_code')->references('code')->on('countries')->cascadeOnDelete();
            $table->boolean('cold_b2b_email_allowed')->default(false);
            $table->boolean('requires_prior_consent')->default(true);
            $table->boolean('allow_inferred_emails')->default(false);
            $table->boolean('requires_physical_address')->default(true);
            $table->boolean('requires_unsubscribe_link')->default(true);
            $table->text('notes')->nullable();
            $table->timestamp('legal_reviewed_at')->nullable();
            $table->foreignId('legal_reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('industries', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100)->unique();
            $table->string('slug', 100)->unique();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('business_categories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('industry_id')->constrained()->cascadeOnDelete();
            $table->string('name', 100);
            $table->string('slug', 120)->unique();
            $table->json('osm_tags')->nullable();          // used by OpenStreetMap discovery (Phase 2)
            $table->json('sic_codes')->nullable();         // used by Companies House discovery (Phase 2)
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['industry_id', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('business_categories');
        Schema::dropIfExists('industries');
        Schema::dropIfExists('country_compliance_rules');
        Schema::dropIfExists('countries');
    }
};
