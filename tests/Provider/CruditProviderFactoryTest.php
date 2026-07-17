<?php

namespace Lle\CruditTranslationProvider\Tests\Provider;

use Lle\CruditTranslationProvider\Provider\CruditProvider;
use Lle\CruditTranslationProvider\Provider\CruditProviderFactory;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\Translation\Exception\IncompleteDsnException;
use Symfony\Component\Translation\Exception\UnsupportedSchemeException;
use Symfony\Component\Translation\Provider\Dsn;

class CruditProviderFactoryTest extends TestCase
{
    public function testSupportsCruditScheme(): void
    {
        $factory = new CruditProviderFactory(new MockHttpClient());

        self::assertTrue($factory->supports(new Dsn('crudit://code:token@crudit-studio.example.com')));
        self::assertFalse($factory->supports(new Dsn('loco://token@default')));
    }

    public function testCreateReturnsAProviderTargetingTheDsnHost(): void
    {
        $requestedUrl = null;
        $authorizationHeader = null;
        $client = new MockHttpClient(
            function (string $method, string $url, array $options) use (&$requestedUrl, &$authorizationHeader) {
                $requestedUrl = $url;
                $authorizationHeader = $options['normalized_headers']['authorization'][0] ?? null;

                return new JsonMockResponse([]);
            }
        );
        $factory = new CruditProviderFactory($client);

        $provider = $factory->create(new Dsn('crudit://mycode:mytoken@crudit-studio.example.com'));
        $provider->read([], ['fr']);

        self::assertInstanceOf(CruditProvider::class, $provider);
        self::assertSame(
            'https://crudit-studio.example.com/api/project/translation/pull/mycode?locales=fr',
            $requestedUrl
        );
        self::assertSame('Authorization: Bearer mytoken', $authorizationHeader);
    }

    public function testCreateSupportsPortAndHttpSchemeOptionForLocalDevelopment(): void
    {
        $requestedUrl = null;
        $client = new MockHttpClient(function (string $method, string $url) use (&$requestedUrl) {
            $requestedUrl = $url;

            return new JsonMockResponse([]);
        });
        $factory = new CruditProviderFactory($client);

        $provider = $factory->create(new Dsn('crudit://mycode:mytoken@localhost:8328?scheme=http'));
        $provider->read([], ['fr']);

        self::assertSame(
            'http://localhost:8328/api/project/translation/pull/mycode?locales=fr',
            $requestedUrl
        );
    }

    public function testCreateThrowsOnUnsupportedScheme(): void
    {
        $factory = new CruditProviderFactory(new MockHttpClient());

        self::expectException(UnsupportedSchemeException::class);

        $factory->create(new Dsn('loco://token@default'));
    }

    public function testCreateThrowsWhenProjectCodeIsMissing(): void
    {
        $factory = new CruditProviderFactory(new MockHttpClient());

        self::expectException(IncompleteDsnException::class);

        $factory->create(new Dsn('crudit://crudit-studio.example.com'));
    }

    public function testCreateThrowsWhenTokenIsMissing(): void
    {
        $factory = new CruditProviderFactory(new MockHttpClient());

        self::expectException(IncompleteDsnException::class);

        $factory->create(new Dsn('crudit://mycode@crudit-studio.example.com'));
    }
}
