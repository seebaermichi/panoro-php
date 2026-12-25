<?php

namespace Panoro;

/**
 * What one push did: rows sent, rows left out for their name, and requests made.
 */
final readonly class PushResult
{
    public function __construct(
        public int $sent,
        public int $skipped,
        public int $blocks,
    ) {}
}
