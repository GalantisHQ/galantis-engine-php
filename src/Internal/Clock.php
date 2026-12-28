<?php

declare(strict_types=1);

namespace Galantis\Internal;

/** Time and chance, as the client needs them. The tests hand in one that stands still. */
interface Clock
{
    /** The time of day, in seconds. */
    public function time(): int;

    /** A time that only goes forward, in seconds. */
    public function now(): float;

    public function sleep(float $seconds): void;

    /** From 0 up to 1. */
    public function random(): float;
}
