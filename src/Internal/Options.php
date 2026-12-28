<?php

declare(strict_types=1);

namespace Galantis\Internal;

/** The options of a client and of a call. */
final class Options
{
    /** The longest time an attempt can be given, in seconds: what the clock of a connection holds. */
    private const LONGEST = 2_000_000;

    /**
     * The options themselves, once each is one we know and holds a value of its kind.
     *
     * @param  list<string>  $known
     * @return array<string, mixed>
     */
    public static function checked(#[\SensitiveParameter] array $given, array $known): array
    {
        foreach ($given as $name => $value) {
            if (! in_array($name, $known, true)) {
                throw Failure::optionsInvalid(
                    self::named((string) $name).' is not an option here.',
                    'Give an array with any of '.implode(', ', array_map(static fn (string $one): string => "`{$one}`", $known)).'.',
                );
            }
            [$holds, $form] = match ($name) {
                // The first call says what is wrong with a key: a client may be made before there is one.
                'apiKey' => [true, ''],
                'baseUrl' => [
                    Hosts::addressOf($value) !== null,
                    'the address of the API alone: https, a host and perhaps a port, with no path, no name and no query. Plain http is for this machine alone.',
                ],
                'timeout' => [(is_int($value) || is_float($value)) && $value > 0 && $value <= self::LONGEST, 'a number of seconds above zero.'],
                'maxRetries' => [is_int($value) && $value >= 0, 'a whole number.'],
                // Anything else is no value of a header.
                'idempotencyKey' => [
                    is_string($value) && preg_match('/^[!-~](?:[ -~]*[!-~])?$/D', $value) === 1,
                    'a text of plain letters, digits and signs, with no line break in it.',
                ],
            };
            if (! $holds) {
                throw Failure::optionsInvalid("`{$name}` has a value that is not allowed.", "`{$name}` is {$form}");
            }
        }

        return $given;
    }

    /** A name somebody gave, for a sentence: not where it can be a text of another kind. */
    public static function named(#[\SensitiveParameter] string $name): string
    {
        return preg_match('/^[A-Za-z_][\w.[\]-]{0,63}$/D', $name) === 1 ? "`{$name}`" : 'One of the names';
    }
}
