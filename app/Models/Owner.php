<?php

namespace App\Models;

use App\Enums\ConsentType;
use App\Enums\ReminderChannelPreference;
use App\Models\Concerns\Archivable;
use App\Models\Concerns\RecordsAuthor;
use App\Support\PhoneNumber;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * Table owners (SPEC section 5).
 *
 * @property string $id
 */
class Owner extends Model
{
    use Archivable, HasUlids, RecordsAuthor;

    protected $table = 'owners';

    /** @var list<string> */
    protected $guarded = ['id', 'created_by', 'updated_by'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'preferred_channel' => ReminderChannelPreference::class,
            'sms_opt_out_at' => 'datetime',
            'anonymised_at' => 'datetime',
            'portal_enabled_at' => 'datetime',
            'portal_last_login_at' => 'datetime',
        ];
    }

    /** @return HasMany<Pet, $this> */
    public function pets(): HasMany
    {
        return $this->hasMany(Pet::class, 'owner_id');
    }

    /** @return HasMany<ConsentRecord, $this> */
    public function consents(): HasMany
    {
        return $this->hasMany(ConsentRecord::class, 'owner_id');
    }

    /** @return HasMany<Invoice, $this> */
    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class, 'owner_id');
    }

    /** @return HasMany<Appointment, $this> */
    public function appointments(): HasMany
    {
        return $this->hasMany(Appointment::class, 'owner_id');
    }

    /** @return HasMany<Attachment, $this> */
    public function attachments(): HasMany
    {
        return $this->hasMany(Attachment::class, 'owner_id');
    }

    /** @return HasMany<Reminder, $this> */
    public function reminders(): HasMany
    {
        return $this->hasMany(Reminder::class, 'owner_id');
    }

    /** Latest consent record of a type, or null if never recorded. */
    public function consentFor(ConsentType $type): ?ConsentRecord
    {
        $records = $this->relationLoaded('consents')
            ? $this->consents
            : $this->consents()->get();

        return $records
            ->filter(fn (ConsentRecord $r) => $r->type === $type)
            ->sortByDesc(fn (ConsentRecord $r) => $r->recorded_at->format('Y-m-d H:i:s').$r->id)
            ->first();
    }

    public function hasConsent(ConsentType $type): bool
    {
        return $this->consentFor($type)?->given === true;
    }

    /** Reminders may be sent only with reminder consent and no SMS opt-out (SPEC 6.4). */
    public function canReceiveReminders(): bool
    {
        return $this->hasConsent(ConsentType::REMINDERS) && $this->anonymised_at === null;
    }

    public function firstName(): string
    {
        return Str::before(trim($this->full_name), ' ') ?: $this->full_name;
    }

    public function mobileDisplay(): string
    {
        return PhoneNumber::display($this->mobile);
    }
}
