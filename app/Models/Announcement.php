<?php

namespace App\Models;

use App\Models\Concerns\Archivable;
use App\Models\Concerns\RecordsAuthor;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A public notice for clients, such as a holiday closure (shown on the clinic website and in the owner portal).
 * Public content only: never put personal data in an announcement.
 *
 * @property string $id
 * @property string|null $branch_id
 * @property string $kind
 * @property string $title
 * @property string|null $body
 * @property string|null $image_path
 * @property string|null $image_mime
 * @property string|null $image_alt
 * @property CarbonImmutable|null $show_from
 * @property CarbonImmutable|null $show_until
 * @property bool $pinned
 * @property bool $published
 */
class Announcement extends Model
{
    use Archivable, HasUlids, RecordsAuthor;

    public const KINDS = ['INFO', 'CLOSURE', 'PROMO'];

    protected $table = 'announcements';

    /** @var list<string> */
    protected $guarded = ['id', 'created_by', 'updated_by'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['show_from' => 'date', 'show_until' => 'date', 'pinned' => 'boolean', 'published' => 'boolean'];
    }

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /**
     * Announcements clients can see today: published and inside their date window.
     *
     * @param  Builder<Announcement>  $query
     * @return Builder<Announcement>
     */
    public function scopeVisibleNow(Builder $query): Builder
    {
        return $query->where('published', true)
            ->where(fn ($q) => $q->whereNull('show_from')->orWhereDate('show_from', '<=', today()))
            ->where(fn ($q) => $q->whereNull('show_until')->orWhereDate('show_until', '>=', today()))
            ->orderByDesc('pinned')->orderByDesc('created_at');
    }

    public function isVisibleNow(): bool
    {
        return $this->published && ($this->show_from === null || $this->show_from->lte(today())) && ($this->show_until === null || $this->show_until->gte(today()));
    }
}
