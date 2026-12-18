<?php

namespace App\Models;

use App\Enums\InvoiceStatus;
use App\Models\Concerns\Archivable;
use App\Models\Concerns\BranchOwned;
use App\Models\Concerns\RecordsAuthor;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Table invoices (SPEC section 5).
 *
 * @property string $id
 * @property string|null $legacy_id
 */
class Invoice extends Model
{
    use Archivable, BranchOwned, HasUlids, RecordsAuthor;

    protected $table = 'invoices';

    /** @var list<string> */
    protected $guarded = ['id', 'created_by', 'updated_by'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'issued_at' => 'datetime',
            'subtotal' => 'integer',
            'discount_total' => 'integer',
            'vat_amount' => 'integer',
            'total' => 'integer',
            'amount_paid' => 'integer',
            'balance' => 'integer',
            'status' => InvoiceStatus::class,
            'imported' => 'boolean',
        ];
    }

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'branch_id');
    }

    /** @return BelongsTo<Owner, $this> */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(Owner::class, 'owner_id');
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

    /** @return BelongsTo<User, $this> */
    public function voidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'voided_by_id');
    }

    /** @return HasMany<InvoiceLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(InvoiceLine::class, 'invoice_id');
    }

    /** @return HasMany<Payment, $this> */
    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class, 'invoice_id');
    }

    /** @return HasMany<DiscountApproval, $this> */
    public function discountApprovals(): HasMany
    {
        return $this->hasMany(DiscountApproval::class, 'invoice_id');
    }
}
