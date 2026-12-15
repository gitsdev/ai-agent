<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One website analysis run per company (PRD §5.2). Resumable: one page is fetched per step,
        // so a run spreads across cron ticks and respects per-domain crawl delays.
        Schema::create('website_enrichments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('status', 20)->default('queued');               // queued|running|done|failed|skipped
            $table->json('queued_urls')->nullable();
            $table->json('visited_urls')->nullable();
            $table->unsignedSmallInteger('pages_fetched')->default(0);
            $table->json('findings')->nullable();                           // facts collected so far, applied at the end
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('available_at')->useCurrent();
            $table->timestamp('locked_until')->nullable();
            $table->string('last_error', 500)->nullable();
            $table->json('summary')->nullable();                            // what the run changed
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'available_at']);
            $table->index(['company_id', 'status']);
        });

        Schema::table('companies', function (Blueprint $table) {
            $table->string('email_pattern', 40)->nullable()->after('general_email');   // e.g. first.last
            $table->string('email_domain', 190)->nullable()->after('email_pattern');
            $table->boolean('mx_valid')->nullable()->after('email_domain');
            $table->timestamp('mx_checked_at')->nullable()->after('mx_valid');
            $table->boolean('owner_identified')->nullable()->index()->after('mx_checked_at'); // null = not analysed
        });
    }

    public function down(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->dropIndex(['owner_identified']);
            $table->dropColumn(['email_pattern', 'email_domain', 'mx_valid', 'mx_checked_at', 'owner_identified']);
        });
        Schema::dropIfExists('website_enrichments');
    }
};
