<?php

namespace App\Models;

use App\Enums\VisitStatus;
use App\Models\Concerns\Archivable;
use App\Models\Concerns\RecordsAuthor;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Table visits (SPEC section 5).
 *
 * @property string $id
 */
class Visit extends Model
{
    use Archivable, HasUlids, RecordsAuthor;

    protected $table = 'visits';

    /** @var list<string> */
    protected $guarded = ['id', 'created_by', 'updated_by'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'weight_kg' => 'decimal:3',
            'temperature_c' => 'decimal:1',
            'heart_rate' => 'integer',
            'respiratory_rate' => 'integer',
            'follow_up_date' => 'date',
            'status' => VisitStatus::class,
            'signed_at' => 'datetime',
            'imported' => 'boolean',
        ];
    }

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'branch_id');
    }

    /** @return BelongsTo<Pet, $this> */
    public function pet(): BelongsTo
    {
        return $this->belongsTo(Pet::class, 'pet_id');
    }

    /** @return BelongsTo<Appointment, $this> */
    public function appointment(): BelongsTo
    {
        return $this->belongsTo(Appointment::class, 'appointment_id');
    }

    /** @return BelongsTo<User, $this> */
    public function vet(): BelongsTo
    {
        return $this->belongsTo(User::class, 'vet_id');
    }

    /** @return BelongsTo<User, $this> */
    public function signedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'signed_by_id');
    }

    /** @return HasMany<Diagnosis, $this> */
    public function diagnoses(): HasMany
    {
        return $this->hasMany(Diagnosis::class, 'visit_id');
    }

    /** @return HasMany<ProcedureDone, $this> */
    public function procedures(): HasMany
    {
        return $this->hasMany(ProcedureDone::class, 'visit_id');
    }

    /** @return HasMany<VisitAddendum, $this> */
    public function addenda(): HasMany
    {
        return $this->hasMany(VisitAddendum::class, 'visit_id');
    }

    /** @return HasMany<LabPanel, $this> */
    public function labPanels(): HasMany
    {
        return $this->hasMany(LabPanel::class, 'visit_id');
    }

    /** @return HasMany<CareRecord, $this> */
    public function careRecords(): HasMany
    {
        return $this->hasMany(CareRecord::class, 'visit_id');
    }

    /** @return HasMany<Prescription, $this> */
    public function prescriptions(): HasMany
    {
        return $this->hasMany(Prescription::class, 'visit_id');
    }

    /** @return HasMany<Attachment, $this> */
    public function attachments(): HasMany
    {
        return $this->hasMany(Attachment::class, 'visit_id');
    }
}
