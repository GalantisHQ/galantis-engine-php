<?php

declare(strict_types=1);

namespace Galantis\Internal;

final class SystemClock implements Clock
{
    public function time(): int
    {
        return time();
    }

    public function now(): float
    {
        return hrtime(true) / 1e9;
    }

    public function sleep(float $seconds): void
    {
        if ($seconds <= 0) {
            return;
        }
        // Not every system takes a second or more in one `usleep`.
        sleep((int) $seconds);
        usleep((int) (($seconds - (int) $seconds) * 1e6));
    }

    public function random(): float
    {
        return random_int(0, 1_000_000) / 1_000_000;
    }
}
