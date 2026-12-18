<?php

namespace App\Models\Concerns;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Auth;

/**
 * Fills created_by and updated_by from the signed-in user (SPEC 5).
 *
 * @mixin Model
 */
trait RecordsAuthor
{
    public static function bootRecordsAuthor(): void
    {
        static::creating(function (Model $model): void {
            $id = Auth::id();
            if ($id !== null) {
                $model->setAttribute('created_by', $model->getAttribute('created_by') ?? $id);
                $model->setAttribute('updated_by', $model->getAttribute('updated_by') ?? $id);
            }
        });

        static::updating(function (Model $model): void {
            $id = Auth::id();
            if ($id !== null) {
                $model->setAttribute('updated_by', $id);
            }
        });
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return BelongsTo<User, $this> */
    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
