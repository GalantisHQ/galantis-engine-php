<?php

declare(strict_types=1);

namespace Galantis\Mailer;

use Galantis\GalantisError;
use Galantis\Internal\Failure;
use Symfony\Component\Mailer\Exception\RuntimeException;

/**
 * A mail that did not go out because Galantis decided against it, or because the mail, the key or the category is
 * not right. For Symfony and Laravel this is no error of the transport, so a list of mailers stops at it: somebody
 * who said no does not get the mail from the next one. A queue does not run its job again. `getPrevious()` is the
 * `GalantisError` behind it, with its `code`, its `status` and its `details`. Neither holds the key, an address or
 * the words of the mail.
 */
final class GalantisMailException extends RuntimeException implements Unrecoverable
{
    public const MAY_HAVE_LEFT = 'The mail may have gone out all the same. It is safe to send it again within 24 hours with the same key '
        .'in the header `X-Galantis-Idempotency-Key`: it goes out once.';

    public const NO_KEY_TO_SEND_AGAIN = 'The mail may have gone out all the same. You gave it no key, so look in your console whether '
        .'the message is there before you send it again: a second one is a new mail.';

    /** An address, wherever it stands in a sentence. */
    private const ADDRESS = '/[^\s<>"\'`(),;:\[\]]+@[^\s<>"\'`(),;:\[\]]+/u';

    /** @internal The transport makes it. */
    public static function of(#[\SensitiveParameter] GalantisError $error): self|GalantisTransportException
    {
        $details = $error->details;
        array_walk_recursive($details, static function (#[\SensitiveParameter] mixed &$value): void {
            $value = is_string($value) ? self::withoutAddresses($value) : $value;
        });
        $clean = new GalantisError(
            code: $error->code,
            message: self::withoutAddresses($error->getMessage()),
            fix: self::withoutAddresses($error->fix),
            status: $error->status,
            docs_url: $error->docs_url,
            plan_url: $error->plan_url,
            details: $details,
            requestId: $error->requestId,
            retryAfter: $error->retryAfter,
            // An app can make its key of an address. Half a key would be another one, so it is left out whole.
            idempotencyKey: str_contains($error->idempotencyKey ?? '', '@') ? null : $error->idempotencyKey,
        );

        // The rule of a refused message is its code: that word is said once.
        $rules = array_diff(array_unique(array_map(self::ruleOf(...), $details)), ["`{$clean->code}`"]);
        $fixes = array_values(array_unique(array_filter(array_column($details, 'fix'), is_string(...))));
        // That advice names an option of a call, which a mail does not have, so another one takes its place.
        $unsure = str_contains($clean->fix, Failure::SAME_CALL_AGAIN);
        $fix = match (true) {
            $fixes !== [] => implode(' ', $fixes),
            // The advice of a call is to make it again, and without its key that is a second mail.
            $clean->code === 'timed_out' => 'Give the mailer more time in `timeout`.',
            default => trim(str_replace(Failure::SAME_CALL_AGAIN, '', $clean->fix)),
        };
        $message = "Galantis did not take the mail: {$clean->getMessage()} (code `{$clean->code}`".($rules === [] ? '' : ', rule '.implode(', ', $rules)).") {$fix}"
            .($unsure ? ' '.self::MAY_HAVE_LEFT : '')
            .($unsure && $clean->idempotencyKey !== null ? ' The key is the `idempotencyKey` of `getPrevious()`.' : '');

        return self::isOfTheTransport($clean) ? new GalantisTransportException($message, $clean) : new self($message, 0, $clean);
    }

    /**
     * Whether nothing was decided about the mail, so that another mailer may send it. An answer nobody can read
     * may be a no, and a key that is not taken says nothing about the person: neither is one.
     */
    private static function isOfTheTransport(GalantisError $error): bool
    {
        return $error->status === null
            ? in_array($error->code, ['connection_failed', 'timed_out'], true)
            : $error->status === 429 || $error->status >= 500;
    }

    /** @param  array{pointer: string, rule: string, message: string, fix?: string}  $detail */
    private static function ruleOf(array $detail): string
    {
        // A field can have a name the app gave it. Only one that cannot hold an address is shown.
        $shown = preg_match('~\A(?:/[A-Za-z0-9_-]{1,80}){1,4}\z~', $detail['pointer']) === 1;

        return "`{$detail['rule']}`".($shown ? " at `{$detail['pointer']}`" : '');
    }

    private static function withoutAddresses(#[\SensitiveParameter] string $text): string
    {
        return preg_replace(self::ADDRESS, '[address]', $text) ?? '';
    }
}
