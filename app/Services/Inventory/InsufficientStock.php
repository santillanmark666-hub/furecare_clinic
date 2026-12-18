<?php

namespace App\Services\Inventory;

use RuntimeException;

/** Not enough usable stock (unexpired batches) for a dispense or adjustment. */
final class InsufficientStock extends RuntimeException
{
    public function __construct(public readonly string $itemName, public readonly string $needed, public readonly string $available)
    {
        parent::__construct(__('inventory.insufficient', ['item' => $itemName, 'needed' => $needed, 'available' => $available]));
    }
}
