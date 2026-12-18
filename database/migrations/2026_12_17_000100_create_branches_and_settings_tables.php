<?php

use App\Support\Database\Columns;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('branches', function (Blueprint $table) {
            Columns::standard($table);
            $table->string('name');
            $table->string('address')->nullable();
            $table->string('phone', 30)->nullable();
            $table->string('email')->nullable();
            $table->boolean('active')->default(true);
        });

        Schema::create('clinic_settings', function (Blueprint $table) {
            Columns::id($table);
            Columns::audit($table);
            $table->foreignUlid('branch_id')->unique()->constrained('branches');
            $table->string('clinic_name');
            $table->string('logo_path')->nullable();
            $table->string('address')->nullable();
            $table->string('contact_phone', 30)->nullable();
            $table->string('tin', 30)->nullable();
            $table->boolean('vat_registered')->default(false);
            $table->decimal('vat_rate', 5, 2)->default(12);
            $table->text('receipt_footer')->nullable();
            $table->boolean('bir_invoicing_enabled')->default(false);
            $table->unsignedSmallInteger('session_timeout_minutes')->default(15);
            $table->unsignedBigInteger('discount_approval_threshold')->default(50000); // centavos
            $table->boolean('front_desk_can_view_attachments')->default(true);
            $table->string('sms_provider', 20)->default('SEMAPHORE');
            $table->text('sms_api_key')->nullable(); // encrypted cast
            $table->string('sms_sender_name', 11)->nullable();
            $table->json('care_reminder_offsets_days');
            $table->json('appointment_reminder_offsets_days');
            $table->string('reminder_send_time', 5)->default('07:00');
            $table->string('quiet_hours_start', 5)->default('20:00');
            $table->string('quiet_hours_end', 5)->default('08:00');
            $table->json('missed_dose_follow_up_days');
            $table->unsignedBigInteger('monthly_sms_budget')->nullable(); // centavos
            $table->text('privacy_notice_text')->nullable();
        });

        Schema::create('import_runs', function (Blueprint $table) {
            Columns::id($table);
            Columns::audit($table);
            $table->string('source');
            $table->foreignUlid('started_by_id')->nullable()->constrained('users');
            $table->json('mapping_profile')->nullable();
            $table->string('mode', 10);
            $table->string('status', 20)->index();
            $table->json('counts_by_source')->nullable();
            $table->json('counts_imported')->nullable();
            $table->json('errors')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamp('rolled_back_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('import_runs');
        Schema::dropIfExists('clinic_settings');
        Schema::dropIfExists('branches');
    }
};
