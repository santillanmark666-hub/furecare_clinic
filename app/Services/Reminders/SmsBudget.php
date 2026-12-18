<?php

namespace App\Services\Reminders;

use App\Enums\ReminderChannel;
use App\Enums\ReminderStatus;
use App\Models\Reminder;
use App\Support\CurrentClinic;
use Illuminate\Database\Eloquent\Builder;

/**
 * Monthly SMS budget (SPEC 6.4): warning at 80%, sending paused at 100% until an
 * admin raises the budget. Spend = credits used this month × price per credit.
 */
final class SmsBudget
{
    public function __construct(private readonly CurrentClinic $clinic) {}

    public function budgetCentavos(): ?int
    {
        $budget = $this->clinic->settingsOrNull()?->monthly_sms_budget;

        return $budget !== null && $budget > 0 ? (int) $budget : null;
    }

    /**
     * Reminders of one branch; ones with no branch (old or test data) count for the original branch.
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $q
     * @return Builder<TModel>
     */
    public static function forBranch(Builder $q, string $branchId): Builder
    {
        $q->where('branch_id', $branchId);

        return $branchId === CurrentClinic::defaultBranchId() ? $q->orWhereNull('branch_id') : $q;
    }

    public function creditsThisMonth(): int
    {
        return (int) Reminder::query()
            ->where(fn ($q) => self::forBranch($q, $this->clinic->branch()->id))
            ->where('channel', ReminderChannel::SMS)
            ->whereIn('status', [ReminderStatus::SENT, ReminderStatus::FAILED])
            ->whereBetween('sent_at', [now()->startOfMonth(), now()->endOfMonth()])
            ->sum('credits');
    }

    public function spentCentavos(): int
    {
        return $this->creditsThisMonth() * (int) config('vet.sms.semaphore.credit_cost_centavos', 56);
    }

    /** 0–100+, or null when no budget is set. */
    public function percentUsed(): ?int
    {
        $budget = $this->budgetCentavos();

        return $budget === null ? null : (int) floor($this->spentCentavos() * 100 / $budget);
    }

    public function isWarning(): bool
    {
        return ($this->percentUsed() ?? 0) >= 80;
    }

    public function isPaused(): bool
    {
        return ($this->percentUsed() ?? 0) >= 100;
    }

    /** Would sending this many more credits go over the budget? */
    public function allows(int $credits): bool
    {
        $budget = $this->budgetCentavos();

        return $budget === null
            || $this->spentCentavos() + $credits * (int) config('vet.sms.semaphore.credit_cost_centavos', 56) <= $budget;
    }
}
