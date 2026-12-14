<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('discovery_jobs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lead_list_id')->constrained()->cascadeOnDelete();
            $table->string('status', 20)->default('running')->index();   // running|paused|completed|failed|cancelled
            $table->unsignedInteger('total_tasks')->default(0);
            $table->unsignedInteger('completed_tasks')->default(0);
            $table->unsignedInteger('failed_tasks')->default(0);
            $table->unsignedInteger('companies_found')->default(0);
            $table->unsignedInteger('companies_created')->default(0);
            $table->unsignedInteger('companies_matched')->default(0);
            $table->unsignedInteger('companies_skipped')->default(0);
            $table->unsignedInteger('contacts_created')->default(0);
            $table->text('last_error')->nullable();
            $table->json('notes')->nullable();                             // e.g. sources skipped and why
            $table->foreignId('started_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('last_activity_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('discovery_tasks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('discovery_job_id')->constrained()->cascadeOnDelete();
            $table->foreignId('data_source_id')->nullable()->constrained()->nullOnDelete();
            $table->string('adapter', 40);
            $table->string('type', 40);
            $table->json('payload');
            $table->string('url', 1000)->nullable();
            $table->char('dedupe_hash', 64);                               // prevents the same task twice per job
            $table->string('status', 20)->default('queued');               // queued|running|done|failed|skipped
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('available_at')->useCurrent();
            $table->timestamp('locked_until')->nullable();
            $table->unsignedInteger('results_count')->default(0);
            $table->text('last_error')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->unique(['discovery_job_id', 'dedupe_hash']);
            $table->index(['status', 'available_at']);
            $table->index(['discovery_job_id', 'status']);
        });

        Schema::create('discovery_results', function (Blueprint $table) {
            $table->id();
            $table->foreignId('discovery_job_id')->constrained()->cascadeOnDelete();
            $table->foreignId('discovery_task_id')->constrained()->cascadeOnDelete();
            $table->foreignId('company_id')->nullable()->constrained()->nullOnDelete();
            $table->string('outcome', 20)->index();                        // created|matched|skipped|failed
            $table->string('name', 255)->nullable();
            $table->string('source_url', 1000)->nullable();
            $table->string('message', 255)->nullable();
            $table->json('raw')->nullable();
            $table->timestamp('created_at')->useCurrent();
        });

        // Per-domain crawl state: robots.txt cache and politeness throttle.
        Schema::create('crawl_domains', function (Blueprint $table) {
            $table->id();
            $table->string('domain', 190)->unique();
            $table->mediumText('robots_txt')->nullable();
            $table->string('robots_state', 20)->nullable();               // ok|missing|unreachable
            $table->timestamp('robots_fetched_at')->nullable();
            $table->timestamp('next_allowed_at')->nullable();
            $table->date('pages_date')->nullable();
            $table->unsignedInteger('pages_today')->default(0);
            $table->timestamps();
        });

        // Possible duplicates found by fuzzy name matching, for a person to merge or dismiss.
        Schema::create('company_duplicate_candidates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('duplicate_of_id')->constrained('companies')->cascadeOnDelete();
            $table->unsignedTinyInteger('similarity');
            $table->string('status', 20)->default('open')->index();        // open|merged|dismissed
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();
            $table->unique(['company_id', 'duplicate_of_id']);
        });

        // User-provided source URLs for a lead list (PRD §4.1).
        Schema::table('lead_list_criteria', function (Blueprint $table) {
            $table->json('source_urls')->nullable()->after('keywords');
        });
    }

    public function down(): void
    {
        Schema::table('lead_list_criteria', fn (Blueprint $t) => $t->dropColumn('source_urls'));
        Schema::dropIfExists('company_duplicate_candidates');
        Schema::dropIfExists('crawl_domains');
        Schema::dropIfExists('discovery_results');
        Schema::dropIfExists('discovery_tasks');
        Schema::dropIfExists('discovery_jobs');
    }
};
