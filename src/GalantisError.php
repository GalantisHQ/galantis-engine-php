<?php

declare(strict_types=1);

namespace Galantis;

/**
 * The one error of the package. It says what went wrong, what to do and where that is explained. It
 * never holds the key, a recipient or the body of a request, and never the error it was made from: that
 * one can hold any of them.
 */
final class GalantisError extends \RuntimeException
{
    /** @var string The word to branch on. */
    public $code;

    /**
     * @param  string  $code  the word to branch on
     * @param  string  $fix  what to do about it, as a sentence
     * @param  int|null  $status  the status of the answer, or null where there was none
     * @param  string|null  $docs_url  the page that explains it, or null where none is named
     * @param  string|null  $plan_url  the page of the console where the plan is changed, on an error a larger plan takes away; else null
     * @param  list<array<string, mixed>>  $details  each reason the API gave: its `pointer`, `rule` and `message`, and where it has them `fix` and `subject`
     * @param  string|null  $requestId  the id of the call. Our support finds the call by it
     * @param  int|null  $retryAfter  after how many seconds the same call may be made again, or null where the answer does not say
     * @param  string|null  $idempotencyKey  the `Idempotency-Key` the call went out with. Null for a call that takes none, and for one that was not sent
     *
     * @internal The package makes it.
     */
    public function __construct(
        string $code,
        string $message,
        public readonly string $fix,
        public readonly ?int $status = null,
        public readonly ?string $docs_url = null,
        public readonly ?string $plan_url = null,
        public readonly array $details = [],
        public readonly ?string $requestId = null,
        public readonly ?int $retryAfter = null,
        public readonly ?string $idempotencyKey = null,
    ) {
        parent::__construct($message);
        $this->code = $code;
    }
}
