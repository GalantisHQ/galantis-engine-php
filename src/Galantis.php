<?php

declare(strict_types=1);

namespace Galantis;

use Galantis\Internal\Client;

/**
 * The API of Galantis Engine for one project. `new Galantis()` reads its key from the environment
 * variable `GALANTIS_API_KEY`; `new Galantis($key)` and `new Galantis(['apiKey' => $key])` are told it. The
 * variable `GALANTIS_BASE_URL` can name an address of your own machine, for a test.
 */
final class Galantis extends Client
{
    /**
     * - `apiKey`: the key of your project.
     * - `baseUrl`: the address of the API alone, with no path behind it, for a test or an environment of your own.
     * - `timeout`: how long one attempt may take, in seconds: 30 where you do not say it.
     * - `maxRetries`: how often a call is made again after a failure that can pass: twice where you do not say it.
     *
     * @param  string|array{apiKey?: string|false|null, baseUrl?: string, timeout?: int|float, maxRetries?: int}|false|null  $keyOrOptions
     */
    public function __construct(#[\SensitiveParameter] string|array|false|null $keyOrOptions = null)
    {
        // A key that was named and is empty stays empty. The one of the environment may be the key of
        // another project, and the call would go out for that one.
        parent::__construct(func_num_args() === 0 ? [] : [$keyOrOptions]);
    }
}
