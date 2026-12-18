<?php

namespace App\Models\Concerns;

use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Soft delete through archived_at. Clinical and financial records are archived,
 * never hard-deleted (SPEC 5). Use $model->delete() to archive and restore() to undo.
 */
trait Archivable
{
    use SoftDeletes;

    public function getDeletedAtColumn(): string
    {
        return 'archived_at';
    }
}
