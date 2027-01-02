<?php

declare(strict_types=1);

namespace Galantis\Internal;

/**
 * Makes the objects of the package from an answer of the API. A shape is the name of a class with a
 * `SHAPE`, the name of an enum, one of `string`, `int`, `float`, `bool`, `null` and `any`, or a list:
 *
 *   ['null', shape]        the shape or null
 *   ['maybe', shape]       a field the contract lets an answer leave out: the shape or null
 *   ['list', shape]        ['map', shape]
 *   ['words', word, ...]   one of these values: a field that says which of several shapes something is
 *   ['one', shape, ...]    the first of these that fits
 *
 * An enum has the words of the day this version was made. A word that is newer stays the text it is, so
 * a program goes on when the API learns one; it only never decides which of several shapes something is.
 *
 * So it does with a field: one the package does not know is left alone, and one that may be null is null
 * where an answer leaves it out, as an API does that is older than the package. Without any other field
 * that the contract promises, the answer is no answer.
 */
final class Answers
{
    /** @param  array<mixed>|string  $shape */
    public static function read(array|string $shape, #[\SensitiveParameter] mixed $value, string $at, bool $known = false): mixed
    {
        if (is_array($shape)) {
            $of = array_slice($shape, 1);

            return match ($shape[0]) {
                'null', 'maybe' => $value === null ? null : self::read($of[0], $value, $at, $known),
                'list' => is_array($value) ? array_map(static fn (mixed $one): mixed => self::read($of[0], $one, "{$at}[]", $known), $value) : throw new Misfit($at),
                // PHP writes a map with nothing in it as a list with nothing in it, where nobody told it otherwise.
                'map' => array_map(static fn (mixed $one): mixed => self::read($of[0], $one, "{$at}.*", $known), $value === [] ? [] : self::members($value, $at)),
                'words' => in_array($value, $of, true) ? $value : throw new Misfit($at),
                'one' => self::first($of, $value, $at, true) ?? ($known ? null : self::first($of, $value, $at, false)) ?? throw new Misfit($at),
            };
        }

        return match ($shape) {
            'string' => is_string($value) ? $value : throw new Misfit($at),
            'int' => is_int($value) ? $value : throw new Misfit($at),
            'float' => is_int($value) || is_float($value) ? (float) $value : throw new Misfit($at),
            'bool' => is_bool($value) ? $value : throw new Misfit($at),
            'null' => $value === null ? null : throw new Misfit($at),
            'any' => self::plain($value),
            default => enum_exists($shape)
                ? (is_string($value) ? $shape::tryFrom($value) ?? ($known ? null : $value) : null) ?? throw new Misfit($at)
                : self::object($shape, $value, $at, $known),
        };
    }

    private static function object(string $class, #[\SensitiveParameter] mixed $value, string $at, bool $known): object
    {
        $given = self::members($value, $at);
        $read = [];
        foreach ($class::SHAPE as $name => $shape) {
            $place = $at === '' ? $name : "{$at}.{$name}";
            if (! array_key_exists($name, $given) && ! in_array(((array) $shape)[0], ['null', 'maybe'], true)) {
                throw new Misfit($place);
            }
            $read[$name] = self::read($shape, $given[$name] ?? null, $place, $known);
        }

        return new $class(...$read);
    }

    /**
     * What the first shape that fits makes of it, or null where none does: none of these is null itself.
     *
     * @param  list<array<mixed>|string>  $shapes
     */
    private static function first(array $shapes, #[\SensitiveParameter] mixed $value, string $at, bool $known): mixed
    {
        foreach ($shapes as $shape) {
            try {
                return self::read($shape, $value, $at, $known);
            } catch (Misfit) {
                // The next one may fit.
            }
        }

        return null;
    }

    /** @return array<string, mixed> */
    private static function members(#[\SensitiveParameter] mixed $value, string $at): array
    {
        return $value instanceof \stdClass ? get_object_vars($value) : throw new Misfit($at);
    }

    /** A value the contract gives no type, with arrays for its objects. */
    private static function plain(#[\SensitiveParameter] mixed $value): mixed
    {
        $value = $value instanceof \stdClass ? get_object_vars($value) : $value;

        return is_array($value) ? array_map(self::plain(...), $value) : $value;
    }
}
