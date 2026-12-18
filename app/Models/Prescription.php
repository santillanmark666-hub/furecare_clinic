<?php

namespace App\Models;

use App\Models\Concerns\Archivable;
use App\Models\Concerns\RecordsAuthor;
use App\Models\Scopes\BranchScope;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Table prescriptions (SPEC section 5).
 *
 * @property string $id
 */
class Prescription extends Model
{
    use Archivable, HasUlids, RecordsAuthor;

    protected $table = 'prescriptions';

    /** @var list<string> */
    protected $guarded = ['id', 'created_by', 'updated_by'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'weight_used_kg' => 'decimal:3',
            'suggested_dose' => 'decimal:4',
            'dose' => 'decimal:4',
            'duration_days' => 'integer',
            'quantity' => 'decimal:3',
            'dispensed_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Visit, $this> */
    public function visit(): BelongsTo
    {
        return $this->belongsTo(Visit::class, 'visit_id');
    }

    /** @return BelongsTo<Pet, $this> */
    public function pet(): BelongsTo
    {
        return $this->belongsTo(Pet::class, 'pet_id');
    }

    /** @return BelongsTo<User, $this> */
    public function vet(): BelongsTo
    {
        return $this->belongsTo(User::class, 'vet_id');
    }

    /** @return BelongsTo<InventoryItem, $this> */
    public function item(): BelongsTo
    {
        // A prescription always shows its drug, even when the visit is opened from another branch.
        return $this->belongsTo(InventoryItem::class, 'item_id')->withoutGlobalScope(BranchScope::class);
    }

    /** @return BelongsTo<User, $this> */
    public function dispensedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'dispensed_by_id');
    }
}
