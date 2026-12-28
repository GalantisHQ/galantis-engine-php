<?php

declare(strict_types=1);

namespace Galantis\Internal;

/** The network by the streams of PHP itself, for a PHP without `ext-curl`. For https it needs `ext-openssl`. */
final class StreamTransport implements Transport
{
    /** The limit of a stream can end a little early. */
    private const EARLY = 0.01;

    public function exchange(#[\SensitiveParameter] Request $request, float $timeout): Reply
    {
        if (! in_array((string) strstr($request->url, ':', true), stream_get_wrappers(), true) || ini_get('allow_url_fopen') !== '1') {
            throw new Lost('this PHP has no ext-curl, and its streams cannot open an address', arrived: false);
        }
        $lines = ['Connection: close'];
        foreach ($request->headers as $name => $value) {
            $lines[] = "{$name}: {$value}";
        }
        if ($request->method !== 'GET') {
            $lines[] = 'Content-Length: '.strlen($request->body ?? '');
        }
        $context = stream_context_create(['http' => [
            'method' => $request->method,
            'header' => implode("\r\n", $lines),
            'content' => $request->body ?? '',
            'timeout' => $timeout,
            'protocol_version' => 1.1,
            'follow_location' => 0,
            'ignore_errors' => true,
        ]]);

        $ends = hrtime(true) / 1e9 + $timeout;
        $warned = '';
        // A warning of a stream holds the address, and a program may write its warnings down.
        set_error_handler(static function (int $level, #[\SensitiveParameter] string $message) use (&$warned): bool {
            $warned .= $message;

            return true;
        });
        try {
            $stream = fopen($request->url, 'rb', false, $context);
            if ($stream === false) {
                throw self::lost($warned, $ends);
            }

            return self::read($stream, $ends);
        } finally {
            restore_error_handler();
        }
    }

    /** @param  resource  $stream */
    private static function read($stream, float $ends): Reply
    {
        $status = 0;
        $headers = [];
        foreach ((array) (stream_get_meta_data($stream)['wrapper_data'] ?? []) as $line) {
            if (preg_match('~^HTTP/\S+ (\d{3})~', (string) $line, $found) === 1) {
                $status = (int) $found[1];
                $headers = [];
            } elseif (str_contains((string) $line, ':')) {
                [$name, $value] = explode(':', (string) $line, 2);
                $headers[strtolower(trim($name))] = trim($value);
            }
        }

        $length = isset($headers['content-length']) && $status !== 204 ? (int) $headers['content-length'] : null;
        $body = '';
        while (! feof($stream) && ($length === null || strlen($body) < $length)) {
            $left = $ends - hrtime(true) / 1e9;
            if ($left <= 0) {
                throw new Lost(null, timedOut: true);
            }
            stream_set_timeout($stream, (int) $left, (int) (($left - (int) $left) * 1e6));
            $part = fread($stream, 65536);
            if ($part === false || ($part === '' && stream_get_meta_data($stream)['timed_out'])) {
                throw self::lost('', $ends);
            }
            $body .= $part;
            if (strlen($body) > self::LARGEST_ANSWER) {
                return new Reply($status, $headers, null);
            }
        }
        if ($length !== null && strlen($body) < $length) {
            throw new Lost('the answer broke off');
        }

        return new Reply($status, $headers, $body);
    }

    private static function lost(#[\SensitiveParameter] string $warned, float $ends): Lost
    {
        return match (true) {
            str_contains($warned, 'getaddrinfo') => new Lost('the host was not found', arrived: false),
            str_contains($warned, 'Connection refused') => new Lost('the connection was refused', arrived: false),
            hrtime(true) / 1e9 >= $ends - self::EARLY => new Lost(null, timedOut: true),
            default => new Lost(null),
        };
    }
}
