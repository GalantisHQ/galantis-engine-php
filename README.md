[![Galantis Engine for PHP](https://raw.githubusercontent.com/GalantisHQ/galantis-engine-php/main/.github/cover.png)](https://www.galantis.com/engine)

# Galantis Engine for PHP

[![Packagist version](https://img.shields.io/packagist/v/galantis/galantis?label=packagist&color=143cff)](https://packagist.org/packages/galantis/galantis) [![PHP 8.2 or later](https://img.shields.io/badge/PHP-8.2%2B-143cff)](composer.json) [![License: MIT](https://img.shields.io/badge/license-MIT-143cff)](LICENSE)

[Galantis Engine](https://www.galantis.com/engine) · [Documentation](https://www.galantis.com/engine/docs) · [Get an API key](https://console.engine.galantis.com/sign-up)

Send email and WhatsApp messages from PHP, Laravel or Symfony with one API, follow what happened to each one, and read the WhatsApp answers in your code. Receiving email opens soon.

This is the package of the Galantis Engine API for PHP. It has types for every call but the download of
a file somebody sent you, which answers no JSON, and it needs nothing but PHP 8.2 or later.

```sh
composer require galantis/galantis
```

## Your first email, without an account

```php
<?php

use Galantis\Galantis;

require 'vendor/autoload.php';

$galantis = new Galantis();

$message = $galantis->messages->send([
    'to' => 'delivered@test.galantisemail.com',
    'subject' => 'Your order 1001 is packed',
    'text' => 'Hi Ada, your order 1001 leaves today.',
]);

echo $message->status; // queued
```

That address is a test recipient: it stands for a person whose mailbox takes everything. Without a key
the package answers for it by itself, and nothing leaves your machine: `$message->simulated` is true.

An answer is an object with the names the API gives its fields.

## A message that is refused

Another test address shows you what a refusal looks like. A refused message is an answer and not an
error, so your program can read why:

```php
$message = $galantis->messages->send([
    'to' => 'suppressed@test.galantisemail.com',
    'subject' => 'Your order 1001 is packed',
    'text' => 'Hi Ada, your order 1001 leaves today.',
]);

if ($message->status === 'refused') {
    echo $message->decision->reason; // recipient_suppressed
    echo $message->decision->fix; // what to do about it
}
```

Two more are `bounced` and `complained`, at the same host. To tell your own tests apart, put a label
before the `@`, such as `+order-1001`.

## The same call on WhatsApp

A phone number in `to` makes it a WhatsApp message, and so does the name of a test recipient. It has a
`text` and no subject:

```php
$message = $galantis->messages->send(['to' => 'wa:delivered', 'text' => 'Your parcel arrives today.']);

echo $message->status; // queued
```

`wa:24h-window-closed` refuses a text, with the reason `whatsapp_window_closed`: outside the 24 hours
after somebody wrote to you, only an approved message template may go to them.

## With a key

Make a sandbox key in the console of Galantis Engine and put it in your environment:

```sh
export GALANTIS_API_KEY="your sandbox key"
```

The same program now talks to the API. In the sandbox no message reaches a person. A production key
sends for real; nothing else in your program changes.

A program with more than one key gives each client its own:

```php
$galantis = new Galantis(['apiKey' => $key, 'timeout' => 10, 'maxRetries' => 3]);
```

`timeout` is how many seconds one attempt may take: 30 unless you say otherwise. `maxRetries` is how
often a call is made again after a failure that can pass, such as a lost connection: twice unless you
say otherwise.

## Test on your own machine

Mocksend stands in for the API on your own machine. Let it start your app:

```sh
npx mocksend run -- <the command that starts your app>
```

Your app gets `GALANTIS_API_KEY` and `GALANTIS_BASE_URL` from it, and nothing in your code changes.
`GALANTIS_BASE_URL` takes an address of this machine, such as `http://localhost:4800`, and with the key of
Mocksend also a container by its name, over plain http. Empty is the same as not set. With any other value
every call fails and nothing is sent. An address in your code, `baseUrl`, wins over it.

In a Laravel app that is `npx mocksend run -- composer run dev`, or the same with `php artisan serve`. Laravel
keeps the two from the server it starts, and the provider of this package hands them on. If you keep Laravel
from finding that provider, with `dont-discover` in your `composer.json`, start `php artisan serve` with
`--no-reload`: without it your app uses the key of its `.env`.

In a Symfony app it is `npx mocksend run -- symfony serve`. The mailer keeps the key that stands in
`MAILER_DSN`. With this value it takes the one of Mocksend too:

```sh
MAILER_DSN="galantis+api://${GALANTIS_API_KEY}@default?category=transactional"
```

## The fields of a call

The parts of an address come first, by their place. The fields follow in one array:

```php
$galantis->contacts->update($contactId, ['first_name' => 'Ada', 'last_name' => null]);
```

`null` is a value: it empties a field. Leave a field out to say nothing of it. Write an object with
nothing in it as `(object) []`: PHP sends `[]` as a list.

The types of the answers are in `Galantis\Api`. A field the API left out is `null` there. A list of
words that can still grow, such as the status of a message, is a text; a closed one is an enum:

```php
use Galantis\Api\FlowSummaryStatus;

foreach ($galantis->flows->list() as $flow) {
    if ($flow->status === FlowSummaryStatus::Active) {
        echo $flow->id;
    }
}
```

A word the API learned after this version was made comes as a text, so your program goes on.

## Wait for what becomes of it

A message is queued first and delivered a moment later:

```php
$sent = $galantis->messages->send([
    'to' => 'delivered@test.galantisemail.com',
    'subject' => 'Your order 1001 is packed',
    'text' => 'Hi Ada, your order 1001 leaves today.',
]);

$message = $galantis->messages->wait($sent->id);

echo $message->status; // delivered
```

`wait` gives you the message once it is delivered, read, failed, refused or canceled. It waits for a
minute, or for the time you give it: `['timeout' => 30]`. It needs a key. For more than a few messages,
use a webhook.

## Errors

Every call that fails throws a `GalantisError`. It says what went wrong and what to do about it:

```php
use Galantis\Galantis;
use Galantis\GalantisError;

$galantis = new Galantis();

try {
    $galantis->messages->send(['to' => '555-0111', 'text' => 'Your parcel arrives today.']);
} catch (GalantisError $error) {
    echo $error->code; // the word to branch on
    echo $error->fix; // what to do, as a sentence
    echo $error->docs_url; // the page that explains it, or null
    echo $error->plan_url; // where a larger plan takes it away, or null
    echo $error->requestId; // our support finds the call by it, or null
}
```

`fix` is the sentence of the API. What it calls `Idempotency-Key`, `Retry-After` and `X-Request-Id` is
`idempotencyKey`, `retryAfter` and `requestId` of the error, and a field it names, such as `subject`,
stands in `$error->details[0]`.

A call that changes something is carried out once, however often it is sent again within 24 hours and
with the same key of your project: the package gives each one an `Idempotency-Key`. When a
connection is lost for longer than the retries last, the error has that key. Make the same call again
with it, unchanged:

```php
$galantis->messages->send($fields, ['idempotencyKey' => $error->idempotencyKey]);
```

After those 24 hours, or with another key of your project, it is a new call, and a message is sent
again. Look for it first, with `messages->list`.

You can also give a key of your own from the start, such as `order-1001-confirmed`: 8 to 128 characters,
and another one for each message.

## Lists

Walk a list to read every item. The package asks for the next page when you get there:

```php
foreach ($galantis->messages->list() as $message) {
    echo $message->id, ' ', $message->status, "\n";
}
```

Or read one page:

```php
$page = $galantis->messages->list(['limit' => 20]);

echo count($page->data), ' ', $page->meta->next_cursor;
```

## Files

Open a file by its path, or give the bytes you hold with a name and a kind:

```php
use Galantis\File;

$file = $galantis->media->upload(['file' => File::open('photo.jpg'), 'delete_after_days' => 7]);

$list = $galantis->media->upload(['file' => new File($bytes, 'price-list.pdf', 'application/pdf')]);
```

A file is read into memory whole. A stream is refused, because it cannot be sent again after a failure.

## More than one project

A key works in one project. To make projects from a program, and to list them, make an account key in the
console of Galantis Engine and give it to a client of its own. It opens these calls and sends nothing:

```php
$account = new Galantis(getenv('GALANTIS_ACCOUNT_KEY'));

$project = $account->projects->create(['name' => 'Shop in Belgium']);
$projects = $account->projects->list();
```

## Webhooks

Galantis calls your endpoint when something happens, such as a message that arrives. Anyone can call
that address, so check each request before you use it. Give the body as it came in, before anything
parses it:

```php
use Galantis\Galantis;
use Galantis\GalantisError;

$galantis = new Galantis();
$body = file_get_contents('php://input');

try {
    $galantis->webhooks->verify($body, getallheaders(), getenv('GALANTIS_WEBHOOK_SECRET'));
} catch (GalantisError) {
    http_response_code(400);
    exit;
}

$delivered = json_decode($body, true);
error_log($delivered['event']);
```

`verify` gives nothing back and throws when the request is not from us, is older than five minutes, or
names another event in its header `Galantis-Event-Id` than in its body. A body that names no event, such
as that of a test, is taken whatever that header says. The secret is the one you were shown when you made
the endpoint. One event can arrive more than once: it has the same `event_id` in `data` each time.
Skip one by that id, for the signature covers the body and not the header.

## The mail of a Laravel or Symfony app

An app that sends mail already can send it through Galantis after a change of its settings alone. In
Laravel, choose the mailer and say what your mail is for:

```php
// config/mail.php
'default' => 'galantis',
'mailers' => [
    'galantis' => ['transport' => 'galantis', 'category' => 'transactional'],
],

// config/services.php
'galantis' => ['key' => env('GALANTIS_API_KEY')],
```

In Symfony, name the factory once and put the address in your environment:

```yaml
# config/services.yaml
services:
  Galantis\Mailer\GalantisTransportFactory:
    arguments: ['@event_dispatcher']
    tags: [mailer.transport_factory]
```

```sh
MAILER_DSN="galantis+api://YOUR_KEY@default?category=transactional"
```

Files, pictures in the html, the reply address, tags and metadata go along. One mail says its own
category in the header `X-Galantis-Category`, and a tag in `X-Galantis-Tag-<name>`:

```php
Mail::html('<p>It leaves today.</p>', function ($message) {
    $message->to('ada@example.com')->subject('Your order')->attach('invoice.pdf');
    $message->getHeaders()->addTextHeader('X-Galantis-Tag-kind', 'order');
});
```

- **Several addresses in To.** The first is `to` and the others go in front of `cc`: everybody sees them.
  The names of people in To, Cc and Bcc are left out. A mail has at least one address in To, and goes to at most 11 people, Cc and Bcc counted.
- **An address that stands twice** gets the mail once: To comes before Cc, and Cc before Bcc.
- **One From and one reply address.** More of either is an error. Laravel adds the `reply_to` of
  `config/mail.php` to the one a mail has, and that makes two: give one of them.
- **Each person counts** as one message in your plan, Cc and Bcc too.
- **A mail without a subject** gets the first line of its text as its subject. With html alone it is refused.
- **Headers.** Your own go along where the API takes them. `Message-ID`, `Date`, `Sender` and
  `Return-Path` are left out: Galantis writes its own.
- **A job that runs again** sends a new mail, unless the mail has a key of its own in the header
  `X-Galantis-Idempotency-Key`: see below.
- **A list of mailers** (`failover`, `roundrobin`) is no place for mail that somebody can say no to, such as
  marketing: the other mailers do not know who said no to you. The list stops at a refusal. Without an answer,
  or with 429 or 500 and up, it goes on with the next mailer: that mail can go out twice, and `failover` sends
  your other mail by that mailer too, until it fails or your process ends. `roundrobin` gives every mailer a
  part of your mail from the start. Send such mail by our mailer alone, as `Mail::mailer('galantis')` does.
- **A slow answer.** `timeout` and `max_retries` of the mailer, or behind the `?` of the address, say how long
  it waits. After an answer 429 it can wait up to a minute before each new attempt. In a queue, see below.
- **A refusal** is a `Galantis\Mailer\GalantisMailException`. One person who may not get the mail stops it for
  all. A `catch` of Symfony's `TransportExceptionInterface` alone does not catch it. An answer that cannot be read
  is one too, and so is one with a status the package does not know: its text then says that the mail may have gone
  out. It is final in a queue too: Laravel marks the job as failed, and Messenger of Symfony does not try it again.
- **No answer**, or 429 or 500 and up, is a `Galantis\Mailer\GalantisTransportException`. Catch both. The message
  says the code, the rule and what to do, and `getPrevious()` is the `GalantisError`:

```text
Galantis did not take the mail: This request does not say what kind of message it is, so nothing was sent. (code `validation_failed`, rule `category_required` at `/category`) <what to do about it>
```

Give a mail that leaves from a queue a key of its own, 8 to 128 characters, made of the id of the order and
the kind of mail and never of an address. A job that runs again within 24 hours then sends nothing twice. In a Laravel
`Mailable`:

```php
public function headers(): Headers
{
    return new Headers(text: ['X-Galantis-Idempotency-Key' => "order-{$this->order->id}-shipped"]);
}
```

The header is not in the mail we send. One key is for one mail to the same people. It keeps a refusal
too: once you have done what the refusal says, send the mail with another key.

One mail can take three and a half minutes: three attempts of 30 seconds, and up to a minute before the second and
before the third. A queue that lets a job run for a shorter time ends it halfway. Then no error says what became of the
mail, and without a key of its own the next run sends it again as a new one. Let such a job run for four minutes, or
let the mailer make one short attempt and the queue the next one:

```php
// config/mail.php
'galantis' => ['transport' => 'galantis', 'category' => 'transactional', 'timeout' => 15, 'max_retries' => 0],
```

In Symfony that is `&timeout=15&max_retries=0` behind the address.

## Limits

- One attempt takes 30 seconds at the most, and a call is made again twice. Both are yours to change.
- Your project can make so many calls in a while. When it made more, the API says when to call again,
  and the package waits for that, up to a minute. Where the API says no time, waiting does not help: the
  call fails with the code `too_many_requests`.
- A batch holds up to 100 messages.
- `$galantis->limits->get()` says what your project may do, and `$galantis->usage->get()` what it did.
- The package reaches the network with `ext-curl`. A PHP without it uses its own streams, which need
  `ext-openssl` and `allow_url_fopen`.
- With `ext-curl` a proxy is taken from `HTTPS_PROXY`. The streams of PHP take none.

## For coding agents

The package tells your coding agent how to send with it, and how to test that on your own machine.
With Laravel Boost, tick `galantis/galantis` when `php artisan boost:install` asks, or put
`"packages": ["galantis/galantis"]` in `boost.json` and run `php artisan boost:update`. Symfony Mate takes it
along at `vendor/bin/mate discover`.

## Documentation and help

- [Galantis Engine](https://www.galantis.com/engine): email and WhatsApp with one API
- [Documentation](https://www.galantis.com/engine/docs) and [every error with its fix](https://www.galantis.com/engine/messaging/errors)
- For AI assistants and coding agents: [llms.txt](https://www.galantis.com/engine/llms.txt). Every page of the documentation is also there as Markdown: add `.md` to its address
- Questions: support@galantis.com, or [an issue on GitHub](https://github.com/GalantisHQ/galantis-engine-php/issues)

## License

[MIT](LICENSE). Galantis is a trade name of DigiFist BV, Antwerp, Belgium.
