<?php

declare(strict_types=1);

namespace Galantis\Internal;

use Galantis\File;

/** A call as it goes out. Every attempt sends these same bytes. */
final readonly class Request
{
    /** @param  array<string, string>  $headers */
    private function __construct(
        public string $method,
        #[\SensitiveParameter] public string $url,
        #[\SensitiveParameter] public array $headers,
        #[\SensitiveParameter] public ?string $body,
    ) {}

    /**
     * @param  list<mixed>  $parts  the parts of the address, by their place
     * @param  array<string, mixed>  $fields
     */
    public static function write(
        Operation $operation,
        #[\SensitiveParameter] array $parts,
        #[\SensitiveParameter] array $fields,
        #[\SensitiveParameter] ?string $idempotencyKey,
        string $address,
        #[\SensitiveParameter] string $key,
    ): self {
        if ($fields !== [] && array_is_list($fields)) {
            throw Failure::requestInvalid("The fields of {$operation->id} are a list. Give each value under its name.");
        }
        $path = self::path($operation, $parts);
        $query = [];
        $inBody = [];
        foreach ($fields as $name => $value) {
            $form = $operation->query[$name] ?? null;
            if ($form === null) {
                $inBody[$name] = $value;
            } else {
                array_push($query, ...self::query((string) $name, $form, $value));
            }
        }

        $headers = [
            'Authorization' => "Bearer {$key}",
            'Accept' => 'application/json',
            'User-Agent' => 'galantis-php',
            // The name of this package in your request log. It says nothing of your program or its machine.
            'Galantis-Client' => 'sdk-php',
        ];
        if ($operation->idempotency !== 'none') {
            $headers['Idempotency-Key'] = $idempotencyKey ?? self::uuid();
        } elseif ($idempotencyKey !== null) {
            throw Failure::optionsInvalid("{$operation->id} takes no `idempotencyKey`, so it would protect nothing.", 'Leave it out.');
        }

        $body = null;
        if ($inBody !== []) {
            [$headers['Content-Type'], $body] = match ($operation->body) {
                null => throw Failure::requestInvalid(Options::named((string) array_key_first($inBody))." is not a field of {$operation->id}."),
                'form' => self::form($inBody),
                default => ['application/json', self::json($operation, $inBody)],
            };
        }

        return new self($operation->method, $address.$path.($query === [] ? '' : '?'.implode('&', $query)), $headers, $body);
    }

    /** A name for a call that no other call has: a random UUID. */
    public static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr(ord($bytes[6]) & 0x0F | 0x40);
        $bytes[8] = chr(ord($bytes[8]) & 0x3F | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    /** The path with each part in its place. A part never reaches out of its own place. */
    private static function path(Operation $operation, #[\SensitiveParameter] array $parts): string
    {
        $pieces = preg_split('/\{([^}]+)\}/', $operation->path, flags: PREG_SPLIT_DELIM_CAPTURE) ?: [];
        $places = intdiv(count($pieces), 2);
        if ($places !== count($parts)) {
            throw Failure::requestInvalid("The address of {$operation->id} has {$places} parts, not ".count($parts).'.');
        }
        foreach (array_values($parts) as $at => $part) {
            $text = is_int($part) ? (string) $part : $part;
            // An empty part, `.` and `..` would each make it the address of another call.
            if (! is_string($text) || in_array($text, ['', '.', '..'], true) || preg_match('//u', $text) !== 1) {
                throw Failure::requestInvalid("`{$pieces[2 * $at + 1]}` of {$operation->id} is not an id.");
            }
            $pieces[2 * $at + 1] = rawurlencode($text);
        }

        return implode('', $pieces);
    }

    /** @return list<string> */
    private static function query(string $name, string $form, #[\SensitiveParameter] mixed $value): array
    {
        if ($form === 'plain') {
            return [self::pair($name, $name, $value)];
        }
        // Left out, an empty list would ask for everything.
        if ($form === 'list' && (! is_array($value) || ! array_is_list($value) || $value === [])) {
            throw Failure::requestInvalid("`{$name}` is a list of at least one value.");
        }
        if ($form === 'deep' && (! is_array($value) || ($value !== [] && array_is_list($value)))) {
            throw Failure::requestInvalid("`{$name}` is an array of values by their name.");
        }
        $pairs = [];
        foreach ($value as $key => $one) {
            $pairs[] = self::pair($name, $form === 'list' ? $name : "{$name}[{$key}]", $one);
        }

        return $pairs;
    }

    private static function pair(string $name, #[\SensitiveParameter] string $as, #[\SensitiveParameter] mixed $value): string
    {
        $text = self::text($value) ?? throw Failure::requestInvalid("`{$name}` takes a text, a number, true or false.");

        return rawurlencode($as).'='.rawurlencode($text);
    }

    /** A value as an address and a form write it, or null for one they cannot hold. */
    private static function text(#[\SensitiveParameter] mixed $value): ?string
    {
        $value = $value instanceof \BackedEnum ? $value->value : $value;

        return match (true) {
            is_bool($value) => $value ? 'true' : 'false',
            is_string($value), is_int($value), is_float($value) && is_finite($value) => (string) $value,
            default => null,
        };
    }

    /** @param  array<string, mixed>  $fields */
    private static function json(Operation $operation, #[\SensitiveParameter] array $fields): string
    {
        $text = json_encode((object) $fields, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);

        return $text === false ? throw Failure::requestInvalid("The fields of {$operation->id} hold a value that JSON cannot write.") : $text;
    }

    /**
     * @param  array<string, mixed>  $fields
     * @return array{string, string}
     */
    private static function form(#[\SensitiveParameter] array $fields): array
    {
        $line = 'galantis-'.bin2hex(random_bytes(16));
        $quoted = static fn (#[\SensitiveParameter] string $text): string => str_replace(["\r", "\n", '"'], ['%0D', '%0A', '%22'], $text);
        $body = '';
        foreach ($fields as $name => $value) {
            $body .= "--{$line}\r\nContent-Disposition: form-data; name=\"".$quoted((string) $name).'"';
            if ($value instanceof File) {
                $body .= '; filename="'.$quoted($value->name)."\"\r\nContent-Type: {$value->type}\r\n\r\n{$value->bytes}\r\n";

                continue;
            }
            $text = self::text($value) ?? throw Failure::requestInvalid(
                Options::named((string) $name).' takes a file: `Galantis\\File::open($path)`. A stream cannot be sent again after a failure.',
            );
            $body .= "\r\n\r\n{$text}\r\n";
        }

        return ["multipart/form-data; boundary={$line}", "{$body}--{$line}--\r\n"];
    }
}
