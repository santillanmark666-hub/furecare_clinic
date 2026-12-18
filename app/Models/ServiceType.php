<?php

namespace App\Models;

use App\Enums\ServiceCategory;
use App\Models\Concerns\Archivable;
use App\Models\Concerns\RecordsAuthor;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * Table service_types (SPEC section 5).
 *
 * @property string $id
 */
class ServiceType extends Model
{
    use Archivable, HasUlids, RecordsAuthor;

    protected $table = 'service_types';

    /** @var list<string> */
    protected $guarded = ['id', 'created_by', 'updated_by'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'category' => ServiceCategory::class,
            'default_duration_minutes' => 'integer',
            'price' => 'integer',
            'active' => 'boolean',
            'show_on_website' => 'boolean',
            'website_sort' => 'integer',
        ];
    }
}
