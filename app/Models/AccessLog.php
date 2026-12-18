<?php

namespace App\Models;

use App\Enums\AccessAction;
use App\Enums\Role;
use App\Models\Concerns\AppendOnly;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Who saw or changed what (SPEC 5, 6.8). Written only through App\Services\AccessLogger.
 *
 * @property string $id
 * @property int $seq
 * @property string|null $user_id
 * @property Role|null $role
 * @property AccessAction $action
 * @property string|null $entity_type
 * @property string|null $entity_id
 * @property string|null $owner_id
 * @property CarbonImmutable $at
 * @property string|null $ip_address
 * @property string|null $user_agent
 * @property array<string, mixed>|null $details
 * @property string $previous_hash
 * @property string $row_hash
 */
class AccessLog extends Model
{
    use AppendOnly, HasUlids;

    public $timestamps = false;

    protected $table = 'access_logs';

    /** @var list<string> */
    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'seq' => 'integer',
            'role' => Role::class,
            'action' => AccessAction::class,
            'at' => 'datetime',
            'details' => 'array',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
