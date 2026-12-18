<?php

namespace App\Models;

use App\Models\Concerns\Archivable;
use App\Models\Concerns\RecordsAuthor;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Table branches (SPEC section 5).
 *
 * @property string $id
 */
class Branch extends Model
{
    use Archivable, HasUlids, RecordsAuthor;

    protected $table = 'branches';

    /** @var list<string> */
    protected $guarded = ['id', 'created_by', 'updated_by'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'active' => 'boolean',
        ];
    }

    /** @return HasOne<ClinicSettings, $this> */
    public function settings(): HasOne
    {
        return $this->hasOne(ClinicSettings::class, 'branch_id');
    }

    /** @return HasMany<BranchHour, $this> */
    public function hours(): HasMany
    {
        return $this->hasMany(BranchHour::class, 'branch_id')->orderBy('day_of_week');
    }
}
