<?php

namespace App\Models;

use App\Models\Concerns\RecordsAuthor;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Opening hours of a branch for one day of the week (1 = Monday … 7 = Sunday).
 *
 * @property string $id
 * @property string $branch_id
 * @property int $day_of_week
 * @property bool $closed
 * @property string|null $opens_at
 * @property string|null $closes_at
 * @property string|null $note
 */
class BranchHour extends Model
{
    use HasUlids, RecordsAuthor;

    protected $table = 'branch_hours';

    /** @var list<string> */
    protected $guarded = ['id', 'created_by', 'updated_by'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'day_of_week' => 'integer',
            'closed' => 'boolean',
        ];
    }

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'branch_id');
    }
}
