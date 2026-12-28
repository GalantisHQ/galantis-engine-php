<?php

declare(strict_types=1);

namespace Galantis\Internal;

use Galantis\Api\Operations;

/** One call of the API: what the client has to know to make it. */
final readonly class Operation
{
    /**
     * @param  array<string, 'plain'|'deep'|'list'>  $query  the fields that go in the address after the question mark. Every other field goes in the body
     * @param  'json'|'form'|null  $body
     * @param  'required'|'optional'|'none'  $idempotency  whether the call takes an `Idempotency-Key`
     * @param  'cursor'|'page'|null  $pages  how the answers of a list follow each other; null for a call with one answer
     * @param  array<mixed>|string|null  $answer  the shape of the answer (`Answers`); null for a call that answers nothing
     */
    public function __construct(
        public string $id,
        public string $method,
        public string $path,
        public array $query,
        public ?string $body,
        public string $idempotency,
        public ?string $pages,
        public array|string|null $answer,
    ) {}

    public static function of(string $id): self
    {
        return new self($id, ...Operations::ALL[$id]);
    }
}
