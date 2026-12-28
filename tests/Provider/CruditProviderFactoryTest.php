<?php

declare(strict_types=1);

namespace Lle\CruditTranslationProvider\Tests\Provider;

use Lle\CruditTranslationProvider\Provider\CruditProvider;
use Lle\CruditTranslationProvider\Provider\CruditProviderFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\Translation\Exception\IncompleteDsnException;
use Symfony\Component\Translation\Exception\InvalidArgumentException;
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

    #[DataProvider('provideLoopbackHosts')]
    public function testCreateAllowsPlainHttpOnLoopbackHosts(string $host): void
    {
        $factory = new CruditProviderFactory(new MockHttpClient());

        $provider = $factory->create(new Dsn(sprintf('crudit://mycode:mytoken@%s:8328?scheme=http', $host)));

        self::assertInstanceOf(CruditProvider::class, $provider);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideLoopbackHosts(): iterable
    {
        yield 'localhost' => ['localhost'];
        yield 'ipv4 loopback' => ['127.0.0.1'];
        yield 'ipv6 loopback' => ['[::1]'];
    }

    public function testCreateRejectsPlainHttpOnARemoteHost(): void
    {
        $factory = new CruditProviderFactory(new MockHttpClient());

        self::expectException(InvalidArgumentException::class);

        $factory->create(new Dsn('crudit://mycode:mytoken@crudit-studio.example.com?scheme=http'));
    }

    #[DataProvider('provideInvalidSchemes')]
    public function testCreateRejectsAnInvalidSchemeOption(string $query): void
    {
        $factory = new CruditProviderFactory(new MockHttpClient());

        self::expectException(InvalidArgumentException::class);

        $factory->create(new Dsn('crudit://mycode:mytoken@localhost:8328?' . $query));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideInvalidSchemes(): iterable
    {
        yield 'ftp' => ['scheme=ftp'];
        yield 'file' => ['scheme=file'];
        yield 'empty' => ['scheme='];
        yield 'array' => ['scheme[]=http'];
        yield 'url injection' => ['scheme=https%3A%2F%2Fevil.example%2F%3F'];
    }

    public function testCreateDisablesRedirectsSoTheTokenCannotBeSentAnywhereElse(): void
    {
        $maxRedirects = null;
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$maxRedirects) {
            $maxRedirects = $options['max_redirects'] ?? null;

            return new JsonMockResponse([]);
        });
        $factory = new CruditProviderFactory($client);

        $factory->create(new Dsn('crudit://mycode:mytoken@crudit-studio.example.com'))->read([], ['fr']);

        self::assertSame(0, $maxRedirects);
    }

    public function testCreateSetsDefaultTimeouts(): void
    {
        $options = $this->captureOptions('crudit://mycode:mytoken@crudit-studio.example.com');

        self::assertSame(30.0, $options['timeout']);
        self::assertSame(120.0, $options['max_duration']);
    }

    public function testCreateAllowsOverridingTimeoutsInTheDsn(): void
    {
        $options = $this->captureOptions('crudit://mycode:mytoken@crudit-studio.example.com?timeout=5&max_duration=300.5');

        self::assertSame(5.0, $options['timeout']);
        self::assertSame(300.5, $options['max_duration']);
    }

    #[DataProvider('provideInvalidTimeouts')]
    public function testCreateRejectsInvalidTimeouts(string $query): void
    {
        $factory = new CruditProviderFactory(new MockHttpClient());

        self::expectException(InvalidArgumentException::class);

        $factory->create(new Dsn('crudit://mycode:mytoken@crudit-studio.example.com?' . $query));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideInvalidTimeouts(): iterable
    {
        yield 'text' => ['timeout=abc'];
        yield 'zero' => ['timeout=0'];
        yield 'negative' => ['max_duration=-1'];
        yield 'empty' => ['timeout='];
        yield 'array' => ['timeout[]=5'];
        yield 'infinite' => ['max_duration=INF'];
    }

    /**
     * @return array<string, mixed>
     */
    private function captureOptions(string $dsn): array
    {
        $captured = [];
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$captured) {
            $captured = $options;

            return new JsonMockResponse([]);
        });

        (new CruditProviderFactory($client))->create(new Dsn($dsn))->read([], ['fr']);

        return $captured;
    }
}
