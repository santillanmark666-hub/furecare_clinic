<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** The clinic owner asked that staff stay signed in for 24 hours instead of 15 minutes. */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('clinic_settings')->where('session_timeout_minutes', '<', 1440)->update(['session_timeout_minutes' => 1440]);
    }

    public function down(): void {}
};
