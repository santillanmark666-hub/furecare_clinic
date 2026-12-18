<?php

namespace App\Models;

use App\Models\Concerns\AppendOnly;
use App\Models\Concerns\RecordsAuthor;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Table visit_addenda (SPEC section 5).
 *
 * @property string $id
 */
class VisitAddendum extends Model
{
    use AppendOnly, HasUlids, RecordsAuthor;

    protected $table = 'visit_addenda';

    /** @var list<string> */
    protected $guarded = ['id', 'created_by', 'updated_by'];

    /** @return BelongsTo<Visit, $this> */
    public function visit(): BelongsTo
    {
        return $this->belongsTo(Visit::class, 'visit_id');
    }

    /** @return BelongsTo<User, $this> */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }
}
