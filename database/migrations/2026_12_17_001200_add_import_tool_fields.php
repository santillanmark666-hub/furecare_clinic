<?php

use App\Support\Database\Columns;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('import_runs', function (Blueprint $table) {
            $table->string('stage', 40)->nullable();
            $table->unsignedInteger('progress_total')->default(0);
            $table->unsignedInteger('progress_done')->default(0);
            $table->string('duplicate_policy', 10)->default('LINK');
            $table->json('report')->nullable();
            $table->string('files_dir', 100)->nullable();
        });

        Schema::create('import_profiles', function (Blueprint $table) {
            Columns::id($table);
            Columns::audit($table);
            $table->string('name')->unique();
            $table->json('mapping');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('import_profiles');
        Schema::table('import_runs', function (Blueprint $table) {
            $table->dropColumn(['stage', 'progress_total', 'progress_done', 'duplicate_policy', 'report', 'files_dir']);
        });
    }
};
