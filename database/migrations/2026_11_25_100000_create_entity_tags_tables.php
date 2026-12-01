<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('entity_tags', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('name', 80);
            $table->string('entity_type', 20)->default('pet'); // pet | client | conversation
            $table->string('color', 30)->default('red');
            $table->string('icon', 40)->default('tag');
            $table->string('behavior', 30)->default('show_only'); // show_only | alert_on_open | block_booking
            $table->json('visibility')->nullable();
            $table->text('instruction')->nullable();
            $table->string('assign_permission', 20)->default('all'); // all | config_only
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();

            $table->index(['company_id', 'entity_type']);
        });

        Schema::create('entity_tag_assignments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('entity_tag_id')->constrained('entity_tags')->cascadeOnDelete();
            $table->string('entity_type', 20); // pet | client | conversation
            $table->unsignedBigInteger('entity_id');
            $table->foreignId('assigned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('assigned_by_name', 120)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['entity_tag_id', 'entity_type', 'entity_id'], 'eta_unique_tag_entity');
            $table->index(['company_id', 'entity_type', 'entity_id'], 'eta_company_entity_idx');
        });

        Schema::create('entity_tag_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('entity_tag_id')->nullable()->constrained('entity_tags')->nullOnDelete();
            $table->string('tag_name', 80);
            $table->string('tag_color', 30)->default('red');
            $table->string('tag_icon', 40)->default('tag');
            $table->string('entity_type', 20); // pet | client | conversation
            $table->unsignedBigInteger('entity_id');
            $table->string('action', 20); // added | removed
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('user_name', 120)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['company_id', 'entity_type', 'entity_id'], 'etl_company_entity_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('entity_tag_logs');
        Schema::dropIfExists('entity_tag_assignments');
        Schema::dropIfExists('entity_tags');
    }
};
