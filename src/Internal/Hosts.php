<?php

declare(strict_types=1);

namespace Galantis\Internal;

/** Where a call goes. Every address the package knows by itself stands here once. */
final class Hosts
{
    /** The path every call starts with: `servers` of the API's document, and where the API mounts it. */
    public const BASE_PATH = '/api/v1';

    /** The address of the API for each region a key can name. */
    private const HOSTS = ['eu1' => 'https://api.engine.galantis.com'];

    /** The region of a key that names none: every key made before the region stood in it. */
    private const FIRST_REGION = 'eu1';

    /** `gk_`, or `gka_` for the key of an account, the region where it has one, the id and the secret. */
    private const KEY_FORM = '/^gka?_(?:([a-z]{2}[0-9]{1,2})_)?[0-9A-Fa-f-]{36}\.[A-Za-z0-9_-]+$/D';

    /** The region of a key, or null where the text has not the form of one. */
    public static function regionOf(#[\SensitiveParameter] string $key): ?string
    {
        if (preg_match(self::KEY_FORM, $key, $form) !== 1) {
            return null;
        }

        return ($form[1] ?? '') === '' ? self::FIRST_REGION : $form[1];
    }

    /** The address of a region with the path of the API behind it, or null where none is known. */
    public static function addressOfRegion(string $region): ?string
    {
        return self::addressOf(self::HOSTS[$region] ?? null);
    }

    /**
     * The address of the API with its path behind it, from an address alone: a scheme, a host and perhaps
     * a port. Null for anything more, and for plain http to another machine: the key goes with it.
     */
    public static function addressOf(#[\SensitiveParameter] mixed $baseUrl): ?string
    {
        if (! is_string($baseUrl) || preg_match('~^(https?)://([a-z0-9.-]+|\[[0-9a-f:]+\])(:\d{1,5})?/?$~Di', $baseUrl, $parts) !== 1) {
            return null;
        }
        $scheme = strtolower($parts[1]);
        if ($scheme !== 'https' && preg_match('/^(?:localhost|127\.\d+\.\d+\.\d+|\[::1\])$/Di', $parts[2]) !== 1) {
            return null;
        }

        return "{$scheme}://{$parts[2]}".($parts[3] ?? '').self::BASE_PATH;
    }
}
