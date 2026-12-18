<?php

namespace App\Exceptions;

use LogicException;

class AppendOnlyViolation extends LogicException
{
    public function __construct(string $table)
    {
        parent::__construct("{$table} is append-only: rows cannot be updated or deleted.");
    }
}
