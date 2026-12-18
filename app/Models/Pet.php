<?php

namespace App\Models;

use App\Enums\PetStatus;
use App\Enums\Sex;
use App\Enums\Species;
use App\Models\Concerns\Archivable;
use App\Models\Concerns\RecordsAuthor;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Table pets (SPEC section 5).
 *
 * @property string $id
 */
class Pet extends Model
{
    use Archivable, HasUlids, RecordsAuthor;

    protected $table = 'pets';

    /** @var list<string> */
    protected $guarded = ['id', 'created_by', 'updated_by'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'species' => Species::class,
            'sex' => Sex::class,
            'neutered' => 'boolean',
            'date_of_birth' => 'date',
            'date_of_birth_estimated' => 'boolean',
            'status' => PetStatus::class,
            'status_date' => 'date',
        ];
    }

    /** @return BelongsTo<Owner, $this> */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(Owner::class, 'owner_id');
    }

    /** @return HasMany<WeightRecord, $this> */
    public function weights(): HasMany
    {
        return $this->hasMany(WeightRecord::class, 'pet_id');
    }

    /** @return HasMany<Visit, $this> */
    public function visits(): HasMany
    {
        return $this->hasMany(Visit::class, 'pet_id');
    }

    /** @return HasMany<CareRecord, $this> */
    public function careRecords(): HasMany
    {
        return $this->hasMany(CareRecord::class, 'pet_id');
    }

    /** @return HasMany<LabPanel, $this> */
    public function labPanels(): HasMany
    {
        return $this->hasMany(LabPanel::class, 'pet_id');
    }

    /** @return HasMany<Attachment, $this> */
    public function attachments(): HasMany
    {
        return $this->hasMany(Attachment::class, 'pet_id');
    }

    /** @return HasMany<Prescription, $this> */
    public function prescriptions(): HasMany
    {
        return $this->hasMany(Prescription::class, 'pet_id');
    }

    /** @return HasOne<WeightRecord, $this> */
    public function latestWeight(): HasOne
    {
        return $this->hasOne(WeightRecord::class, 'pet_id')->latestOfMany('recorded_at');
    }

    /** @return HasMany<Appointment, $this> */
    public function appointments(): HasMany
    {
        return $this->hasMany(Appointment::class, 'pet_id');
    }

    /** @return HasMany<Reminder, $this> */
    public function reminders(): HasMany
    {
        return $this->hasMany(Reminder::class, 'pet_id');
    }

    public function isActive(): bool
    {
        return $this->status === PetStatus::ACTIVE;
    }

    public function speciesLabel(): string
    {
        return $this->species === Species::OTHER && $this->species_other
            ? $this->species_other
            : __('owners.species.'.$this->species->value);
    }

    /** "3 yrs 2 mos", "5 mos", "2 wks" (prefixed with ~ when the birth date is estimated). */
    public function ageLabel(?CarbonInterface $on = null): ?string
    {
        if ($this->date_of_birth === null) {
            return null;
        }

        $diff = $this->date_of_birth->diff($on ?? now());
        $label = match (true) {
            $diff->y > 0 => trans_choice('owners.age.years', $diff->y, ['count' => $diff->y])
                .($diff->m > 0 && $diff->y < 5 ? ' '.trans_choice('owners.age.months', $diff->m, ['count' => $diff->m]) : ''),
            $diff->m > 0 => trans_choice('owners.age.months', $diff->m, ['count' => $diff->m]),
            default => trans_choice('owners.age.weeks', intdiv((int) $diff->days, 7), ['count' => intdiv((int) $diff->days, 7)]),
        };

        return ($this->date_of_birth_estimated ? '~' : '').$label;
    }
}
