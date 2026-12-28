<?php

declare(strict_types=1);

namespace Galantis\Internal;

/** The network by `ext-curl`. */
final class CurlTransport implements Transport
{
    /** The failures of a connection that was never made, so nothing went over it. */
    private const NEVER_CONNECTED = [CURLE_COULDNT_RESOLVE_PROXY, CURLE_COULDNT_RESOLVE_HOST, CURLE_COULDNT_CONNECT];

    public function exchange(#[\SensitiveParameter] Request $request, float $timeout): Reply
    {
        // Without `Expect` curl asks leave before it sends a large body.
        $lines = ['Expect:'];
        foreach ($request->headers + ['Content-Type' => ''] as $name => $value) {
            $lines[] = rtrim("{$name}: {$value}");
        }
        $headers = [];
        $body = '';
        $tooLarge = false;
        $handle = curl_init();
        curl_setopt_array($handle, [
            CURLOPT_URL => $request->url,
            CURLOPT_CUSTOMREQUEST => $request->method,
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_NOSIGNAL => true,
            // Zero would be no limit at all.
            CURLOPT_TIMEOUT_MS => max(1, (int) ceil($timeout * 1000)),
            CURLOPT_HEADERFUNCTION => static function (\CurlHandle $handle, string $line) use (&$headers): int {
                if (str_starts_with($line, 'HTTP/')) {
                    $headers = [];
                } elseif (str_contains($line, ':')) {
                    [$name, $value] = explode(':', $line, 2);
                    $headers[strtolower(trim($name))] = trim($value);
                }

                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => static function (\CurlHandle $handle, string $part) use (&$body, &$tooLarge): int {
                $tooLarge = strlen($body) + strlen($part) > self::LARGEST_ANSWER;
                if ($tooLarge) {
                    return 0;
                }
                $body .= $part;

                return strlen($part);
            },
        ]);
        if ($request->method !== 'GET') {
            curl_setopt($handle, CURLOPT_POSTFIELDS, $request->body ?? '');
        }
        if (str_starts_with($request->url, 'http:')) {
            // This machine: no proxy of the environment gets a key that is not encrypted.
            curl_setopt($handle, CURLOPT_NOPROXY, '*');
        }

        curl_exec($handle);
        $failure = curl_errno($handle);
        if ($failure !== 0 && ! $tooLarge) {
            throw new Lost(curl_strerror($failure), $failure === CURLE_OPERATION_TIMEOUTED, ! in_array($failure, self::NEVER_CONNECTED, true));
        }

        return new Reply((int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE), $headers, $tooLarge ? null : $body);
    }
}
