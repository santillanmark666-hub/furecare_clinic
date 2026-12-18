<?php

use App\Support\Database\Columns;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('appointments', function (Blueprint $table) {
            Columns::standard($table);
            $table->foreignUlid('branch_id')->constrained('branches');
            $table->foreignUlid('vet_id')->nullable()->constrained('users');
            $table->string('room', 50)->nullable();
            $table->foreignUlid('owner_id')->constrained('owners');
            $table->foreignUlid('pet_id')->nullable()->constrained('pets');
            $table->foreignUlid('service_type_id')->nullable()->constrained('service_types');
            $table->dateTime('starts_at');
            $table->unsignedSmallInteger('duration_minutes')->default(30);
            $table->string('source', 20);
            $table->string('status', 20);
            $table->unsignedSmallInteger('queue_number')->nullable();
            $table->text('notes')->nullable();
            $table->string('cancel_reason')->nullable();

            $table->index(['branch_id', 'starts_at']);
            $table->index(['vet_id', 'starts_at']);
            $table->index(['owner_id', 'status']);
        });

        // reminder_id gets its foreign key once the reminders table exists.
        Schema::create('booking_requests', function (Blueprint $table) {
            Columns::standard($table);
            $table->foreignUlid('branch_id')->constrained('branches');
            $table->string('owner_name');
            $table->string('mobile', 20);
            $table->string('email')->nullable();
            $table->string('pet_name');
            $table->string('species', 10)->nullable();
            $table->date('preferred_date')->nullable();
            $table->string('preferred_time', 20)->nullable();
            $table->text('reason')->nullable();
            $table->ulid('reminder_id')->nullable();
            $table->string('status', 15)->default('NEW')->index();
            $table->foreignUlid('handled_by_id')->nullable()->constrained('users');
            $table->foreignUlid('appointment_id')->nullable()->constrained('appointments');
        });

        Schema::create('visits', function (Blueprint $table) {
            Columns::standard($table, imported: true);
            $table->foreignUlid('branch_id')->constrained('branches');
            $table->foreignUlid('pet_id')->constrained('pets');
            $table->foreignUlid('appointment_id')->nullable()->constrained('appointments');
            $table->foreignUlid('vet_id')->nullable()->constrained('users');
            $table->dateTime('started_at');
            $table->string('reason')->nullable();
            $table->decimal('weight_kg', 7, 3)->nullable();
            $table->decimal('temperature_c', 4, 1)->nullable();
            $table->unsignedSmallInteger('heart_rate')->nullable();
            $table->unsignedSmallInteger('respiratory_rate')->nullable();
            $table->text('subjective')->nullable();
            $table->text('objective')->nullable();
            $table->text('assessment')->nullable();
            $table->text('plan')->nullable();
            $table->date('follow_up_date')->nullable();
            $table->string('status', 10)->default('OPEN');
            $table->timestamp('signed_at')->nullable();
            $table->foreignUlid('signed_by_id')->nullable()->constrained('users');
            $table->boolean('imported')->default(false);

            $table->index(['pet_id', 'started_at']);
            $table->index(['vet_id', 'status']);
        });

        Schema::create('diagnoses', function (Blueprint $table) {
            Columns::standard($table, imported: true);
            $table->foreignUlid('visit_id')->constrained('visits');
            $table->string('text', 500);
        });

        Schema::create('procedures_done', function (Blueprint $table) {
            Columns::standard($table);
            $table->foreignUlid('visit_id')->constrained('visits');
            $table->foreignUlid('service_type_id')->constrained('service_types');
            $table->unsignedSmallInteger('quantity')->default(1);
            $table->text('notes')->nullable();
        });

        // Append only (database trigger added in the access log migration).
        Schema::create('visit_addenda', function (Blueprint $table) {
            Columns::id($table);
            Columns::audit($table);
            $table->foreignUlid('visit_id')->constrained('visits');
            $table->foreignUlid('author_id')->constrained('users');
            $table->text('text');
        });

        Schema::create('lab_panel_templates', function (Blueprint $table) {
            Columns::standard($table);
            $table->string('name');
            $table->string('species', 10)->nullable(); // null = any species
            $table->json('analytes'); // [{name, unit, referenceLow, referenceHigh, displayOrder}]
            $table->boolean('active')->default(true);
        });

        // attachment_id gets its foreign key once the attachments table exists.
        Schema::create('lab_panels', function (Blueprint $table) {
            Columns::standard($table, imported: true);
            $table->foreignUlid('visit_id')->nullable()->constrained('visits');
            $table->foreignUlid('pet_id')->constrained('pets');
            $table->foreignUlid('template_id')->nullable()->constrained('lab_panel_templates');
            $table->date('result_date');
            $table->ulid('attachment_id')->nullable();
            $table->text('notes')->nullable();
            $table->foreignUlid('entered_by_id')->nullable()->constrained('users');
            $table->index(['pet_id', 'template_id', 'result_date']);
        });

        Schema::create('lab_results', function (Blueprint $table) {
            Columns::standard($table, imported: true);
            $table->foreignUlid('panel_id')->nullable()->constrained('lab_panels');
            $table->foreignUlid('visit_id')->nullable()->constrained('visits');
            $table->string('test_name');
            $table->string('value', 50);
            $table->string('unit', 30)->nullable();
            $table->decimal('reference_low', 12, 4)->nullable();
            $table->decimal('reference_high', 12, 4)->nullable();
            $table->string('abnormal', 10)->nullable();
        });

        Schema::create('attachments', function (Blueprint $table) {
            Columns::standard($table, imported: true);
            $table->foreignUlid('pet_id')->nullable()->constrained('pets');
            $table->foreignUlid('owner_id')->constrained('owners');
            $table->foreignUlid('visit_id')->nullable()->constrained('visits');
            $table->foreignUlid('lab_panel_id')->nullable()->constrained('lab_panels');
            $table->string('type', 20);
            $table->string('title');
            $table->date('document_date')->nullable();
            $table->string('disk', 30);
            $table->string('path');
            $table->string('file_name');
            $table->string('mime_type', 100);
            $table->unsignedBigInteger('size_bytes');
            $table->char('sha256', 64);
            $table->boolean('encrypted')->default(true);
            $table->foreignUlid('uploaded_by_id')->nullable()->constrained('users');
            $table->index(['pet_id', 'document_date']);
        });

        Schema::table('lab_panels', function (Blueprint $table) {
            $table->foreign('attachment_id')->references('id')->on('attachments');
        });
    }

    public function down(): void
    {
        Schema::table('lab_panels', function (Blueprint $table) {
            $table->dropForeign(['attachment_id']);
        });
        Schema::dropIfExists('attachments');
        Schema::dropIfExists('lab_results');
        Schema::dropIfExists('lab_panels');
        Schema::dropIfExists('lab_panel_templates');
        Schema::dropIfExists('visit_addenda');
        Schema::dropIfExists('procedures_done');
        Schema::dropIfExists('diagnoses');
        Schema::dropIfExists('visits');
        Schema::dropIfExists('booking_requests');
        Schema::dropIfExists('appointments');
    }
};
