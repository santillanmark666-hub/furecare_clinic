<?php

namespace App\Support;

use App\Models\Branch;
use App\Models\ClinicSettings;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use RuntimeException;

/**
 * The branch the signed-in staff member is working in, and its settings (SPEC 6.11).
 *
 * Staff with no branches assigned can use every active branch; otherwise only the ones listed. The
 * branch they picked is kept in the session. Background jobs have no user, so they call useBranch()
 * for each branch in turn. Registered as a scoped singleton, so it is resolved once per request.
 */
class CurrentClinic
{
    public const SESSION_KEY = 'branch_id';

    private ?Branch $branch = null;

    private ?ClinicSettings $settings = null;

    /** The original branch: the first one created. Old data without a branch belongs to it. */
    public static function defaultBranchId(): ?string
    {
        return Branch::query()->where('active', true)->orderBy('created_at')->value('id');
    }

    /** @return Collection<int, Branch> active branches the signed-in user may work in */
    public function allowedBranches(): Collection
    {
        $user = Auth::user();
        $query = Branch::query()->where('active', true)->orderBy('created_at');

        if ($user instanceof User && ! empty($user->branch_ids)) {
            $query->whereIn('id', $user->branch_ids);
        }

        return $query->get();
    }

    public function branch(): Branch
    {
        if ($this->branch !== null) {
            return $this->branch;
        }

        $allowed = $this->allowedBranches();
        $picked = session()->has(self::SESSION_KEY) ? $allowed->firstWhere('id', session(self::SESSION_KEY)) : null;
        $branch = $picked ?? $allowed->first() ?? Branch::query()->where('active', true)->orderBy('created_at')->first();

        return $this->branch = $branch
            ?? throw new RuntimeException('No active branch. Run php artisan db:seed or create a branch first.');
    }

    /** Switches the signed-in user to another branch they are allowed to use. */
    public function switchTo(string $branchId): bool
    {
        $target = $this->allowedBranches()->firstWhere('id', $branchId);
        if ($target === null) {
            return false;
        }
        session()->put(self::SESSION_KEY, $target->id);
        $this->forget();

        return true;
    }

    /** For jobs and commands: act as this branch until forget() is called. */
    public function useBranch(Branch $branch): void
    {
        $this->branch = $branch;
        $this->settings = null;
    }

    public function settings(): ClinicSettings
    {
        if ($this->settings !== null) {
            return $this->settings;
        }

        $branch = $this->branch();

        return $this->settings = ClinicSettings::query()->firstOrCreate(
            ['branch_id' => $branch->id],
            ['clinic_name' => $branch->name] + ClinicSettings::defaults(),
        );
    }

    /** Settings if a branch exists, otherwise null (used before the first seed). */
    public function settingsOrNull(): ?ClinicSettings
    {
        try {
            return $this->settings();
        } catch (RuntimeException) {
            return null;
        }
    }

    public function forget(): void
    {
        $this->branch = null;
        $this->settings = null;
    }
}
