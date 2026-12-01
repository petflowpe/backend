<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('consent_templates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('name', 150);
            $table->string('category', 40)->default('grooming'); // grooming | medical | anesthesia | third_party | behavior | other
            $table->string('description', 300)->nullable();
            $table->longText('content');
            $table->boolean('is_active')->default(true);
            $table->boolean('requires_procedure')->default(false);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();

            $table->index(['company_id', 'is_active']);
        });

        Schema::create('signed_consents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('consent_template_id')->nullable()->constrained('consent_templates')->nullOnDelete();
            $table->string('folio', 40)->unique();
            $table->string('public_token', 64)->unique();
            $table->foreignId('client_id')->constrained('clients')->cascadeOnDelete();
            $table->foreignId('pet_id')->nullable()->constrained('pets')->nullOnDelete();
            $table->unsignedBigInteger('appointment_id')->nullable();
            $table->foreignId('issued_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('professional_name', 150)->nullable();
            $table->string('title', 180);
            $table->string('procedure_name', 200)->nullable();
            $table->longText('rendered_content');
            $table->string('status', 20)->default('pending'); // pending | signed | revoked
            $table->string('signer_name', 150)->nullable();
            $table->string('signer_document', 40)->nullable();
            $table->longText('signature_data')->nullable();
            $table->timestamp('signed_at')->nullable();
            $table->string('signed_ip', 64)->nullable();
            $table->string('signed_user_agent', 300)->nullable();
            $table->string('signed_channel', 20)->nullable(); // in_person | remote_link
            $table->timestamps();

            $table->index(['company_id', 'client_id']);
            $table->index(['company_id', 'pet_id']);
            $table->index(['company_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('signed_consents');
        Schema::dropIfExists('consent_templates');
    }
};
