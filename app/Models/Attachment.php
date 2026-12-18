<?php

namespace App\Models;

use App\Enums\AttachmentType;
use App\Models\Concerns\Archivable;
use App\Models\Concerns\RecordsAuthor;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Table attachments (SPEC section 5).
 *
 * @property string $id
 */
class Attachment extends Model
{
    use Archivable, HasUlids, RecordsAuthor;

    protected $table = 'attachments';

    /** @var list<string> */
    protected $guarded = ['id', 'created_by', 'updated_by'];

    /** @var list<string> */
    protected $hidden = ['path'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'type' => AttachmentType::class,
            'document_date' => 'date',
            'size_bytes' => 'integer',
            'encrypted' => 'boolean',
        ];
    }

    /** @return BelongsTo<Pet, $this> */
    public function pet(): BelongsTo
    {
        return $this->belongsTo(Pet::class, 'pet_id');
    }

    /** @return BelongsTo<Owner, $this> */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(Owner::class, 'owner_id');
    }

    /** @return BelongsTo<Visit, $this> */
    public function visit(): BelongsTo
    {
        return $this->belongsTo(Visit::class, 'visit_id');
    }

    /** @return BelongsTo<LabPanel, $this> */
    public function labPanel(): BelongsTo
    {
        return $this->belongsTo(LabPanel::class, 'lab_panel_id');
    }

    /** @return BelongsTo<User, $this> */
    public function uploadedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by_id');
    }
}
