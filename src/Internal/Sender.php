<?php

declare(strict_types=1);

namespace Galantis\Internal;

use Galantis\GalantisError;

/** Sends a call, and sends it again after a failure that can pass. */
final readonly class Sender
{
    private const FIRST_PAUSE = 0.5;

    private const LONGEST_PAUSE = 8.0;

    /** The most seconds a call waits because an answer asks it. */
    private const LONGEST_ASKED = 60;

    public function __construct(
        private Transport $transport,
        private Clock $clock,
        private float $timeout,
        private int $maxRetries,
    ) {}

    /**
     * The answer of a call, or a GalantisError once no attempt is left.
     *
     * @param  float|null  $until  the time of the clock at which a wait gives up
     */
    public function send(Operation $operation, #[\SensitiveParameter] Request $request, ?float $timeout, ?float $until): mixed
    {
        $once = $operation->method !== 'GET' && $operation->idempotency === 'none';
        $key = $request->headers['Idempotency-Key'] ?? null;
        for ($made = 0; ; $made++) {
            $left = $until === null ? INF : $until - $this->clock->now();
            $arrived = true;
            try {
                if ($left <= 0) {
                    throw new Lost(null, timedOut: true);
                }

                return self::answer($operation, $this->transport->exchange($request, min($timeout ?? $this->timeout, $left)));
            } catch (Lost $lost) {
                $error = $lost->timedOut ? Failure::timedOut($timeout ?? $this->timeout) : Failure::connectionFailed($lost->reason);
                $again = $left > 0;
                $arrived = $lost->arrived;
            } catch (GalantisError $error) {
                $again = Failure::canPass($error);
            }
            $pause = $again && ! ($once && $arrived) ? $this->pause($made, $error) : null;
            if ($pause === null) {
                throw $key === null ? $error : Failure::keyed($error, $key);
            }
            // What is left now: the attempt took a part of it.
            $this->clock->sleep($until === null ? $pause : min($pause, $until - $this->clock->now()));
        }
    }

    /** How long to wait after so many retries, or null where no further one is made. */
    private function pause(int $made, GalantisError $error): ?float
    {
        if ($made >= $this->maxRetries) {
            return null;
        }
        if ($error->retryAfter !== null) {
            return $error->retryAfter > self::LONGEST_ASKED ? null : (float) $error->retryAfter;
        }

        // A part of it by chance, so that many clients do not all come back at once.
        return min(self::LONGEST_PAUSE, self::FIRST_PAUSE * 2 ** min($made, 9)) * (0.5 + $this->clock->random() / 2);
    }

    private static function answer(Operation $operation, #[\SensitiveParameter] Reply $reply): mixed
    {
        if ($reply->status >= 300 && $reply->status < 400) {
            throw Failure::answerUnreadable('The address answered with a redirect, and none is followed.', $reply);
        }
        if ($reply->body === null) {
            throw Failure::answerUnreadable('The answer is larger than any of the API.', $reply);
        }
        if ($reply->status < 200 || $reply->status > 299) {
            throw Failure::ofApi($reply);
        }
        if ($reply->status === 204 && $operation->answer === null) {
            return null;
        }
        $answer = json_decode($reply->body);
        if (! $answer instanceof \stdClass) {
            throw Failure::answerUnreadable("The answer {$reply->status} is not one of the API.", $reply);
        }
        if ($operation->answer === null) {
            return null;
        }
        try {
            $read = Answers::read($operation->answer, $answer, '');
            // Null says that this is the last page. A page that says nothing would end the list halfway, with no error.
            if ($operation->pages === 'cursor' && ! property_exists($answer->meta, 'next_cursor')) {
                throw new Misfit('meta.next_cursor');
            }

            return $read;
        } catch (Misfit $misfit) {
            throw Failure::answerUnreadable("This version of the package cannot read the answer {$reply->status}: `{$misfit->getMessage()}` is missing or of another kind.", $reply);
        }
    }
}
