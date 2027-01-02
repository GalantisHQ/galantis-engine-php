## Galantis Engine

The package `galantis/galantis` sends email and WhatsApp messages with Galantis Engine. Its skill `galantis-engine-development` says more.

- To send the mail of the app with it, when the user asks for that: in `config/mail.php`, `'default' => 'galantis'` and the mailer `'galantis' => ['transport' => 'galantis', 'category' => 'transactional']`; in `config/services.php`, `'galantis' => ['key' => env('GALANTIS_API_KEY')]`. The code that sends the mail stays as it is.
- One message from code. An email address in `to` makes it an email, and a phone number a WhatsApp message, without a `subject`:

@verbatim
<code-snippet name="Send one message" lang="php">
$message = $galantis->messages->send(['to' => 'ada@example.com', 'subject' => 'Your order 1001 is packed', 'text' => 'Hi Ada, your order 1001 leaves today.', 'category' => 'transactional']);
</code-snippet>
@endverbatim

- `$galantis` is `new \Galantis\Galantis(config('services.galantis.key'))`. Ask the user before a program sends with a live key.
- Test on this machine, where nobody gets it: `npx mocksend run -- composer run dev`, or `npx mocksend run -- php artisan serve --no-reload`. Both need Node.js. Started without Mocksend, the app uses the key of its `.env`, which can be a real one. Read the message with `npx mocksend wait --to ada@example.com --json`.
