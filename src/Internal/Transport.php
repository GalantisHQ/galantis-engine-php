<?php

declare(strict_types=1);

namespace Galantis\Internal;

/** The way to the network. It follows no redirect: the key would travel to an address nobody gave. */
interface Transport
{
    /** More than any answer of the API, and little enough for the memory of a server. */
    public const LARGEST_ANSWER = 32 << 20;

    /**
     * @param  float  $timeout  in seconds, above zero, for the whole of it
     *
     * @throws Lost
     */
    public function exchange(#[\SensitiveParameter] Request $request, float $timeout): Reply;
}
