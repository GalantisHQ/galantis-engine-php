<?php

declare(strict_types=1);

namespace Galantis\Internal;

use Galantis\Api\Operations;

/**
 * What `messages->send` to a test recipient answers where the client has no key. It is made here, so a
 * first try needs no account, and it says so: `simulated` is true. With a key the API answers.
 */
final class Simulated
{
    private const CONTENTS = ['text', 'media', 'template', 'content_item_version'];

    /** What can stand below a `text`. Who stopped any of your messages gets none of them. */
    private const BELOW_A_TEXT = ['buttons', 'list', 'link_button', 'flow'];

    private const ADMITTED = ['admitted' => true, 'gate' => null, 'reason' => null, 'fix' => null, 'docs_url' => null, 'plan_url' => null];

    private const WINDOW_CLOSED = [
        'admitted' => false,
        'gate' => 'window',
        'reason' => 'whatsapp_window_closed',
        ...Operations::REFUSALS['whatsapp_window_closed'],
        'plan_url' => null,
    ];

    private const OPTED_OUT = [
        'admitted' => false,
        'gate' => 'consent',
        'reason' => 'consent_revoked',
        ...Operations::REFUSALS['consent_revoked'],
        'plan_url' => null,
    ];

    private const SUPPRESSED = [
        'admitted' => false,
        'gate' => 'suppression',
        'reason' => 'recipient_suppressed',
        ...Operations::REFUSALS['recipient_suppressed'],
        'plan_url' => null,
    ];

    /** The longest html, in bytes, of which the answer says nothing. */
    private const USUAL_HTML_BYTES = 92_160;

    /** What the API says of a longer one, in English. */
    private const LONG_HTML_NOTE = 'Mail programs, Gmail among them, cut an e-mail off near 102 KB and hide the rest behind a link. Put what must be seen above that point. The unsubscribe line of Galantis is at the top of this e-mail.';

