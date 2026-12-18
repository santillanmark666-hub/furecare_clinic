<?php

use App\Models\Branch;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reminders', function (Blueprint $table) {
            $table->ulid('branch_id')->nullable()->index()->after('id');
        });

        // Existing reminders belong to the first (original) branch.
        $first = Branch::query()->orderBy('created_at')->value('id');
        if ($first) {
            DB::table('reminders')->whereNull('branch_id')->update(['branch_id' => $first]);
        }
    }

    public function down(): void
    {
        Schema::table('reminders', function (Blueprint $table) {
            $table->dropColumn('branch_id');
        });
    }
};
