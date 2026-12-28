<?php

declare(strict_types=1);

namespace Galantis\Mailer;

use Symfony\Component\Messenger\Exception\UnrecoverableExceptionInterface;

// Messenger does not try a message again after an error with its interface. An app without Messenger has none.
if (interface_exists(UnrecoverableExceptionInterface::class)) {
    /** @internal What a queue must not try again. */
    interface Unrecoverable extends UnrecoverableExceptionInterface {}
} else {
    /** @internal What a queue must not try again. */
    interface Unrecoverable extends \Throwable {}
}
