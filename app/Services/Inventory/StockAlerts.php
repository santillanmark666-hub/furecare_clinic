<?php

namespace App\Services\Inventory;

use App\Models\InventoryItem;
use App\Models\StockBatch;
use App\Support\CurrentClinic;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Items below their reorder level and batches expiring within 60 days (SPEC 6.6).
 * The daily command stores a snapshot for the dashboard; the inventory page shows
 * the live list.
 */
final class StockAlerts
{
    public const EXPIRY_DAYS = 60;

    public const CACHE_KEY = 'inventory.alerts';

    public function __construct(private readonly CurrentClinic $clinic) {}

    /** Each branch has its own snapshot. */
    public static function cacheKey(string $branchId): string
    {
        return self::CACHE_KEY.'.'.$branchId;
    }

    /** @return Collection<int, InventoryItem> with on_hand attribute */
    public function lowStock(): Collection
    {
        $totals = StockBatch::query()
            ->select('item_id', DB::raw('SUM(quantity_on_hand) as on_hand'))
            ->groupBy('item_id');

        return InventoryItem::query()
            ->where('inventory_items.branch_id', $this->clinic->branch()->id)
            ->where('active', true)
            ->where('reorder_level', '>', 0)
            ->leftJoinSub($totals, 't', 't.item_id', '=', 'inventory_items.id')
            ->whereRaw('COALESCE(t.on_hand, 0) <= inventory_items.reorder_level')
            ->orderBy('name')
            ->get(['inventory_items.*', DB::raw('COALESCE(t.on_hand, 0) as on_hand')]);
    }

    /** @return Collection<int, StockBatch> */
    public function expiringSoon(): Collection
    {
        return StockBatch::query()
            ->with('item')
            ->where('quantity_on_hand', '>', 0)
            ->whereNotNull('expiry_date')
            ->whereDate('expiry_date', '<=', today()->addDays(self::EXPIRY_DAYS))
            ->whereHas('item', fn ($q) => $q->where('active', true)->where('inventory_items.branch_id', $this->clinic->branch()->id))
            ->orderBy('expiry_date')
            ->get();
    }

    /** @return array{low: int, expiring: int, expired: int, checked_at: string} */
    public function snapshot(): array
    {
        $expiring = $this->expiringSoon();
        $data = [
            'low' => $this->lowStock()->count(),
            'expiring' => $expiring->filter(fn (StockBatch $b) => $b->expiry_date !== null && $b->expiry_date->gte(today()))->count(),
            'expired' => $expiring->filter(fn (StockBatch $b) => $b->expiry_date !== null && $b->expiry_date->lt(today()))->count(),
            'checked_at' => now()->toIso8601String(),
        ];
        Cache::forever(self::cacheKey($this->clinic->branch()->id), $data);

        return $data;
    }
}
