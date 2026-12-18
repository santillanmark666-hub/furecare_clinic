<?php

namespace App\Support;

use App\Enums\AccessAction;
use App\Models\AccessLog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/** Filters for the access log screen and its CSV export (SPEC 6.8). */
final readonly class AccessLogFilters
{
    public function __construct(
        public ?string $userId = null,
        public ?string $action = null,
        public ?string $from = null,
        public ?string $to = null,
        public ?string $ownerId = null,
        public ?string $entityType = null,
        public ?string $entityId = null,
    ) {}

    /** @param  array<string, mixed>  $input */
    public static function fromArray(array $input): self
    {
        $get = fn (string $key): ?string => isset($input[$key]) && is_string($input[$key]) && trim($input[$key]) !== ''
            ? trim($input[$key])
            : null;

        return new self(
            $get('user'), $get('action'), $get('from'), $get('to'),
            $get('owner'), $get('type'), $get('record'),
        );
    }

    /** @return array<string, string> */
    public function toQuery(): array
    {
        return array_filter([
            'user' => $this->userId, 'action' => $this->action, 'from' => $this->from, 'to' => $this->to,
            'owner' => $this->ownerId, 'type' => $this->entityType, 'record' => $this->entityId,
        ], fn ($v) => $v !== null);
    }

    /** @return Builder<AccessLog> */
    public function query(): Builder
    {
        $query = AccessLog::query()->with('user:id,name')->orderByDesc('seq');

        if ($this->userId !== null) {
            $query->where('user_id', $this->userId);
        }
        if ($this->action !== null && AccessAction::tryFrom($this->action) !== null) {
            $query->where('action', $this->action);
        }
        if ($this->from !== null && strtotime($this->from) !== false) {
            $query->where('at', '>=', Carbon::parse($this->from)->startOfDay());
        }
        if ($this->to !== null && strtotime($this->to) !== false) {
            $query->where('at', '<=', Carbon::parse($this->to)->endOfDay());
        }
        if ($this->ownerId !== null) {
            $query->where('owner_id', $this->ownerId);
        }
        if ($this->entityType !== null) {
            $query->where('entity_type', $this->entityType);
        }
        if ($this->entityId !== null) {
            $query->where('entity_id', $this->entityId);
        }

        return $query;
    }
}
