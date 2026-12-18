<?php

use App\Support\Database\Columns;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('owners', function (Blueprint $table) {
            Columns::standard($table, imported: true);
            $table->string('full_name');
            $table->string('mobile', 20)->nullable();
            $table->string('email')->nullable();
            $table->string('address')->nullable();
            $table->string('preferred_channel', 10)->default('SMS');
            $table->string('secondary_contact_name')->nullable();
            $table->string('secondary_contact_mobile', 20)->nullable();
            $table->text('notes')->nullable();
            $table->timestamp('sms_opt_out_at')->nullable();
            $table->timestamp('anonymised_at')->nullable();

            // Search by name or mobile (SPEC 6.1).
            $table->index('full_name');
            $table->index('mobile');
            $table->index('email');
        });

        Schema::create('consent_records', function (Blueprint $table) {
            Columns::standard($table, imported: true);
            $table->foreignUlid('owner_id')->constrained('owners');
            $table->string('type', 30);
            $table->boolean('given');
            $table->dateTime('recorded_at');
            $table->foreignUlid('recorded_by_id')->nullable()->constrained('users');
            $table->string('method', 20);
            $table->index(['owner_id', 'type', 'recorded_at']);
        });

        Schema::create('pets', function (Blueprint $table) {
            Columns::standard($table, imported: true);
            $table->foreignUlid('owner_id')->constrained('owners');
            $table->string('name');
            $table->string('species', 10);
            $table->string('species_other')->nullable();
            $table->string('breed')->nullable();
            $table->string('sex', 10)->default('UNKNOWN');
            $table->boolean('neutered')->default(false);
            $table->date('date_of_birth')->nullable();
            $table->boolean('date_of_birth_estimated')->default(false);
            $table->string('colour_markings')->nullable();
            $table->string('microchip_number', 30)->nullable()->unique(); // NULLs allowed many times
            $table->string('photo_path')->nullable();
            $table->text('alerts')->nullable();
            $table->text('allergies')->nullable();
            $table->string('status', 15)->default('ACTIVE');
            $table->date('status_date')->nullable();

            $table->index('name');
            $table->index(['owner_id', 'status']);
        });

        Schema::create('weight_records', function (Blueprint $table) {
            Columns::standard($table, imported: true);
            $table->foreignUlid('pet_id')->constrained('pets');
            $table->dateTime('recorded_at');
            $table->decimal('weight_kg', 7, 3);
            $table->foreignUlid('recorded_by_id')->nullable()->constrained('users');
            $table->index(['pet_id', 'recorded_at']);
        });

        Schema::create('service_types', function (Blueprint $table) {
            Columns::standard($table);
            $table->string('name');
            $table->string('category', 20)->index();
            $table->unsignedSmallInteger('default_duration_minutes')->default(30);
            $table->unsignedBigInteger('price')->default(0); // centavos
            $table->boolean('active')->default(true);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('service_types');
        Schema::dropIfExists('weight_records');
        Schema::dropIfExists('pets');
        Schema::dropIfExists('consent_records');
        Schema::dropIfExists('owners');
    }
};
