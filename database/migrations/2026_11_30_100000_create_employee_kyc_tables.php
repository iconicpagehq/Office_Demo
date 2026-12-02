<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Employee KYC (onboarding) storage.
 *
 * One record per user — employees are `users` rows here, so there is no
 * employee_id and no duplicate person table. Identity and bank payloads are
 * text columns because the model encrypts them, which also keeps a raw Aadhaar,
 * PAN or account number out of any ad-hoc dump of these tables.
 *
 * The document and log tables are created in this one migration because their
 * foreign keys point at tables that must already exist in the same batch.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('employee_kyc', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained('users')->onDelete('cascade');
            $table->string('status', 30)->default('not_started');
            $table->json('personal_information')->nullable();
            $table->json('permanent_address')->nullable();
            $table->json('current_address')->nullable();
            $table->text('identity_information')->nullable();
            $table->text('bank_information')->nullable();
            $table->json('emergency_contact')->nullable();
            $table->unsignedTinyInteger('completion_percentage')->default(0);
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->foreignId('reviewer_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('hr_remarks')->nullable();
            $table->timestamps();

            $table->index('status');
        });

        Schema::create('employee_kyc_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_kyc_id')->constrained('employee_kyc')->onDelete('cascade');
            $table->foreignId('user_id')->constrained('users')->onDelete('cascade');
            $table->string('document_key', 60);
            $table->string('label');
            $table->string('file_path')->nullable();
            $table->string('original_filename')->nullable();
            $table->string('mime_type')->nullable();
            $table->unsignedBigInteger('file_size')->nullable();
            $table->boolean('is_mandatory')->default(false);
            $table->string('status', 30)->default('not_uploaded');
            $table->timestamp('uploaded_at')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->foreignId('reviewer_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('hr_remarks')->nullable();
            $table->timestamps();

            $table->unique(['employee_kyc_id', 'document_key']);
            $table->index('status');
        });

        Schema::create('employee_kyc_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_kyc_id')->constrained('employee_kyc')->onDelete('cascade');
            $table->foreignId('employee_kyc_document_id')->nullable()
                ->constrained('employee_kyc_documents')->nullOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('action', 60);
            $table->string('previous_status', 30)->nullable();
            $table->string('new_status', 30)->nullable();
            $table->text('remarks')->nullable();
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('kyc_document_configs', function (Blueprint $table) {
            $table->id();
            $table->string('document_key', 60)->unique();
            $table->boolean('is_mandatory')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('kyc_document_configs');
        Schema::dropIfExists('employee_kyc_logs');
        Schema::dropIfExists('employee_kyc_documents');
        Schema::dropIfExists('employee_kyc');
    }
};
