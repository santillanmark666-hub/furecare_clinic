<?php

namespace App\Support\Database;

use Illuminate\Database\Schema\Blueprint;

/**
 * Shared column sets used by every migration (SPEC section 5).
 * Plain Laravel schema calls only, so they run on MySQL 8 and MariaDB 10.4+.
 */
final class Columns
{
    /** ULID primary key. */
    public static function id(Blueprint $table): void
    {
        $table->ulid('id')->primary();
    }

    /** created_at, updated_at, created_by, updated_by. */
    public static function audit(Blueprint $table): void
    {
        $table->timestamps();
        $table->foreignUlid('created_by')->nullable()->constrained('users');
        $table->foreignUlid('updated_by')->nullable()->constrained('users');
    }

    /** Soft delete column. Clinical and financial records are never hard-deleted. */
    public static function archived(Blueprint $table): void
    {
        $table->timestamp('archived_at')->nullable()->index();
    }

    /** legacy_id and import_run_id for tables filled by the vendor import (Milestone 8). */
    public static function imported(Blueprint $table): void
    {
        $table->string('legacy_id', 100)->nullable();
        $table->foreignUlid('import_run_id')->nullable()->constrained('import_runs');
        $table->index(['import_run_id', 'legacy_id']);
    }

    /** id + audit + archived: the usual set for a domain table. */
    public static function standard(Blueprint $table, bool $imported = false): void
    {
        self::id($table);
        self::audit($table);
        self::archived($table);

        if ($imported) {
            self::imported($table);
        }
    }
}
