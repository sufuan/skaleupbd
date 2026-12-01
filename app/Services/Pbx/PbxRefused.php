<?php

namespace App\Services\Pbx;

use RuntimeException;

/** A business-rule refusal that is safe and useful to show to the seller. */
class PbxRefused extends RuntimeException
{
    public function __construct(public readonly string $reason, string $message, public readonly int $status = 422)
    {
        parent::__construct($message);
    }
}
