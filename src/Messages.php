<?php

declare(strict_types=1);

namespace Galantis;

use Galantis\Api\MessagesCalls;
use Galantis\Api\SentMessage;
use Galantis\Internal\Failure;
use Galantis\Internal\Operation;
use Galantis\Internal\Options;

/**
 * The calls about messages, and what a program does with them beside a call.
 *
 * A refused message is an answer and no error: its `status` is `refused` and its `decision` says why.
 * Without a key a message to a test recipient is answered by the package itself, and its `simulated` is
 * true.
 */
final class Messages extends MessagesCalls
{
    /** The words after which nothing more is decided about a message. A word we do not know is no end. */
    private const ENDED = ['delivered', 'read', 'failed', 'refused', 'canceled'];

    /**
     * Wait until a message is delivered, read, failed, refused or canceled, and read it then. After a
     * minute, or the `timeout` you give in seconds, it fails with the code `wait_timed_out`. It reads at
     * once and then slower and slower.
     *
     * @param  array{timeout?: int|float}  $options
     */
    public function wait(string $id, array $options = []): SentMessage
    {
        $timeout = (float) (Options::checked($options, ['timeout'])['timeout'] ?? 60);
        $clock = $this->client->clock;
        $until = $clock->now() + $timeout;
        $status = null;
        try {
            for ($pause = 1.0; ; $pause = min(5.0, $pause * 1.5)) {
                $message = $this->client->call(Operation::of('showMessageTimeline'), [$id], until: $until)->message;
                $status = $message->status;
                if (in_array($status, self::ENDED, true)) {
                    return $message;
                }
                $clock->sleep(min($pause, $until - $clock->now()));
            }
        } catch (GalantisError $error) {
            // With the last word that was read, and not with the message: that names the person.
            throw $clock->now() >= $until ? Failure::waitTimedOut($status, $timeout) : $error;
        }
    }
}
