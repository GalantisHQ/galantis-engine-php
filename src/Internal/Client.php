<?php

declare(strict_types=1);

namespace Galantis\Internal;

use Galantis\Api\Resources;
use Galantis\Page;

/**
 * The client behind `Galantis`: the made classes ask it for every call. It holds the key where printing
 * it does not show it.
 *
 * @internal
 */
class Client extends Resources
{
    private readonly \SensitiveParameterValue $key;

    private readonly ?string $address;

    private readonly Sender $sender;

    /** @param  array{0?: mixed}  $given  nothing, a key, or options */
    public function __construct(#[\SensitiveParameter] array $given, public readonly Clock $clock = new SystemClock, ?Transport $transport = null)
    {
        parent::__construct();
        $only = $given[0] ?? null;
        $options = is_array($only) ? Options::checked($only, ['apiKey', 'baseUrl', 'timeout', 'maxRetries']) : [];
        $named = is_array($only) ? array_key_exists('apiKey', $only) : $given !== [];
        $this->key = new \SensitiveParameterValue(match (true) {
            ! $named => getenv('GALANTIS_API_KEY') ?: $_ENV['GALANTIS_API_KEY'] ?? $_SERVER['GALANTIS_API_KEY'] ?? null,
            is_array($only) => $only['apiKey'],
            default => $only,
        });
        $this->address = Hosts::addressOf($options['baseUrl'] ?? null);
        $this->sender = new Sender($transport ?? self::transport(), $clock, (float) ($options['timeout'] ?? 30), $options['maxRetries'] ?? 2);
    }

    /** The way to the network this PHP has. */
    public static function transport(): Transport
    {
        return extension_loaded('curl') ? new CurlTransport : new StreamTransport;
    }

    /**
     * Makes one call: the parts of its address by their place, its fields by their name, and how it is
     * made. A call that answers in pages gives a `Page`, which can be walked too.
     *
     * @param  list<mixed>  $parts
     * @param  array<string, mixed>  $fields
     * @param  array<string, mixed>  $options
     */
    public function call(
        Operation $operation,
        #[\SensitiveParameter] array $parts,
        #[\SensitiveParameter] array $fields = [],
        #[\SensitiveParameter] array $options = [],
        ?float $until = null,
    ): mixed {
        $answer = $this->ask($operation, $parts, $fields, $options, $until);
        if ($operation->pages === null) {
            return $answer;
        }
        $by = $operation->pages;

        return new Page($answer->data, $answer->meta, function () use ($operation, $parts, $fields, $options, $answer, $by): ?Page {
            $meta = $answer->meta;
            $next = $by === 'cursor' ? $meta->next_cursor : ($meta->page < $meta->last_page ? $meta->page + 1 : null);
            if ($next === null) {
                return null;
            }
            // The page that was just read, once more: it would go round for ever.
            if ($next === '' || $next === ($fields[$by] ?? null)) {
                throw Failure::answerUnreadable('The list does not say which page is the next one.');
            }

            return $this->call($operation, $parts, [$by => $next] + $fields, $options);
        });
    }

    private function ask(
        Operation $operation,
        #[\SensitiveParameter] array $parts,
        #[\SensitiveParameter] array $fields,
        #[\SensitiveParameter] array $options,
        ?float $until,
    ): mixed {
        $options = Options::checked($options, ['idempotencyKey', 'timeout']);
        $key = $this->key->getValue();
        if ($key === null || $key === '' || $key === false) {
            return ($operation->id === 'sendMessage' ? Simulated::answer($fields) : null) ?? throw Failure::keyMissing();
        }
        $region = is_string($key) ? Hosts::regionOf($key) : null;
        if ($region === null) {
            throw Failure::keyInvalid();
        }
        $address = $this->address ?? Hosts::addressOfRegion($region) ?? throw Failure::hostUnknown($region);
        $request = Request::write($operation, $parts, $fields, $options['idempotencyKey'] ?? null, $address, $key);

        return $this->sender->send($operation, $request, isset($options['timeout']) ? (float) $options['timeout'] : null, $until);
    }
}
