<?php

namespace App\Models;

use App\Enums\AbnormalFlag;
use App\Models\Concerns\Archivable;
use App\Models\Concerns\RecordsAuthor;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Table lab_results (SPEC section 5).
 *
 * @property string $id
 */
class LabResult extends Model
{
    use Archivable, HasUlids, RecordsAuthor;

    protected $table = 'lab_results';

    /** @var list<string> */
    protected $guarded = ['id', 'created_by', 'updated_by'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'reference_low' => 'decimal:4',
            'reference_high' => 'decimal:4',
            'abnormal' => AbnormalFlag::class,
        ];
    }

    /** @return BelongsTo<LabPanel, $this> */
    public function panel(): BelongsTo
    {
        return $this->belongsTo(LabPanel::class, 'panel_id');
    }

    /** @return BelongsTo<Visit, $this> */
    public function visit(): BelongsTo
    {
        return $this->belongsTo(Visit::class, 'visit_id');
    }
}
