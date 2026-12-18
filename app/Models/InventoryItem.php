<?php

namespace App\Models;

use App\Enums\InventoryCategory;
use App\Models\Concerns\Archivable;
use App\Models\Concerns\BranchOwned;
use App\Models\Concerns\RecordsAuthor;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Table inventory_items (SPEC section 5).
 *
 * @property string $id
 */
class InventoryItem extends Model
{
    use Archivable, BranchOwned, HasUlids, RecordsAuthor;

    protected $table = 'inventory_items';

    /** @var list<string> */
    protected $guarded = ['id', 'created_by', 'updated_by'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'category' => InventoryCategory::class,
            'strength_value' => 'decimal:4',
            'dose_mg_per_kg_min' => 'decimal:4',
            'dose_mg_per_kg_max' => 'decimal:4',
            'cost_price' => 'integer',
            'selling_price' => 'integer',
            'reorder_level' => 'decimal:3',
            'is_controlled' => 'boolean',
            'active' => 'boolean',
        ];
    }

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'branch_id');
    }

    /** @return HasMany<StockBatch, $this> */
    public function batches(): HasMany
    {
        return $this->hasMany(StockBatch::class, 'item_id');
    }

    /** @return HasMany<StockMovement, $this> */
    public function movements(): HasMany
    {
        return $this->hasMany(StockMovement::class, 'item_id');
    }
}
