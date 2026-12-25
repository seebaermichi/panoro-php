<?php

namespace Panoro\Exceptions;

use RuntimeException;

/**
 * A request to Panoro failed for good: it was rejected, throttled too often, or never arrived.
 *
 * The message never contains the project token.
 */
class PanoroRequestFailed extends RuntimeException
{
    /**
     * @param  int|null  $status  the HTTP status, or null when no response arrived
     */
    public function __construct(string $message, public readonly ?int $status = null)
    {
        parent::__construct($message);
    }
}
