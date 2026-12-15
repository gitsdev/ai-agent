<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per provider: model and prices, editable by an admin (PRD §9.6 "current model-specific pricing").
        Schema::create('ai_provider_configs', function (Blueprint $table) {
            $table->id();
            $table->string('provider', 20)->unique();                       // gemini|claude
            $table->string('model', 100);
            $table->decimal('input_price_per_mtok', 10, 4);
            $table->decimal('output_price_per_mtok', 10, 4);
            $table->boolean('is_enabled')->default(true);
            $table->unsignedSmallInteger('requests_per_minute')->nullable();
            $table->timestamp('prices_reviewed_at')->nullable();
            $table->timestamps();
        });

        // Routing per task type (PRD §9.3: preferences configurable without code changes).
        Schema::create('ai_task_settings', function (Blueprint $table) {
            $table->id();
            $table->string('task_type', 50)->unique();
            $table->string('preferred_provider', 20)->default('gemini');
            $table->unsignedTinyInteger('escalate_at_score')->nullable();  // use Claude when the lead score >= this
            $table->boolean('allow_claude')->default(false);
            $table->boolean('allow_gemini_fallback')->default(true);
            $table->unsignedInteger('max_tokens')->default(2000);
            $table->string('effort', 10)->default('low');
            $table->timestamps();
        });

        // ★ The row that is locked FOR UPDATE for every Claude reservation (PRD §9.4, §16.3).
        Schema::create('ai_daily_budgets', function (Blueprint $table) {
            $table->id();
            $table->string('provider', 20);
            $table->date('budget_date');                                    // UTC day
            $table->decimal('limit_usd', 12, 6);
            $table->decimal('reserved_usd', 12, 6)->default(0);
            $table->decimal('spent_usd', 12, 6)->default(0);
            $table->timestamps();
            $table->unique(['provider', 'budget_date']);
        });

        Schema::create('ai_budget_reservations', function (Blueprint $table) {
            $table->id();
            $table->string('provider', 20);
            $table->date('budget_date');
            $table->string('task_type', 50);
            $table->string('model', 100);
            $table->decimal('estimated_usd', 12, 6);
            $table->decimal('actual_usd', 12, 6)->nullable();
            $table->string('status', 20)->default('reserved')->index();   // reserved|committed|released|expired
            $table->timestamp('expires_at');
            $table->timestamp('settled_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'expires_at']);
        });

        // Every AI call, successful or not, including budget rejections (PRD §9.6 "request-level usage records").
        Schema::create('ai_usage_logs', function (Blueprint $table) {
            $table->id();
            $table->string('provider', 20)->index();
            $table->string('model', 100)->nullable();
            $table->string('task_type', 50)->index();
            $table->nullableMorphs('subject');
            $table->unsignedInteger('input_tokens')->default(0);
            $table->unsignedInteger('output_tokens')->default(0);
            $table->decimal('cost_usd', 12, 6)->default(0);
            $table->decimal('estimated_usd', 12, 6)->nullable();
            $table->unsignedInteger('latency_ms')->nullable();
            $table->string('status', 30)->index();     // success|error|refused|invalid_output|budget_rejected
            $table->string('fallback_reason', 50)->nullable();
            $table->string('error', 500)->nullable();
            $table->string('prompt_version', 20)->nullable();
            $table->foreignId('reservation_id')->nullable()->constrained('ai_budget_reservations')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent()->index();
        });

        // Queue of AI work per company (website summary → lead scoring → optional Claude qualification).
        Schema::create('ai_tasks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('task_type', 50);
            $table->string('status', 20)->default('queued');   // queued|running|done|failed|awaiting_budget|needs_review
            $table->json('context')->nullable();
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('available_at')->useCurrent();
            $table->timestamp('locked_until')->nullable();
            $table->string('last_error', 500)->nullable();
            $table->string('provider', 20)->nullable();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'available_at']);
            $table->index(['company_id', 'task_type', 'status']);
        });

        // AI output that is not a score: e.g. the website summary (business model, services, opportunities).
        Schema::create('company_insights', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('task_type', 50);
            $table->json('payload');
            $table->string('provider', 20);
            $table->string('model', 100)->nullable();
            $table->string('prompt_version', 20)->nullable();
            $table->foreignId('ai_usage_log_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
            $table->index(['company_id', 'task_type']);
        });

        // PRD §8.2 qualification output. Facts (with sources) and assumptions are stored separately.
        Schema::create('lead_scores', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('total');
            $table->json('criteria');                  // criterion => sub-score 0-100 (AI and computed)
            $table->json('weights');                   // weights used for this total
            $table->string('suitability', 20)->nullable();   // high|medium|low|unsuitable
            $table->json('requirements')->nullable();
            $table->json('challenges')->nullable();
            $table->string('recommended_service', 190)->nullable();
            $table->text('reasoning')->nullable();
            $table->text('outreach_angle')->nullable();
            $table->json('facts')->nullable();         // [{statement, source_url}]
            $table->json('assumptions')->nullable();   // [string]
            $table->json('source_urls')->nullable();
            $table->string('task_type', 50);
            $table->string('provider', 20);
            $table->string('model', 100)->nullable();
            $table->string('prompt_version', 20)->nullable();
            $table->foreignId('ai_usage_log_id')->nullable()->constrained()->nullOnDelete();
            $table->boolean('is_current')->default(true);
            $table->timestamps();
            $table->index(['company_id', 'is_current']);
        });
    }

    public function down(): void
    {
        foreach (['lead_scores', 'company_insights', 'ai_tasks', 'ai_usage_logs', 'ai_budget_reservations', 'ai_daily_budgets', 'ai_task_settings', 'ai_provider_configs'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
