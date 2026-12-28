<?php

namespace Lle\CruditTranslationProvider\Provider;

use Symfony\Component\Translation\Exception\InvalidArgumentException;
use Symfony\Component\Translation\Exception\UnsupportedSchemeException;
use Symfony\Component\Translation\Provider\AbstractProviderFactory;
use Symfony\Component\Translation\Provider\Dsn;
use Symfony\Component\Translation\Provider\ProviderInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

class CruditProviderFactory extends AbstractProviderFactory
{
    public const SCHEME = 'crudit';

    /** DSN option to reach a local crudit-studio over plain http (defaults to https). */
    public const OPTION_SCHEME = 'scheme';

    /** Hosts allowed to be reached over plain http: the Bearer token would travel unencrypted otherwise. */
    private const LOOPBACK_HOSTS = ['localhost', '127.0.0.1', '[::1]'];

    private const API_PATH = '/api/project/translation/';

    public function __construct(
        protected HttpClientInterface $client,
    ) {
    }

    /**
     * Expected DSN: crudit://PROJECT_CODE:TOKEN@crudit-studio-host[:port][?scheme=http]
     */
    public function create(Dsn $dsn): ProviderInterface
    {
        if ($dsn->getScheme() !== self::SCHEME) {
            throw new UnsupportedSchemeException($dsn, self::SCHEME, [self::SCHEME]);
        }

        $projectCode = $this->getUser($dsn);
        $token = $this->getPassword($dsn);

        $endpoint = $dsn->getHost();
        if ($dsn->getPort() !== null) {
            $endpoint .= ':' . $dsn->getPort();
        }
        $httpScheme = $this->getHttpScheme($dsn);

        $client = $this->client->withOptions([
            'base_uri' => sprintf('%s://%s%s', $httpScheme, $endpoint, self::API_PATH),
            'auth_bearer' => $token,
            // The API never redirects: following one could send the token over a weaker scheme.
            'max_redirects' => 0,
        ]);

        return new CruditProvider($client, $projectCode, $endpoint);
    }

    private function getHttpScheme(Dsn $dsn): string
    {
        $scheme = $dsn->getOption(self::OPTION_SCHEME, 'https');
        $scheme = is_string($scheme) ? strtolower($scheme) : null;

        if (!in_array($scheme, ['http', 'https'], true)) {
            throw new InvalidArgumentException(sprintf(
                'The "%s" option of the crudit DSN must be "http" or "https".',
                self::OPTION_SCHEME
            ));
        }

        if ($scheme === 'http' && !in_array(strtolower($dsn->getHost()), self::LOOPBACK_HOSTS, true)) {
            throw new InvalidArgumentException(sprintf(
                'The crudit DSN uses plain http for the host "%s": it is only allowed for %s, '
                . 'use https so that the token is not sent unencrypted.',
                $dsn->getHost(),
                implode(', ', self::LOOPBACK_HOSTS)
            ));
        }

        return $scheme;
    }

    protected function getSupportedSchemes(): array
    {
        return [self::SCHEME];
    }
}
