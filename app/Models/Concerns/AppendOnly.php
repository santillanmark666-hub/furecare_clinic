<?php

namespace App\Models\Concerns;

use App\Exceptions\AppendOnlyViolation;
use Illuminate\Database\Eloquent\Model;

/**
 * Rows can be inserted but never changed or removed. The database triggers from
 * the access log migration enforce the same rule below the application.
 *
 * @mixin Model
 */
trait AppendOnly
{
    public static function bootAppendOnly(): void
    {
        static::updating(function (Model $model): never {
            throw new AppendOnlyViolation($model->getTable());
        });

        static::deleting(function (Model $model): never {
            throw new AppendOnlyViolation($model->getTable());
        });
    }
}
