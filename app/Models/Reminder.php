<?php

namespace App\Models;

use App\Enums\ReminderChannel;
use App\Enums\ReminderKind;
use App\Enums\ReminderResponse;
use App\Enums\ReminderStatus;
use App\Models\Concerns\Archivable;
use App\Models\Concerns\RecordsAuthor;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Table reminders (SPEC section 5).
 *
 * @property string $id
 */
class Reminder extends Model
{
    use Archivable, HasUlids, RecordsAuthor;

    protected $table = 'reminders';

    /** @var list<string> */
    protected $guarded = ['id', 'created_by', 'updated_by'];

    /** @var list<string> */
    protected $hidden = ['response_token_hash'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'kind' => ReminderKind::class,
            'offset_days' => 'integer',
            'channel' => ReminderChannel::class,
            'scheduled_for' => 'datetime',
            'status' => ReminderStatus::class,
            'sent_at' => 'datetime',
            'credits' => 'integer',
            'attempts' => 'integer',
            'response_status' => ReminderResponse::class,
            'responded_at' => 'datetime',
            'due_date' => 'date',
            'token_expires_at' => 'datetime',
            'email_sent_at' => 'datetime',
            'flagged' => 'boolean',
            'last_action_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Owner, $this> */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(Owner::class, 'owner_id');
    }

    /** @return BelongsTo<Pet, $this> */
    public function pet(): BelongsTo
    {
        return $this->belongsTo(Pet::class, 'pet_id');
    }

    /** @return BelongsTo<User, $this> */
    public function handledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'handled_by_id');
    }
}
