<?php

namespace App\Services;

use App\Enums\AccessAction;
use App\Models\AccessLog;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The one place that writes the access log (SPEC 5, 6.8).
 * Called from the LogAccess middleware, Livewire components, controllers and auth listeners.
 *
 * Each row stores the hash of the row before it, so editing or removing a row
 * breaks the chain, which php artisan accesslog:verify reports. Appends are
 * serialised by locking the single access_log_heads row.
 */
class AccessLogger
{
    public const GENESIS_HASH = '0000000000000000000000000000000000000000000000000000000000000000';

    public function __construct(private readonly Request $request) {}

    /**
     * @param  Model|string|null  $entity  a model, or an entity type name such as "Owner"
     * @param  array<string, mixed>  $details  never put personal data or message contents here
     */
    public function log(
        AccessAction $action,
        Model|string|null $entity = null,
        ?string $entityId = null,
        ?string $ownerId = null,
        array $details = [],
        ?User $user = null,
    ): AccessLog {
        $user ??= Auth::user() instanceof User ? Auth::user() : null;

        [$entityType, $entityId] = $this->describe($entity, $entityId);
        $ownerId ??= $this->ownerIdFrom($entity);

        return DB::transaction(function () use ($action, $entityType, $entityId, $ownerId, $details, $user): AccessLog {
            /** @var object{last_seq: int|string, last_hash: string} $head */
            $head = DB::table('access_log_heads')->where('id', 1)->lockForUpdate()->first();

            $row = [
                'id' => (string) Str::ulid(),
                'seq' => (int) $head->last_seq + 1,
                'user_id' => $user?->id,
                'role' => $user?->role->value,
                'action' => $action->value,
                'entity_type' => $entityType,
                'entity_id' => $entityId,
                'owner_id' => $ownerId,
                'at' => Carbon::now()->format('Y-m-d H:i:s.u'),
                'ip_address' => $this->request->ip(),
                'user_agent' => Str::limit((string) $this->request->userAgent(), 490, ''),
                'details' => $details === [] ? null : json_encode($details, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                'previous_hash' => $head->last_hash,
            ];
            $row['row_hash'] = self::hashRow($row);

            DB::table('access_logs')->insert($row);
            DB::table('access_log_heads')->where('id', 1)->update([
                'last_seq' => $row['seq'],
                'last_hash' => $row['row_hash'],
            ]);

            return AccessLog::query()->findOrFail($row['id']);
        });
    }

    /**
     * The hash covers every stored field except the hash itself.
     *
     * @param  array<string, mixed>  $row  raw column values as stored
     */
    public static function hashRow(array $row): string
    {
        $at = $row['at'] instanceof \DateTimeInterface
            ? $row['at']->format('Y-m-d H:i:s.u')
            : Carbon::parse((string) $row['at'])->format('Y-m-d H:i:s.u');

        $details = $row['details'];
        if (is_string($details)) {
            $details = json_decode($details, true);
        }

        $canonical = json_encode([
            (string) $row['id'],
            (int) $row['seq'],
            $row['user_id'],
            $row['role'],
            $row['action'],
            $row['entity_type'],
            $row['entity_id'],
            $row['owner_id'],
            $at,
            $row['ip_address'],
            $row['user_agent'],
            $details === null ? null : self::sortKeys($details),
            (string) $row['previous_hash'],
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        return hash('sha256', $canonical);
    }

    /**
     * @param  array<mixed>  $value
     * @return array<mixed>
     */
    private static function sortKeys(array $value): array
    {
        ksort($value);
        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = self::sortKeys($item);
            }
        }

        return $value;
    }

    /** @return array{0: string|null, 1: string|null} */
    private function describe(Model|string|null $entity, ?string $entityId): array
    {
        if ($entity instanceof Model) {
            $key = $entity->getKey();

            return [class_basename($entity), is_scalar($key) ? (string) $key : $entityId];
        }

        return [$entity, $entityId];
    }

    private function ownerIdFrom(Model|string|null $entity): ?string
    {
        if (! $entity instanceof Model) {
            return null;
        }

        if (class_basename($entity) === 'Owner') {
            $key = $entity->getKey();

            return is_scalar($key) ? (string) $key : null;
        }

        $ownerId = $entity->getAttribute('owner_id');

        return is_string($ownerId) ? $ownerId : null;
    }
}
