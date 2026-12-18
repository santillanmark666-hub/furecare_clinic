<?php

namespace App\Models\Scopes;

use App\Support\CurrentClinic;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;
use Illuminate\Support\Facades\Auth;

/**
 * Per-branch data (SPEC 6.11): schedules, stock and invoices show only the branch the signed-in staff
 * member is working in. Owners, pets and medical history are shared and have no such scope. Guests,
 * the owner portal and background jobs have no staff user, so they see every branch.
 */
/** @implements Scope<Model> */
final class BranchScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        if (! Auth::hasUser()) {
            return;
        }

        try {
            $branchId = app(CurrentClinic::class)->branch()->id;
        } catch (\RuntimeException) {
            return; // no branch exists yet (before the first seed)
        }

        $builder->where($model->qualifyColumn('branch_id'), $branchId);
    }
}
