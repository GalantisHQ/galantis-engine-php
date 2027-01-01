<?php

declare(strict_types=1);

namespace Galantis\Mailer;

use Galantis\Api\MessageSendResult;
use Galantis\GalantisError;
use Galantis\Internal\Client;
use Galantis\Internal\Failure;
use Galantis\Internal\Options;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Header\MetadataHeader;
use Symfony\Component\Mailer\Header\TagHeader;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Header\ParameterizedHeader;
use Symfony\Component\Mime\Header\UnstructuredHeader;
use Symfony\Component\Mime\Message;
use Symfony\Component\Mime\MessageConverter;
use Symfony\Component\Mime\MimeTypes;
use Symfony\Component\Mime\Part\DataPart;

/**
 * Sends the mail of an app through Galantis: one mail is one call. Symfony and Laravel both send with it.
 * The attempts for one mail share one `Idempotency-Key`, so a failure in between never sends it twice. An app
 * that can send the same mail again, such as from a queue, gives its own in `X-Galantis-Idempotency-Key`.
 */
final class GalantisTransport extends AbstractTransport
{
    /** So many people the API takes beside the one in `to`. */
    private const MOST_COPIES = 10;

    private const OURS = 'x-galantis-';

    private const OUR_TAG = 'x-galantis-tag-';

    /** How an older Laravel names a file that `embed` puts in the html: by chance, so by another name each time. */
    private const BY_CHANCE = '~\A[A-Za-z0-9]{10}(?:[A-Za-z0-9]{6})?\z~';

    /** What has a field of its own, and what Galantis writes on every mail itself. */
    private const NOT_OF_THE_APP = [
        'from', 'to', 'cc', 'bcc', 'reply-to', 'subject', 'sender', 'return-path', 'date', 'message-id',
        'mime-version', 'content-type', 'content-transfer-encoding',
    ];

    /**
     * @param  Client  $galantis  a `Galantis` with the key of your project
     * @param  string|null  $category  what every mail is for that does not say it itself in `X-Galantis-Category`
     */
    public function __construct(
        private readonly Client $galantis,
        private readonly ?string $category = null,
        ?EventDispatcherInterface $dispatcher = null,
        ?LoggerInterface $logger = null,
        private readonly string $host = 'default',
    ) {
        parent::__construct($dispatcher, $logger);
    }

    public function __toString(): string
    {
        return "galantis+api://{$this->host}";
    }

    /**
     * @internal What the settings of an app say of the client. A number of an environment is a text.
     *
     * @return array<string, mixed>
     */
    public static function options(mixed $baseUrl, mixed $timeout, mixed $maxRetries): array
    {
        $numbers = array_map(static fn (mixed $one): mixed => is_numeric($one) ? $one + 0 : $one, ['timeout' => $timeout, 'maxRetries' => $maxRetries]);

        return array_filter(['baseUrl' => $baseUrl] + $numbers, static fn (mixed $one): bool => $one !== null);
    }

    protected function doSend(SentMessage $message): void
    {
        try {
            [$fields, $options] = $this->call($message);
            $answer = $this->galantis->messages->send($fields, $options);
            if ($answer->status !== 'queued') {
                throw $answer instanceof MessageSendResult && $answer->status === 'refused'
                    ? self::refused($answer)
                    : self::notKnown($answer->status, $options['idempotencyKey'] ?? null);
            }
        } catch (GalantisError $error) {
            throw GalantisMailException::of($error);
        }
        $message->setMessageId($answer->id);
    }

    /** @return array{array<string, mixed>, array{idempotencyKey?: string}} the fields of the call and its options */
    private function call(SentMessage $message): array
    {
        $original = $message->getOriginalMessage();
        if (! $original instanceof Message) {
            throw self::wrong('The mail is bytes alone.', 'Send an `Email`.');
        }
        try {
            $mail = MessageConverter::toEmail($original);
        } catch (\Exception) {
            throw self::wrong('The parts of the mail cannot be read.', 'Send an `Email`.');
        }
        [$category, $headers, $tags, $options] = $this->headed($mail);
        [$files, $html] = self::files($mail, self::words($mail->getHtmlBody(), $mail->getHtmlCharset()));

        $fields = array_filter([
            ...self::people($mail, $message->getEnvelope()),
            'from' => self::one($mail->getFrom() ?: array_filter([$mail->getSender()]), 'addresses in From'),
            'reply_to' => self::one($mail->getReplyTo(), 'reply addresses'),
            'subject' => $mail->getSubject(),
            'html' => $html,
            'text' => self::words($mail->getTextBody(), $mail->getTextCharset()),
            'category' => $category,
            'headers' => $headers,
            'tags' => $tags,
            'attachments' => $files,
        ], static fn (mixed $value): bool => $value !== null && $value !== '' && $value !== []);

        return [$fields, $options];
    }

