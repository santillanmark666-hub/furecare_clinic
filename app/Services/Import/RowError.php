<?php

namespace App\Services\Import;

use RuntimeException;

/** One row that cannot be imported. The message never contains the row's data. */
final class RowError extends RuntimeException
{
    public function __construct(string $message, public readonly bool $orphan = false)
    {
        parent::__construct($message);
    }
}
