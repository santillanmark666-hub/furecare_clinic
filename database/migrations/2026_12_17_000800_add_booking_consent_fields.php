<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Milestone 2: the public booking page collects consent (SPEC 7.1), which is
 * copied into ConsentRecord rows when front desk confirms the request.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('booking_requests', function (Blueprint $table) {
            $table->boolean('consent_data')->default(false)->after('reason');
            $table->boolean('consent_reminders')->default(false)->after('consent_data');
            $table->string('decline_reason')->nullable()->after('status');
            $table->timestamp('handled_at')->nullable()->after('handled_by_id');
        });
    }

    public function down(): void
    {
        Schema::table('booking_requests', function (Blueprint $table) {
            $table->dropColumn(['consent_data', 'consent_reminders', 'decline_reason', 'handled_at']);
        });
    }
};
