<?php

namespace Lle\CruditTranslationProvider\Provider;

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
        $httpScheme = $dsn->getOption(self::OPTION_SCHEME, 'https');

        $client = $this->client->withOptions([
            'base_uri' => sprintf('%s://%s%s', $httpScheme, $endpoint, self::API_PATH),
            'auth_bearer' => $token,
        ]);

        return new CruditProvider($client, $projectCode, $endpoint);
    }

    protected function getSupportedSchemes(): array
    {
        return [self::SCHEME];
    }
}
