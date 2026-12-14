<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lead_lists', function (Blueprint $table) {
            $table->id();
            $table->string('name', 190);
            $table->text('description')->nullable();
            $table->string('status', 20)->default('draft')->index();   // draft|active|paused|completed
            $table->unsignedInteger('discovery_limit')->nullable();
            $table->foreignId('owner_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('duplicated_from_id')->nullable()->constrained('lead_lists')->nullOnDelete();
            $table->timestamp('activated_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('lead_list_criteria', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lead_list_id')->unique()->constrained()->cascadeOnDelete();
            $table->char('country_code', 2);
            $table->foreign('country_code')->references('code')->on('countries');
            $table->string('region', 120)->nullable();                  // null = whole country
            $table->string('city', 120)->nullable();
            $table->foreignId('industry_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('business_category_id')->nullable()->constrained()->nullOnDelete();
            $table->json('keywords')->nullable();
            $table->json('target_roles');                               // ordered, e.g. ["owner","founder",...]
            $table->string('website_requirement', 20)->default('any');  // with|without|any|prefer_with
            $table->string('email_requirement', 30)->default('prefer_published');
            $table->string('business_status_requirement', 20)->default('active');
            $table->timestamps();
        });

        Schema::create('lead_list_companies', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lead_list_id')->constrained()->cascadeOnDelete();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('status', 20)->default('included')->index();  // included|excluded|finalized
            $table->foreignId('added_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('added_via', 30)->default('manual');          // manual|csv|discovery|move|copy
            $table->timestamps();

            $table->unique(['lead_list_id', 'company_id']);
            $table->index(['company_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lead_list_companies');
        Schema::dropIfExists('lead_list_criteria');
        Schema::dropIfExists('lead_lists');
    }
};
