<?php

declare(strict_types=1);

namespace Galantis\Internal;

use Galantis\GalantisError;

/** Every error of the package, with what to do about it. */
final class Failure
{
    /** What to do where an answer of the API does not say it, as an older one does not. */
    private const FIX_WHERE_NONE = 'Read `getMessage()` and `details`: they say what was refused, and why.';

    /** The answers that say that the API, or a machine in front of it, is out of order. */
    private const OUT_OF_ORDER = [500, 502, 503, 504];

    public const SAME_CALL_AGAIN = 'The call may have arrived all the same. Where you gave no key, the package made one: '
        .'make the call again within 24 hours, unchanged and with the `idempotencyKey` of this error, and it is carried out once.';

    /** The error an answer of the API stands for. */
    public static function ofApi(#[\SensitiveParameter] Reply $reply): GalantisError
    {
        $body = json_decode((string) $reply->body, true);
        $error = is_array($body) && is_array($body['error'] ?? null) ? $body['error'] : [];
        $code = $error['code'] ?? null;
        $message = $error['message'] ?? null;
        if (! is_string($code) || ! is_string($message)) {
            return self::answerUnreadable("The answer {$reply->status} is not one of the API.", $reply);
        }
        $details = array_values(array_filter(
            is_array($error['details'] ?? null) ? $error['details'] : [],
            static fn (mixed $one): bool => is_array($one) && is_string($one['pointer'] ?? null) && is_string($one['rule'] ?? null) && is_string($one['message'] ?? null),
        ));
        $fix = $error['fix'] ?? null;

        return new GalantisError(
            $code,
            $message,
            is_string($fix) && $fix !== '' ? $fix : self::FIX_WHERE_NONE,
            $reply->status,
            self::pageOf($error['docs_url'] ?? null),
            self::pageOf($error['plan_url'] ?? null),
            $details,
            ...self::headed($reply),
        );
    }

    /** Whether the failure an answer tells of can be over when the same call is made again. */
    public static function canPass(GalantisError $error): bool
    {
        return match ($error->status) {
            // Without a time it is a refusal that waiting does not clear.
            429 => $error->retryAfter !== null,
            409 => in_array('idempotency_in_flight', array_column($error->details, 'rule'), true),
            default => in_array($error->status, self::OUT_OF_ORDER, true),
        };
    }

    /**
     * The error of a call that went out with a key. It advises to make the same call again only where that
     * can come through: where the API can have done the work of a call whose answer nobody read, too.
     */
    public static function keyed(GalantisError $error, string $key): GalantisError
    {
        $again = $error->status === null || $error->code === 'answer_unreadable' || self::canPass($error);

        return new GalantisError(
            $error->code,
            $error->getMessage(),
            $again ? $error->fix.' '.self::SAME_CALL_AGAIN : $error->fix,
            $error->status,
            $error->docs_url,
            $error->plan_url,
            $error->details,
            $error->requestId,
            $error->retryAfter,
            $key,
        );
    }

    public static function answerUnreadable(string $message, #[\SensitiveParameter] ?Reply $reply = null): GalantisError
    {
        return new GalantisError(
            'answer_unreadable',
            $message,
            'Where the status is 500 or more, this is most often over in a moment. If it stays, check that `baseUrl` is the address of the API, that nothing in between changes its answers, and that the package is up to date.',
            $reply?->status,
            ...($reply === null ? [] : self::headed($reply)),
        );
    }

    public static function optionsInvalid(string $message, string $fix): GalantisError
    {
        return new GalantisError('options_invalid', $message, $fix);
    }

    public static function baseUrlInvalid(): GalantisError
    {
        return self::optionsInvalid(
            '`GALANTIS_BASE_URL` of your environment has a value that is not allowed, so nothing was sent.',
            '`GALANTIS_BASE_URL` is for an address of this machine alone: http or https, a host and perhaps a port, with no path, no user and no query. The name of a container is taken over plain http and with the key that Mocksend sets. Correct it or take it away. Any other address goes in `baseUrl`, in your code.',
        );
    }

    public static function requestInvalid(string $message): GalantisError
    {
        return new GalantisError('request_invalid', $message, 'Correct what you gave to this call. Nothing was sent.');
    }

    public static function keyMissing(): GalantisError
    {
        return new GalantisError(
            'key_missing',
            'This call needs the key of a project, and the client has none.',
            'Put your key in GALANTIS_API_KEY, or give it to `new Galantis($key)`. Without one you can only try `messages->send` to a test recipient, such as "delivered@test.galantisemail.com" or, on WhatsApp, wa:delivered. "reply@test.galantisemail.com" needs a key.',
        );
    }

    public static function keyInvalid(): GalantisError
    {
        return new GalantisError(
            'key_invalid',
            "The key of this client does not have the form of a project's key.",
            'Copy the key again, whole. It starts with gk_ or gka_ and has no space and no line break in it.',
        );
    }

    public static function hostUnknown(string $region): GalantisError
    {
        return new GalantisError(
            'host_unknown',
            "This version of the package has no address for the region of this key, {$region}.",
            'Give the address of the API in `baseUrl`, or update the package.',
            docs_url: 'https://www.galantis.com/engine/messaging/guides/api-keys.md',
        );
    }

    public static function connectionFailed(?string $reason): GalantisError
    {
        return new GalantisError(
            'connection_failed',
            'The connection to the API failed'.($reason === null ? '' : " ({$reason})").'.',
            'Check the network of this machine.',
        );
    }

    public static function timedOut(float $seconds): GalantisError
    {
        return new GalantisError('timed_out', "The API gave no whole answer within {$seconds} seconds.", 'Call again, or give it more time in `timeout`.');
    }

    public static function signatureInvalid(string $message, string $fix): GalantisError
    {
        return new GalantisError(
            'signature_invalid',
            $message,
            "Do nothing with this request, and answer it with status 400: it may not be from us. {$fix}",
        );
    }

    public static function waitTimedOut(?string $status, float $seconds): GalantisError
    {
        return new GalantisError(
            'wait_timed_out',
            $status === null ? "The message was not read within {$seconds} seconds." : "The message was still `{$status}` after {$seconds} seconds.",
            'Do not send it again: it can still arrive. Wait again with the same id, or let a webhook tell you.',
        );
    }

    /** The page an answer names, written as an address is, or null where it is no https address. */
    private static function pageOf(mixed $said): ?string
    {
        if (! is_string($said) || preg_match('~^https://[^\s/?#@:]+(?:[/?#]|$)~D', $said) !== 1) {
            return null;
        }

        // A sign that no address has is written as its code. A code that stands there stays.
        return preg_replace_callback(
            '~[^A-Za-z0-9%/:?#\[\]@!$&\'()*+,;=._\~-]~',
            static fn (array $sign): string => rawurlencode($sign[0]),
            $said,
        );
    }

    /** @return array{requestId: string|null, retryAfter: int|null} */
    private static function headed(#[\SensitiveParameter] Reply $reply): array
    {
        $seconds = $reply->headers['retry-after'] ?? '';

        return [
            'requestId' => $reply->headers['x-request-id'] ?? null,
            'retryAfter' => preg_match('/^\d{1,9}$/D', $seconds) === 1 ? (int) $seconds : null,
        ];
    }
}
