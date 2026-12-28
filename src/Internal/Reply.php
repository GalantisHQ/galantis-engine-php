<?php

declare(strict_types=1);

namespace Galantis\Internal;

/** What came back over the network. */
final readonly class Reply
{
    /**
     * @param  array<string, string>  $headers  by their name in small letters
     * @param  string|null  $body  null where it was larger than any answer of the API, and so not read
     */
    public function __construct(
        public int $status,
        #[\SensitiveParameter] public array $headers,
        #[\SensitiveParameter] public ?string $body,
    ) {}
}
