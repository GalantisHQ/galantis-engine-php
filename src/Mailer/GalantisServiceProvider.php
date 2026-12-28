<?php

declare(strict_types=1);

namespace Galantis\Mailer;

use Galantis\Galantis;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Mail\MailManager;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Support\ServiceProvider;

/** Gives a Laravel app the mail transport `galantis`. Laravel finds it by itself. */
final class GalantisServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->callAfterResolving('mail.manager', static function (MailManager $mail): void {
            $mail->extend('galantis', static function (array $config) use ($mail): GalantisTransport {
                // The app of this moment: a server can give each request a copy with settings of its own.
                $key = $mail->getApplication()->make('config')->get('services.galantis.key');
                if (! is_string($key) || $key === '') {
                    throw new \InvalidArgumentException('The mailer of Galantis has no key. Put the key of your project in `services.galantis.key`.');
                }
                $options = GalantisTransport::options($config['base_url'] ?? null, $config['timeout'] ?? null, $config['max_retries'] ?? null);

                return new GalantisTransport(new Galantis(['apiKey' => $key] + $options), $config['category'] ?? null);
            });
        });
        $this->callAfterResolving('events', static function (Dispatcher $events): void {
            // The worker says this before it gives the job back to the queue, and it gives back none that has failed.
            $events->listen(JobExceptionOccurred::class, static function (JobExceptionOccurred $event): void {
                $job = $event->job;
                if ($event->exception instanceof GalantisMailException && ! $job->hasFailed() && ! $job->isDeleted() && ! $job->isReleased()) {
                    $job->fail($event->exception);
                }
            });
        });
    }
}
