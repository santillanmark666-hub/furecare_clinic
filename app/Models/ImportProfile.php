<?php

namespace App\Models;

use App\Models\Concerns\RecordsAuthor;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * Saved column mapping so a fresh export from the old system can be re-imported (SPEC 6.9).
 *
 * @property string $id
 * @property string $name
 * @property array<string, mixed> $mapping
 */
class ImportProfile extends Model
{
    use HasUlids, RecordsAuthor;

    protected $table = 'import_profiles';

    /** @var list<string> */
    protected $guarded = ['id', 'created_by', 'updated_by'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['mapping' => 'array'];
    }
}
