<?php

namespace App\Models;

use App\Enums\Species;
use App\Models\Concerns\Archivable;
use App\Models\Concerns\RecordsAuthor;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * Table lab_panel_templates (SPEC section 5).
 *
 * @property string $id
 */
class LabPanelTemplate extends Model
{
    use Archivable, HasUlids, RecordsAuthor;

    protected $table = 'lab_panel_templates';

    /** @var list<string> */
    protected $guarded = ['id', 'created_by', 'updated_by'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'species' => Species::class,
            'analytes' => 'array',
            'price' => 'integer',
            'active' => 'boolean',
        ];
    }
}
