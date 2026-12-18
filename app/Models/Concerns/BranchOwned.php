<?php

namespace App\Models\Concerns;

use App\Models\Scopes\BranchScope;

/** Marks a model as per-branch data (SPEC 6.11); see BranchScope. */
trait BranchOwned
{
    public static function bootBranchOwned(): void
    {
        static::addGlobalScope(new BranchScope);
    }
}
