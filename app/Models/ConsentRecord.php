<?php

namespace App\Models;

use App\Enums\ConsentMethod;
use App\Enums\ConsentType;
use App\Models\Concerns\Archivable;
use App\Models\Concerns\RecordsAuthor;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Table consent_records (SPEC section 5).
 *
 * @property string $id
 */
class ConsentRecord extends Model
{
    use Archivable, HasUlids, RecordsAuthor;

    protected $table = 'consent_records';

    /** @var list<string> */
    protected $guarded = ['id', 'created_by', 'updated_by'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'type' => ConsentType::class,
            'given' => 'boolean',
            'recorded_at' => 'datetime',
            'method' => ConsentMethod::class,
        ];
    }

    /** @return BelongsTo<Owner, $this> */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(Owner::class, 'owner_id');
    }

    /** @return BelongsTo<User, $this> */
    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by_id');
    }
}
