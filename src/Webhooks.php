<?php

declare(strict_types=1);

namespace Galantis;

use Galantis\Api\WebhooksCalls;
use Galantis\Internal\Failure;

/** The calls about webhook endpoints, and how a program that is one knows a delivery of ours. */
final class Webhooks extends WebhooksCalls
{
    /** How many seconds may lie between the signature and now. The API says this number to a receiver. */
    private const TOLERANCE = 300;

    /**
     * Check that a request to your endpoint is a delivery we sent, in the last five minutes. It gives
     * nothing back: for any other request it throws the code `signature_invalid`. It needs no key.
     *
     * One event can arrive more than once. Skip one whose `event_id` in `data` you have seen: the
     * signature covers the body, and not the header `Galantis-Event-Id`.
     *
     * @param  string  $rawBody  the body as it came in, before anything parses it: `file_get_contents('php://input')`
     * @param  array<string, string|list<string|null>|null>  $headers  the headers of the request: `getallheaders()`
     * @param  string  $secret  the secret of the endpoint
     */
    public function verify(#[\SensitiveParameter] string $rawBody, #[\SensitiveParameter] array $headers, #[\SensitiveParameter] string $secret): void
    {
        if ($secret === '') {
            throw Failure::optionsInvalid(
                'The secret of the webhook endpoint is missing.',
                'Give the secret you were shown when you made the endpoint, or when you last replaced it.',
            );
        }
        $delivery = self::header($headers, 'Galantis-Delivery-Id');
        // The parts that are signed have a dot between them. With a dot in the id too, the signature of a
        // whole delivery would also fit the end of its body.
        if (str_contains($delivery, '.')) {
            throw self::notOne('Galantis-Delivery-Id');
        }
        [$time, $signatures] = self::parts(self::header($headers, 'Galantis-Signature'));
        if (abs($this->client->clock->time() - (int) $time) > self::TOLERANCE) {
            throw Failure::signatureInvalid(
                'This delivery was not signed in the last five minutes.',
                'If every delivery is refused, set the clock of this machine.',
            );
        }

        $expected = hash_hmac('sha256', "{$time}.{$delivery}.{$rawBody}", $secret);
        $fits = false;
        // All of them, and each in constant time: how long it takes says nothing about what would fit.
        foreach ($signatures as $signature) {
            $fits = hash_equals($expected, $signature) || $fits;
        }
        if (! $fits) {
            throw Failure::signatureInvalid(
                'No signature of this delivery fits the secret and the body.',
                'If every delivery is refused, check that the secret is the one of this endpoint, and that the body is given as it came in.',
            );
        }

        // Whoever holds one signed delivery can send it again with another id here, and a program that
        // skips an event by this header would take it as a new one. A test has no such header, so none
        // is no fault. And a body that names no event is taken whatever the header says: there is no id
        // to hold it to, and an API of before `event_id` sends every event so.
        $named = array_filter(self::values($headers, 'Galantis-Event-Id'), static fn (mixed $value): bool => $value !== null) !== [];
        $data = $named ? self::data($rawBody) : [];
        if (array_key_exists('event_id', $data) && self::header($headers, 'Galantis-Event-Id') !== $data['event_id']) {
            throw Failure::signatureInvalid(
                'The body of this delivery does not name the event that its header `Galantis-Event-Id` names.',
                'If every delivery is refused, check that the body and the headers are those of one request, as they came in.',
            );
        }
    }

    /** What the body that was signed holds in `data`, or nothing where that is no JSON object. */
    private static function data(#[\SensitiveParameter] string $rawBody): array
    {
        $told = json_decode($rawBody, true);

        return is_array($told) && is_array($told['data'] ?? null) ? $told['data'] : [];
    }

    /** All that stands under a name, whatever the letters it is written in. */
    private static function values(#[\SensitiveParameter] array $headers, string $name): array
    {
        $values = [];
        foreach ($headers as $key => $value) {
            if (strcasecmp((string) $key, $name) === 0) {
                $values = [...$values, ...array_values((array) $value)];
            }
        }

        return $values;
    }

    /** The one value of a header. */
    private static function header(#[\SensitiveParameter] array $headers, string $name): string
    {
        $values = self::values($headers, $name);
        if (count($values) === 1 && is_string($values[0]) && $values[0] !== '') {
            return $values[0];
        }
        throw self::notOne($name);
    }

    /** What is wrong where a header is not there, is empty or stands there twice, or holds no id of ours. */
    private static function notOne(string $name): GalantisError
    {
        return Failure::signatureInvalid(
            "The request does not have one header `{$name}`.",
            'If every delivery is refused, check that the headers of the request are given whole.',
        );
    }

    /**
     * `t=<seconds>,v1=<signature>`, with one signature more while a new secret replaces an old one.
     *
     * @return array{string, list<string>}
     */
    private static function parts(#[\SensitiveParameter] string $header): array
    {
        $times = [];
        $signatures = [];
        foreach (array_map(trim(...), explode(',', $header)) as $part) {
            if (str_starts_with($part, 't=')) {
                $times[] = substr($part, 2);
            } elseif (preg_match('/^v1=([0-9a-f]{64})$/D', $part, $found) === 1) {
                $signatures[] = $found[1];
            }
        }
        if (count($times) === 1 && preg_match('/^\d{1,12}$/D', $times[0]) === 1 && $signatures !== []) {
            return [$times[0], $signatures];
        }
        throw Failure::signatureInvalid(
            '`Galantis-Signature` does not have the form of a signature.',
            'If every delivery is refused, update the package.',
        );
    }
}
