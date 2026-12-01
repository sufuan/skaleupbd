<?php

namespace App\Services\Pbx;

use RuntimeException;

/** The calling engine on the VPS could not be reached or refused a command. */
class BridgeError extends RuntimeException
{
}
