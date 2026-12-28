<?php

declare(strict_types=1);

namespace Galantis\Internal;

/** A request that got no whole answer. */
final class Lost extends \Exception
{
    /**
     * @param  string|null  $reason  what went wrong, in words that hold nothing of the call
     * @param  bool  $arrived  whether the API may have read the request
     */
    public function __construct(
        public readonly ?string $reason,
        public readonly bool $timedOut = false,
        public readonly bool $arrived = true,
    ) {
        parent::__construct();
    }
}
