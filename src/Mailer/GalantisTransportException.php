<?php

declare(strict_types=1);

namespace Galantis\Mailer;

use Galantis\GalantisError;
use Symfony\Component\Mailer\Exception\TransportException;

/**
 * A mail Galantis did not take because nobody answered, because it had too many calls or because it was out of
 * order. For Symfony and Laravel this is an error of the transport: a list of mailers goes on with the next one.
 * `getPrevious()` is the `GalantisError` behind it. See `GalantisMailException` for every other reason.
 */
final class GalantisTransportException extends TransportException
{
    /** @internal `GalantisMailException::of()` makes it. */
    public function __construct(string $message, GalantisError $previous)
    {
        parent::__construct($message, 0, $previous);
        // Where no mailer of a list took the mail, the list shows this alone.
        $this->appendDebug($message);
    }
}
