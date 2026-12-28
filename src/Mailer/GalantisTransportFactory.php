<?php

declare(strict_types=1);

namespace Galantis\Mailer;

use Galantis\Galantis;
use Symfony\Component\Mailer\Exception\UnsupportedSchemeException;
use Symfony\Component\Mailer\Transport\AbstractTransportFactory;
use Symfony\Component\Mailer\Transport\Dsn;
use Symfony\Component\Mailer\Transport\TransportInterface;

/** Makes the transport of `galantis+api://KEY@default?category=transactional`. `galantis://` is the same. */
final class GalantisTransportFactory extends AbstractTransportFactory
{
    public function create(#[\SensitiveParameter] Dsn $dsn): TransportInterface
    {
        if (! $this->supports($dsn)) {
            throw new UnsupportedSchemeException($dsn, 'galantis', $this->getSupportedSchemes());
        }
        $baseUrl = null;
        $host = $dsn->getHost();
        if ($host !== 'default') {
            $host .= $dsn->getPort() === null ? '' : ":{$dsn->getPort()}";
            $baseUrl = "https://{$host}";
        }
        $options = GalantisTransport::options($baseUrl, $dsn->getOption('timeout'), $dsn->getOption('max_retries'));

        return new GalantisTransport(new Galantis(['apiKey' => $this->getUser($dsn)] + $options), $dsn->getOption('category'), $this->dispatcher, $this->logger, $host);
    }

    protected function getSupportedSchemes(): array
    {
        return ['galantis', 'galantis+api'];
    }
}
