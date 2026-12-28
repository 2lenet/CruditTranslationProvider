<?php

declare(strict_types=1);

namespace Lle\CruditTranslationProvider\Provider;

use Symfony\Component\Translation\Exception\InvalidArgumentException;
use Symfony\Component\Translation\Exception\UnsupportedSchemeException;
use Symfony\Component\Translation\Provider\AbstractProviderFactory;
use Symfony\Component\Translation\Provider\Dsn;
use Symfony\Component\Translation\Provider\ProviderInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class CruditProviderFactory extends AbstractProviderFactory
{
    public const SCHEME = 'crudit';

    /** DSN option to reach a local crudit-studio over plain http (defaults to https). */
    public const OPTION_SCHEME = 'scheme';

    /** DSN options to tune the HTTP timeouts, in seconds. */
    public const OPTION_TIMEOUT = 'timeout';
    public const OPTION_MAX_DURATION = 'max_duration';

    /** DSN option for the maximum size of a response, in megabytes (1 MB = 1024 * 1024 bytes). */
    public const OPTION_MAX_SIZE = 'max_size';

    private const DEFAULT_TIMEOUT = 30.0;
    private const DEFAULT_MAX_DURATION = 120.0;
    private const DEFAULT_MAX_SIZE = 10.0;

    /** Hosts allowed to be reached over plain http: the Bearer token would travel unencrypted otherwise. */
    private const LOOPBACK_HOSTS = ['localhost', '127.0.0.1', '[::1]'];

    private const API_PATH = '/api/project/translation/';

    public function __construct(
        private readonly HttpClientInterface $client,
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
            // The size limit counts the bytes received: a compressed response could be far larger once decoded.
            'headers' => ['Accept-Encoding' => 'identity'],
            // The API never redirects: following one could send the token over a weaker scheme.
            'max_redirects' => 0,
            // Without a bound, a server that answers slowly blocks the command (and the CI job) forever.
            'timeout' => $this->getPositiveNumber($dsn, self::OPTION_TIMEOUT, self::DEFAULT_TIMEOUT, 'seconds'),
            'max_duration' => $this->getPositiveNumber($dsn, self::OPTION_MAX_DURATION, self::DEFAULT_MAX_DURATION, 'seconds'),
            // The whole response is decoded in memory (about 5 times its size): refuse it while downloading.
            'on_progress' => $this->createSizeLimit($this->getPositiveNumber($dsn, self::OPTION_MAX_SIZE, self::DEFAULT_MAX_SIZE, 'megabytes')),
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

    private function getPositiveNumber(Dsn $dsn, string $option, float $default, string $unit): float
    {
        $value = $dsn->getOption($option);
        if ($value === null) {
            return $default;
        }

        if (!is_string($value) || !is_numeric($value) || !is_finite((float)$value) || (float)$value <= 0) {
            throw new InvalidArgumentException(sprintf(
                'The "%s" option of the crudit DSN must be a number of %s greater than 0.',
                $option,
                $unit
            ));
        }

        return (float)$value;
    }

    private function createSizeLimit(float $maxSizeInMegabytes): \Closure
    {
        $maxBytes = (int)($maxSizeInMegabytes * 1024 * 1024);

        return static function (int $downloaded, int $expected) use ($maxBytes, $maxSizeInMegabytes): void {
            if ($downloaded > $maxBytes || $expected > $maxBytes) {
                throw new ResponseTooLargeException($maxSizeInMegabytes);
            }
        };
    }

    protected function getSupportedSchemes(): array
    {
        return [self::SCHEME];
    }
}
