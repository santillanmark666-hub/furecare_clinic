<?php

namespace App\Models;

use App\Enums\CareKind;
use App\Enums\Species;
use App\Models\Concerns\Archivable;
use App\Models\Concerns\RecordsAuthor;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Table vaccine_products (SPEC section 5).
 *
 * @property string $id
 */
class VaccineProduct extends Model
{
    use Archivable, HasUlids, RecordsAuthor;

    protected $table = 'vaccine_products';

    /** @var list<string> */
    protected $guarded = ['id', 'created_by', 'updated_by'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'species' => Species::class,
            'kind' => CareKind::class,
            'default_interval_days' => 'integer',
        ];
    }

    /** @return BelongsTo<InventoryItem, $this> */
    public function inventoryItem(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class, 'inventory_item_id');
    }
}
