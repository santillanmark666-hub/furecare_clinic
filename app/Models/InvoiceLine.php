<?php

namespace App\Models;

use App\Enums\InvoiceLineSource;
use App\Models\Concerns\Archivable;
use App\Models\Concerns\RecordsAuthor;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Table invoice_lines (SPEC section 5).
 *
 * @property string $id
 */
class InvoiceLine extends Model
{
    use Archivable, HasUlids, RecordsAuthor;

    protected $table = 'invoice_lines';

    /** @var list<string> */
    protected $guarded = ['id', 'created_by', 'updated_by'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'source_type' => InvoiceLineSource::class,
            'quantity' => 'decimal:3',
            'unit_price' => 'integer',
            'discount' => 'integer',
            'line_total' => 'integer',
            'stock_deducted' => 'boolean',
        ];
    }

    /** @return BelongsTo<InventoryItem, $this> */
    public function item(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class, 'item_id');
    }

    /** @return BelongsTo<Invoice, $this> */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class, 'invoice_id');
    }

    /** @return BelongsTo<Pet, $this> */
    public function pet(): BelongsTo
    {
        return $this->belongsTo(Pet::class, 'pet_id');
    }
}