    /**
     * Everybody the envelope names, once: in To before Cc, and in Cc before Bcc. To and Cc see each other;
     * whoever the mail does not name there is seen by nobody.
     *
     * @return array{to: string, cc: list<string>, bcc: list<string>}
     */
    private static function people(Email $mail, Envelope $envelope): array
    {
        if ($mail->getTo() === []) {
            // Whoever moved up from Bcc would be shown to the others.
            throw self::wrong('The mail has nobody in `to`, only in `cc` or `bcc`.', 'Put one address in `to`, such as one of your own: everybody who gets the mail sees it.');
        }
        $all = self::byAddress($envelope->getRecipients());
        $seen = array_intersect_key(self::byAddress([...$mail->getTo(), ...$mail->getCc()]), $all);
        $unseen = array_values(array_diff_key($all, $seen));
        $seen = array_values($seen);
        if ($seen === [] && count($unseen) > 1) {
            throw self::wrong('The mail names none of the '.count($unseen).' people its envelope sends it to.', 'Put one of them in `to`: everybody who gets the mail sees that one.');
        }
        $to = array_shift($seen) ?? array_shift($unseen) ?? throw self::wrong('The mail names nobody it goes to.', 'Put one address in To.');
        $copies = count($seen) + count($unseen);
        if ($copies > self::MOST_COPIES) {
            throw self::wrong('The mail is for '.($copies + 1).' people.', 'Send it in groups of at most '.(self::MOST_COPIES + 1).', or once to each person.');
        }

        return ['to' => $to, 'cc' => $seen, 'bcc' => $unseen];
    }

