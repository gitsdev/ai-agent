<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One central record per business, shared by any number of lead lists.
        Schema::create('companies', function (Blueprint $table) {
            $table->id();
            $table->string('name', 255);
            $table->string('normalized_name', 255)->index();
            $table->string('registered_name', 255)->nullable();
            $table->string('primary_domain', 190)->nullable()->unique();   // registrable domain, e.g. example.co.uk
            $table->string('website', 500)->nullable();
            $table->foreignId('industry_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('business_category_id')->nullable()->constrained()->nullOnDelete();
            $table->char('country_code', 2)->index();
            $table->foreign('country_code')->references('code')->on('countries');
            $table->string('region', 120)->nullable();
            $table->string('city', 120)->nullable();
            $table->string('address', 500)->nullable();
            $table->string('postal_code', 20)->nullable();
            $table->string('phone_e164', 20)->nullable()->index();
            $table->string('general_email', 190)->nullable();
            $table->text('description')->nullable();
            $table->json('services')->nullable();
            $table->unsignedInteger('locations_count')->nullable();
            $table->string('size_estimate', 30)->nullable();
            $table->json('social_links')->nullable();
            $table->json('tech_indicators')->nullable();
            $table->string('business_status', 20)->default('unknown');
            $table->unsignedTinyInteger('opportunity_score')->nullable()->index();
            $table->string('review_status', 20)->default('pending')->index();
            $table->char('dedupe_key', 64)->nullable()->index();          // sha256(normalized name|country|city)
            $table->string('linkedin_url', 500)->nullable();               // manual entry only (PRD §4.3)
            $table->timestamp('last_enriched_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['country_code', 'city']);
            $table->index(['industry_id', 'business_category_id']);
        });

        Schema::create('company_locations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('label', 120)->nullable();
            $table->char('country_code', 2)->nullable();
            $table->string('city', 120)->nullable();
            $table->string('address', 500)->nullable();
            $table->string('phone_e164', 20)->nullable();
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->timestamps();
        });

        Schema::create('contacts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('full_name', 190);
            $table->string('normalized_name', 190);
            $table->string('job_title', 190)->nullable();
            $table->string('contact_role', 30)->default('other')->index();
            $table->unsignedTinyInteger('priority')->default(99);
            $table->string('phone_e164', 20)->nullable();
            $table->string('linkedin_url', 500)->nullable();               // user-provided only
            $table->unsignedTinyInteger('confidence')->nullable();          // 0-100
            $table->unsignedTinyInteger('relevance_score')->nullable();     // 0-100
            $table->string('status', 30)->default('identified')->index();
            $table->boolean('is_primary')->default(false);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'normalized_name']);
            $table->index(['company_id', 'priority']);
        });

        // Emails for a contact, or a company's general inbox (contact_id null).
        Schema::create('contact_emails', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('contact_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('email', 190)->unique();
            $table->string('classification', 20)->default('unknown')->index();   // published|inferred|verified|unknown
            $table->boolean('mx_valid')->nullable();
            $table->string('pattern_used', 40)->nullable();
            $table->string('source_url', 500)->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->string('verified_by_method', 60)->nullable();
            $table->timestamps();
        });

        // Evidence for every collected fact (PRD §11 Data Provenance).
        Schema::create('data_provenance', function (Blueprint $table) {
            $table->id();
            $table->morphs('entity');
            $table->string('field', 60);
            $table->text('value_snapshot')->nullable();
            $table->string('source_url', 500)->nullable();
            $table->foreignId('data_source_id')->nullable()->constrained()->nullOnDelete();
            $table->string('extraction_method', 30);
            $table->unsignedTinyInteger('confidence')->nullable();
            $table->boolean('is_ai_inference')->default(false);
            $table->timestamp('retrieved_at');
            $table->timestamp('last_verified_at')->nullable();
            $table->timestamps();

            $table->index(['entity_type', 'entity_id', 'field']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('data_provenance');
        Schema::dropIfExists('contact_emails');
        Schema::dropIfExists('contacts');
        Schema::dropIfExists('company_locations');
        Schema::dropIfExists('companies');
    }
};