    /**
     * The answer to a message to a test recipient, or null for any other address: another e-mail address,
     * or a number, which is never one.
     */
    public static function answer(#[\SensitiveParameter] array $fields): ?object
    {
        $known = self::byEmail($fields) ?? self::onWhatsApp($fields);
        if ($known === null) {
            return null;
        }
        ['channel' => $channel, 'recipient' => $recipient, 'outcome' => $outcome, 'decision' => $decision] = $known;

        $answer = [
            'id' => Request::uuid(),
            // The version of an e-mail template: there is no project to have one.
            'content_item_version' => null,
            'idempotency' => [
                'applied' => false,
                'honoured_until' => null,
                'fix' => 'Nothing is kept of a message without a key of a project. Use one, and the package sends an Idempotency-Key with every message.',
            ],
            'magic_recipient' => ['recipient' => $recipient, 'outcome' => $outcome, 'environment' => 'sandbox'],
            'simulated' => true,
        ];
        if ($known['subjectFromText']) {
            $answer['subject_from_text'] = true;
        }
        if ($known['longHtml'] !== null) {
            $answer['long_html'] = $known['longHtml'];
        }
        if (array_key_exists('scheduled_at', $fields)) {
            $answer += ['status' => 'scheduled', 'scheduled_at' => self::inUtc($fields['scheduled_at'])];
        } else {
            $isNamed = self::isGiven($fields['channel'] ?? null) || self::isGiven($fields['channel_account_id'] ?? null);
            $answer += [
                'status' => $decision['admitted'] ? 'queued' : 'refused',
                'channel' => $channel,
                // No number and no sender of yours: there is no project to have one.
                'channel_account_id' => null,
                'channel_choice' => self::choiceOf($channel, $decision, $isNamed),
                'decision' => $decision,
            ];
        }

        return Answers::read((array) Operations::ALL['sendMessage']['answer'], json_decode((string) json_encode($answer)), '');
    }

    /** @return array{channel: string, recipient: string, outcome: string, decision: array<string, mixed>, subjectFromText: bool, longHtml: array{bytes: int, note: string}|null}|null */
    private static function byEmail(#[\SensitiveParameter] array $fields): ?array
    {
        $recipient = self::addressIn($fields['to'] ?? null);
        // A copy goes to an address of its own, and what is decided of that one the API says.
        if ($recipient === null || self::isGiven($fields['cc'] ?? null) || self::isGiven($fields['bcc'] ?? null)) {
            return null;
        }

        if (self::isGiven($fields['channel'] ?? null) && $fields['channel'] !== 'email') {
            throw Failure::requestInvalid('A message to an e-mail address leaves on the channel `email` alone.');
        }
        $hasBody = self::isGiven($fields['html'] ?? null) || self::isGiven($fields['text'] ?? null);
        $isStored = self::namesOneTemplate($fields);
        // A subject may stand beside a template, and takes the place of its own.
        if ($isStored === $hasBody || self::isGiven($fields['media'] ?? null)) {
            throw Failure::requestInvalid('An e-mail has `html`, `text` or both, or it has one stored template and neither of them: `template` with its `id`, or `content_item_version`.');
        }
        $subjectFromText = ! $isStored && ! self::isGiven($fields['subject'] ?? null);
        $text = $fields['text'] ?? null;
        if ($subjectFromText && ! (is_string($text) && trim($text) !== '')) {
            throw Failure::requestInvalid('An e-mail has a `subject`. Only where it has a `text` may you leave it out: the first line is then the subject.');
        }

        return [
            'channel' => 'email',
            'recipient' => $recipient,
            'outcome' => Operations::MAGIC_EMAILS[$recipient],
            'decision' => str_starts_with($recipient, 'suppressed@') ? self::SUPPRESSED : self::ADMITTED,
            'subjectFromText' => $subjectFromText,
            'longHtml' => self::longHtmlOf($fields),
        ];
    }

    /**
     * What is said of an html a mail program cuts off. The API refuses a marketing one of that length.
     *
     * @return array{bytes: int, note: string}|null
     */
    private static function longHtmlOf(#[\SensitiveParameter] array $fields): ?array
    {
        $html = $fields['html'] ?? null;
        $bytes = is_string($html) ? strlen($html) : 0;

        return $bytes <= self::USUAL_HTML_BYTES || ($fields['category'] ?? null) === 'marketing'
            ? null
            : ['bytes' => $bytes, 'note' => self::LONG_HTML_NOTE];
    }

    /** The test address `to` names: in any case, with or without a label, and also as a list of one. */
    private static function addressIn(#[\SensitiveParameter] mixed $to): ?string
    {
        $one = is_array($to) && array_is_list($to) && count($to) === 1 ? $to[0] : $to;
        if (! is_string($one)) {
            return null;
        }
        $address = (string) preg_replace('/\A([a-z]+)\+[^\s@]*@/', '$1@', strtolower($one));

        return isset(Operations::MAGIC_EMAILS[$address]) ? $address : null;
    }

    /** Whether an e-mail names one stored template. A template of WhatsApp is none, and is refused. */
    private static function namesOneTemplate(#[\SensitiveParameter] array $fields): bool
    {
        $template = $fields['template'] ?? null;
        $hasVersion = self::isGiven($fields['content_item_version'] ?? null);
        if (! self::isGiven($template)) {
            return $hasVersion;
        }
        $named = (array) $template;
        $isOfWhatsApp = self::isGiven($named['name'] ?? null) || self::isGiven($named['language'] ?? null);
        if (! self::isGiven($named['id'] ?? null) || $isOfWhatsApp || $hasVersion) {
            throw Failure::requestInvalid('An e-mail names a stored template by one id: `template` with its `id` alone, or `content_item_version`.');
        }

        return true;
    }

    /** @return array{channel: string, recipient: string, outcome: string, decision: array<string, mixed>, subjectFromText: bool, longHtml: array{bytes: int, note: string}|null}|null */
    private static function onWhatsApp(#[\SensitiveParameter] array $fields): ?array
    {
        $to = $fields['to'] ?? null;
        if (! is_string($to) || ! isset(Operations::MAGIC_RECIPIENTS[$to])) {
            return null;
        }
        $given = array_values(array_intersect(self::CONTENTS, array_keys($fields)));
        if (count($given) !== 1) {
            throw Failure::requestInvalid('A message has exactly one of `text`, `media`, `template` and `content_item_version`.');
        }
        $below = array_filter(self::BELOW_A_TEXT, static fn (string $name): bool => self::isGiven($fields[$name] ?? null));
        if (count($below) > ($given[0] === 'text' ? 1 : 0)) {
            throw Failure::requestInvalid('Beside a `text` a message has one of `buttons`, `list`, `link_button` and `flow`, and beside anything else none.');
        }

        return [
            'channel' => 'whatsapp',
            'recipient' => $to,
            'outcome' => Operations::MAGIC_RECIPIENTS[$to],
            'decision' => self::decide($to, $given[0], $fields),
            'subjectFromText' => false,
            'longHtml' => null,
        ];
    }

    /** @return array<string, mixed> */
    private static function decide(string $to, string $content, #[\SensitiveParameter] array $fields): array
    {
        $isTemplate = $content === 'template' || $content === 'content_item_version';

        return match (true) {
            $to === 'wa:24h-window-closed' && ! $isTemplate => self::WINDOW_CLOSED,
            $to === 'wa:opted-out' && ($isTemplate || self::isMoreThanAnAnswer($fields)) => self::OPTED_OUT,
            default => self::ADMITTED,
        };
    }

    /**
     * Whether the message has something below its text, or is a voice note. An audio file is refused by the
     * API too, but which file an id names, only the API knows.
     */
    private static function isMoreThanAnAnswer(#[\SensitiveParameter] array $fields): bool
    {
        $media = $fields['media'] ?? null;
        if (is_array($media) && ($media['voice'] ?? null) === true) {
            return true;
        }
        foreach (self::BELOW_A_TEXT as $name) {
            if (self::isGiven($fields[$name] ?? null)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A channel the person closed to the message is no lawful one. Any other refusal says nothing about
     * the channel.
     *
     * @param  array<string, mixed>  $decision
     * @return array{picked: string|null, reason: string, skipped: list<array{channel: string, reason: mixed}>}
     */
    private static function choiceOf(string $channel, array $decision, bool $isNamed): array
    {
        return match (true) {
            $isNamed => ['picked' => $channel, 'reason' => 'named', 'skipped' => []],
            in_array($decision['gate'], ['consent', 'suppression'], true) => [
                'picked' => null,
                'reason' => 'no_lawful_channel',
                'skipped' => [['channel' => $channel, 'reason' => $decision['reason']]],
            ],
            default => ['picked' => $channel, 'reason' => 'first_lawful', 'skipped' => []],
        };
    }

    /** Whether a field says something: the API reads an empty one as left out. */
    private static function isGiven(#[\SensitiveParameter] mixed $value): bool
    {
        return ! in_array($value, [null, '', []], true);
    }

    private static function inUtc(#[\SensitiveParameter] mixed $at): string
    {
        // Without its offset it would be read in the time zone of this machine.
        if (is_string($at) && preg_match('/^(\d{4}-\d{2}-\d{2})T\d{2}:\d{2}(?::\d{2}(?:\.\d+)?)?(?:Z|[+-]\d{2}:\d{2})$/D', $at, $parts) === 1) {
            $time = date_create_immutable($at);
            // PHP reads 31 February as a day of March.
            if ($time !== false && $time->format('Y-m-d') === $parts[1]) {
                return $time->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z');
            }
        }
        throw Failure::requestInvalid('`scheduled_at` is a date and a time with its offset from UTC, or `Z`.');
    }
}
