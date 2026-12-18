<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Tables that may only ever be inserted into (SPEC 5). */
    private const APPEND_ONLY = ['access_logs', 'visit_addenda', 'controlled_drug_logs'];

    public function up(): void
    {
        Schema::create('access_logs', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->unsignedBigInteger('seq')->unique(); // position in the hash chain
            $table->foreignUlid('user_id')->nullable()->constrained('users');
            $table->string('role', 20)->nullable();
            $table->string('action', 15);
            $table->string('entity_type', 50)->nullable();
            $table->string('entity_id', 26)->nullable();
            $table->ulid('owner_id')->nullable(); // no FK: rows must outlive any owner change
            $table->dateTime('at', 6);
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 500)->nullable();
            $table->json('details')->nullable();
            $table->char('previous_hash', 64);
            $table->char('row_hash', 64);

            $table->index(['at']);
            $table->index(['user_id', 'at']);
            $table->index(['owner_id', 'at']);
            $table->index(['entity_type', 'entity_id']);
            $table->index(['action', 'at']);
        });

        // Single row holding the end of the chain; locked while a row is appended.
        Schema::create('access_log_heads', function (Blueprint $table) {
            $table->unsignedTinyInteger('id')->primary();
            $table->unsignedBigInteger('last_seq')->default(0);
            $table->char('last_hash', 64);
        });

        DB::table('access_log_heads')->insert([
            'id' => 1,
            'last_seq' => 0,
            'last_hash' => str_repeat('0', 64),
        ]);

        if (config('vet.access_log.create_triggers', true)) {
            foreach (self::APPEND_ONLY as $table) {
                foreach (['UPDATE', 'DELETE'] as $event) {
                    $name = $table.'_no_'.strtolower($event);
                    DB::unprepared("DROP TRIGGER IF EXISTS {$name}");
                    DB::unprepared(
                        "CREATE TRIGGER {$name} BEFORE {$event} ON {$table} FOR EACH ROW ".
                        "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '{$table} is append-only'"
                    );
                }
            }
        }
    }

    public function down(): void
    {
        foreach (self::APPEND_ONLY as $table) {
            foreach (['update', 'delete'] as $event) {
                DB::unprepared("DROP TRIGGER IF EXISTS {$table}_no_{$event}");
            }
        }

        Schema::dropIfExists('access_log_heads');
        Schema::dropIfExists('access_logs');
    }
};
