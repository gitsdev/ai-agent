<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // CSV imports are processed in bounded chunks (shared-hosting time limits).
        Schema::create('csv_imports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('lead_list_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('data_source_id')->nullable()->constrained()->nullOnDelete();
            $table->string('original_filename', 255);
            $table->string('stored_path', 255);
            $table->json('headers');
            $table->json('mapping')->nullable();
            $table->char('default_country_code', 2)->nullable();
            $table->string('email_classification', 20)->default('published');
            $table->string('source_note', 255)->nullable();
            $table->string('status', 20)->default('pending')->index();  // pending|processing|completed|failed
            $table->unsignedInteger('total_rows')->default(0);
            $table->unsignedInteger('processed_rows')->default(0);
            $table->unsignedInteger('companies_created')->default(0);
            $table->unsignedInteger('companies_matched')->default(0);
            $table->unsignedInteger('contacts_created')->default(0);
            $table->unsignedInteger('failed_rows')->default(0);
            $table->json('errors')->nullable();                         // first N row errors
            $table->timestamp('locked_until')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('csv_imports');
    }
};