    /**
     * Each address once, the first of its kind, compared as the API does it: in small letters, and with the two
     * forms of one domain as one.
     *
     * @param  array<Address>  $addresses
     * @return array<string, string>
     */
    private static function byAddress(#[\SensitiveParameter] array $addresses): array
    {
        $found = [];
        foreach ($addresses as $address) {
            $found[mb_strtolower($address->getEncodedAddress(), 'UTF-8')] ??= $address->getEncodedAddress();
        }

        return $found;
    }

    /** @param  array<Address>  $addresses */
    private static function one(#[\SensitiveParameter] array $addresses, string $what): ?string
    {
        if (count($addresses) > 1) {
            throw self::wrong('The mail has '.count($addresses)." {$what}.", 'Galantis takes one. Leave the others out.');
        }

        return $addresses === [] ? null : reset($addresses)->toString();
    }

    /**
     * The words in UTF-8, the one character set the API reads.
     *
     * @param  resource|string|null  $body
     */
    private static function words(#[\SensitiveParameter] mixed $body, ?string $charset): ?string
    {
        if (is_resource($body)) {
            if (stream_get_meta_data($body)['seekable']) {
                rewind($body);
            }
            $body = (string) stream_get_contents($body);
        }
        if ($body === null || in_array(strtolower($charset ?? 'utf-8'), ['utf-8', 'utf8', 'us-ascii'], true)) {
            return $body;
        }
        // For a set it does not know, and for signs that are not in it, it warns and gives false.
        set_error_handler(static fn (): bool => true);
        try {
            $words = function_exists('iconv') ? iconv((string) $charset, 'UTF-8', $body) : false;
        } finally {
            restore_error_handler();
        }

        return $words !== false ? $words : throw self::wrong('The words of the mail cannot be read in their character set, '.Options::named((string) $charset).'.', 'Give them in UTF-8.');
    }

    /** @return array{string|null, array<string, string>, list<array{name: string, value: string}>, array{idempotencyKey?: string}} what the mail is for, its own headers, its tags and the key the app gave it */
    private function headed(Email $mail): array
    {
        $category = $this->category;
        $headers = [];
        $tags = [];
        $options = [];
        $plain = 0;
        foreach ($mail->getHeaders()->all() as $header) {
            $name = $header->getName();
            $small = strtolower($name);
            $value = $header instanceof UnstructuredHeader && ! $header instanceof ParameterizedHeader ? $header->getValue() : $header->getBodyAsString();
            if ($header instanceof TagHeader) {
                // The API gives each tag a name, and takes a name once.
                $tags[] = ['name' => ++$plain === 1 ? 'tag' : "tag-{$plain}", 'value' => $value];
            } elseif ($header instanceof MetadataHeader) {
                $tags[] = ['name' => $header->getKey(), 'value' => $value];
            } elseif (str_starts_with($small, self::OUR_TAG)) {
                $tags[] = ['name' => substr($name, strlen(self::OUR_TAG)), 'value' => $value];
            } elseif ($small === self::OURS.'category') {
                $category = $value;
            } elseif ($small === self::OURS.'idempotency-key') {
                $options = ['idempotencyKey' => $value];
            } elseif (str_starts_with($small, self::OURS)) {
                throw self::wrong(Options::named($name).' is no header of this package.', 'Write `X-Galantis-Category`, `X-Galantis-Tag-<name>` or `X-Galantis-Idempotency-Key`.');
            } elseif (! in_array($small, self::NOT_OF_THE_APP, true)) {
                if (isset($headers[$small])) {
                    throw self::wrong('The header '.Options::named($name).' stands twice in the mail.', 'Give each header once.');
                }
                $headers[$small] = [$name, $value];
            }
        }

        return [$category, array_column($headers, 1, 0), $tags, $options];
    }

    /**
     * The files of the mail and its html. A file the html names, by its name or by its id, gets an id made of its
     * place and its bytes, and the html follows: Symfony makes another id each time, and a job that runs again has
     * to make the same call. Any other file is one to open.
     *
     * @return array{list<array<string, string>>, string|null}
     */
    private static function files(Email $mail, #[\SensitiveParameter] ?string $html): array
    {
        $files = [];
        $known = [];
        foreach ($mail->getAttachments() as $part) {
            $headers = $part->getPreparedHeaders();
            $said = (string) $headers->getHeaderParameter('Content-Disposition', 'filename');
            $type = self::typeOf($part);
            // This one says nothing: the API reads the type from the name and the bytes.
            $says = $type !== 'application/octet-stream';
            // Twig names a picture by its path. What has no name gets one: every file of a message has one.
            $name = substr((string) strrchr("/{$said}", '/'), 1);
            $name = $name === '' ? self::nameAt(count($files), $type) : $name;
            foreach ([$said, $headers->getHeaderParameter('Content-Type', 'name'), $part->hasContentId() ? $part->getContentId() : null] as $one) {
                if ($one !== null && $one !== '') {
                    $known[$one] ??= count($files);
                }
            }
            $files[] = ['filename' => $name, 'content' => base64_encode($part->getBody())] + ($says ? ['content_type' => $type] : []);
        }
        if ($known === [] || $html === null) {
            return [$files, $html];
        }

        // The longest first, and only as a whole: `logo` is not in `cid:logo.png`.
        uksort($known, static fn (int|string $one, int|string $other): int => strlen((string) $other) <=> strlen((string) $one));
        $names = implode('|', array_map(static fn (int|string $one): string => preg_quote((string) $one, '~'), array_keys($known)));
        // Behind it stands a quote, also one that is written as a code: Blade and Twig write `&#039;`.
        $html = preg_replace_callback("~(?i:(?<![a-z0-9])cid:)({$names})(?=[\"'\\s)>]|&(?:quot|apos|#0*3[49]|#[xX]0*2[27]);|$)~", static function (array $found) use (&$files, $known): string {
            $at = $known[$found[1]];
            if (preg_match(self::BY_CHANCE, $files[$at]['filename']) === 1) {
                $files[$at]['filename'] = self::nameAt($at, $files[$at]['content_type'] ?? '');
            }
            $files[$at]['content_id'] = 'file-'.($at + 1).'-'.substr(hash('sha256', $files[$at]['content']), 0, 32);

            return "cid:{$files[$at]['content_id']}";
        }, $html);

        return [array_values($files), $html ?? throw self::wrong('The html of the mail cannot be read.', 'Give it in UTF-8.')];
    }

    /** A name for a file by its place in the mail, with the ending of its type where that has one. */
    private static function nameAt(int $at, string $type): string
    {
        // The type that says nothing has endings too, such as `bin`.
        $ending = $type === 'application/octet-stream' ? null : MimeTypes::getDefault()->getExtensions($type)[0] ?? null;

        return 'file-'.($at + 1).($ending === null ? '' : ".{$ending}");
    }

    /** The type of a file with all that stands behind it but its name. The API says what it does not take of it. */
    private static function typeOf(DataPart $part): string
    {
        $type = $part->getMediaType().'/'.$part->getMediaSubtype();
        $header = $part->getPreparedHeaders()->get('Content-Type');
        foreach ($header instanceof ParameterizedHeader ? $header->getParameters() : [] as $name => $value) {
            $type .= $name === 'name' ? '' : "; {$name}={$value}";
        }

        return $type;
    }

    /** A fault of the mail itself, found before anything went out. */
    private static function wrong(string $message, string $fix): GalantisError
    {
        return new GalantisError('request_invalid', $message, "{$fix} Nothing was sent.");
    }

    /** An answer with a word that is not known here. Without a key of the app nobody can send this mail again with the same one. */
    private static function notKnown(string $status, #[\SensitiveParameter] ?string $key): GalantisError
    {
        $error = Failure::answerUnreadable('This version of the package does not know the `status` of the message, '.Options::named($status).'.');

        return $key === null
            ? new GalantisError($error->code, $error->getMessage(), $error->fix.' '.GalantisMailException::NO_KEY_TO_SEND_AGAIN)
            : Failure::keyed($error, $key);
    }

    /** The code is the reason of the decision, the word to branch on. An answer without one is `message_refused`. */
    private static function refused(#[\SensitiveParameter] MessageSendResult $answer): GalantisError
    {
        $message = "Message {$answer->id} was refused, and nobody got it.";

        return new GalantisError(
            code: $answer->decision->reason ?? 'message_refused',
            message: $message,
            fix: $answer->decision->fix ?? 'Look at the message in your console: it says why.',
            status: 202,
            docs_url: $answer->decision->docs_url,
            plan_url: $answer->decision->plan_url,
            details: $answer->decision->reason === null ? [] : [['pointer' => '', 'rule' => $answer->decision->reason, 'message' => $message]],
        );
    }
}
