<?php

use App\Support\Database\Columns;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Data shown on the public clinic landing page (not in SPEC section 5; see DECISIONS 0.49).
 * Opening hours are per branch so the booking calendar can use them later.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('branch_hours', function (Blueprint $table) {
            Columns::id($table);
            Columns::audit($table);
            $table->foreignUlid('branch_id')->constrained('branches');
            $table->unsignedTinyInteger('day_of_week'); // 1 = Monday … 7 = Sunday (ISO-8601)
            $table->boolean('closed')->default(false);
            $table->time('opens_at')->nullable();
            $table->time('closes_at')->nullable();
            $table->string('note')->nullable();
            $table->unique(['branch_id', 'day_of_week']);
        });

        Schema::table('service_types', function (Blueprint $table) {
            $table->text('public_description')->nullable()->after('price');
            $table->boolean('show_on_website')->default(false)->after('public_description');
            $table->unsignedSmallInteger('website_sort')->default(0)->after('show_on_website');
        });

        Schema::table('clinic_settings', function (Blueprint $table) {
            $table->string('website_headline')->nullable();
            $table->string('website_tagline', 500)->nullable();
            $table->string('website_holiday_note')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('clinic_settings', function (Blueprint $table) {
            $table->dropColumn(['website_headline', 'website_tagline', 'website_holiday_note']);
        });

        Schema::table('service_types', function (Blueprint $table) {
            $table->dropColumn(['public_description', 'show_on_website', 'website_sort']);
        });

        Schema::dropIfExists('branch_hours');
    }
};
