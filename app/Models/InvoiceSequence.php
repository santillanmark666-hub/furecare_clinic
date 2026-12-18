<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * Yearly invoice counter per branch, locked FOR UPDATE when a number is issued (Milestone 6).
 *
 * @property string $id
 */
class InvoiceSequence extends Model
{
    use HasUlids;

    protected $table = 'invoice_sequences';

    /** @var list<string> */
    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['year' => 'integer', 'last_number' => 'integer'];
    }
}
