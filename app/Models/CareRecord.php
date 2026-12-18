<?php

namespace App\Models;

use App\Enums\CareKind;
use App\Models\Concerns\Archivable;
use App\Models\Concerns\RecordsAuthor;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Table care_records (SPEC section 5).
 *
 * @property string $id
 */
class CareRecord extends Model
{
    use Archivable, HasUlids, RecordsAuthor;

    protected $table = 'care_records';

    /** @var list<string> */
    protected $guarded = ['id', 'created_by', 'updated_by'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'kind' => CareKind::class,
            'expiry_date' => 'date',
            'given_at' => 'date',
            'next_due_date' => 'date',
            'no_follow_up' => 'boolean',
        ];
    }

    /** @return BelongsTo<Pet, $this> */
    public function pet(): BelongsTo
    {
        return $this->belongsTo(Pet::class, 'pet_id');
    }

    /** @return BelongsTo<Visit, $this> */
    public function visit(): BelongsTo
    {
        return $this->belongsTo(Visit::class, 'visit_id');
    }

    /** @return BelongsTo<VaccineProduct, $this> */
    public function vaccineProduct(): BelongsTo
    {
        return $this->belongsTo(VaccineProduct::class, 'vaccine_product_id');
    }

    /** @return BelongsTo<User, $this> */
    public function givenBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'given_by_id');
    }
}
