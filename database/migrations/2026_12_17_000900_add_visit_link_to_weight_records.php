<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Milestone 3: a weight entered on a visit creates one WeightRecord linked to
 * that visit (SPEC 6.3), so saving the visit again updates it instead of adding another.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('weight_records', function (Blueprint $table) {
            $table->foreignUlid('visit_id')->nullable()->after('pet_id')->unique()->constrained('visits');
        });
    }

    public function down(): void
    {
        Schema::table('weight_records', function (Blueprint $table) {
            $table->dropConstrainedForeignId('visit_id');
        });
    }
};
