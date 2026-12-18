<?php

use App\Models\AccessLog;
use App\Models\Concerns\AppendOnly;
use App\Models\ControlledDrugLog;
use App\Models\Invoice;
use App\Models\Owner;
use App\Models\Pet;
use App\Models\User;
use App\Models\Visit;
use App\Models\VisitAddendum;
use Illuminate\Database\Eloquent\SoftDeletes;

it('archives clinical and financial records instead of deleting them', function (string $model) {
    expect(class_uses_recursive($model))->toContain(SoftDeletes::class)
        ->and((new $model)->getDeletedAtColumn())->toBe('archived_at');
})->with([Owner::class, Pet::class, Visit::class, Invoice::class]);

it('makes logs append-only', function (string $model) {
    expect(class_uses_recursive($model))->toContain(AppendOnly::class);
})->with([AccessLog::class, VisitAddendum::class, ControlledDrugLog::class]);

it('uses ULID primary keys', function (string $model) {
    expect((new $model)->getKeyType())->toBe('string')
        ->and((new $model)->getIncrementing())->toBeFalse();
})->with([Owner::class, Pet::class, Visit::class, Invoice::class, User::class]);
