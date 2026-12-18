<?php

namespace App\Models;

use App\Enums\BookingRequestStatus;
use App\Enums\Species;
use App\Models\Concerns\Archivable;
use App\Models\Concerns\BranchOwned;
use App\Models\Concerns\RecordsAuthor;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Table booking_requests (SPEC section 5).
 *
 * @property CarbonImmutable|null $created_at
 * @property string $id
 */
class BookingRequest extends Model
{
    use Archivable, BranchOwned, HasUlids, RecordsAuthor;

    protected $table = 'booking_requests';

    /** @var list<string> */
    protected $guarded = ['id', 'created_by', 'updated_by'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'species' => Species::class,
            'preferred_date' => 'date',
            'status' => BookingRequestStatus::class,
            'consent_data' => 'boolean',
            'consent_reminders' => 'boolean',
            'handled_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'branch_id');
    }

    /** @return BelongsTo<Reminder, $this> */
    public function reminder(): BelongsTo
    {
        return $this->belongsTo(Reminder::class, 'reminder_id');
    }

    /** @return BelongsTo<User, $this> */
    public function handledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'handled_by_id');
    }

    /** @return BelongsTo<Appointment, $this> */
    public function appointment(): BelongsTo
    {
        return $this->belongsTo(Appointment::class, 'appointment_id');
    }
}
