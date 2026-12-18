<?php

use App\Support\Database\Columns;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('announcements', function (Blueprint $table) {
            Columns::standard($table);
            $table->foreignUlid('branch_id')->nullable()->constrained('branches'); // null = every branch
            $table->string('kind', 10)->default('INFO'); // INFO, CLOSURE, PROMO
            $table->string('title', 160);
            $table->text('body')->nullable();
            $table->string('image_path')->nullable();
            $table->string('image_mime', 50)->nullable();
            $table->string('image_alt', 200)->nullable();
            $table->date('show_from')->nullable();
            $table->date('show_until')->nullable();
            $table->boolean('pinned')->default(false);
            $table->boolean('published')->default(true);
            $table->index(['published', 'show_from', 'show_until']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('announcements');
    }
};
