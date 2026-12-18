<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Milestone 4 (SPEC 6.4): message templates, reply-link expiry, email fallback,
 * board flags and one reminder per (kind, record, offset) so reruns never double-text.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clinic_settings', function (Blueprint $table) {
            $table->json('sms_templates')->nullable()->after('monthly_sms_budget');
        });

        Schema::table('reminders', function (Blueprint $table) {
            $table->date('due_date')->nullable()->after('offset_days');
            $table->timestamp('token_expires_at')->nullable()->after('response_token_hash');
            $table->timestamp('email_sent_at')->nullable()->after('sent_at');
            $table->boolean('flagged')->default(false)->after('error');
            $table->string('last_action', 40)->nullable()->after('handled_by_id');
            $table->timestamp('last_action_at')->nullable()->after('last_action');
            $table->unique(['kind', 'related_id', 'offset_days'], 'reminders_once');
            $table->index('due_date');
        });
    }

    public function down(): void
    {
        Schema::table('reminders', function (Blueprint $table) {
            $table->dropUnique('reminders_once');
            $table->dropIndex(['due_date']);
            $table->dropColumn(['due_date', 'token_expires_at', 'email_sent_at', 'flagged', 'last_action', 'last_action_at']);
        });
        Schema::table('clinic_settings', function (Blueprint $table) {
            $table->dropColumn('sms_templates');
        });
    }
};
