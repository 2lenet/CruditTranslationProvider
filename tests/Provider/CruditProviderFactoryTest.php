<?php

declare(strict_types=1);

namespace Lle\CruditTranslationProvider\Tests\Provider;

use Lle\CruditTranslationProvider\Provider\CruditProvider;
use Lle\CruditTranslationProvider\Provider\CruditProviderFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Translation\Exception\IncompleteDsnException;
use Symfony\Component\Translation\Exception\InvalidArgumentException;
use Symfony\Component\Translation\Exception\ProviderException;
use Symfony\Component\Translation\Exception\UnsupportedSchemeException;
use Symfony\Component\Translation\Provider\Dsn;
use Symfony\Component\Translation\Provider\ProviderInterface;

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

    public function testCreateAsksForAnUncompressedResponseSoThatTheSizeLimitCountsTheRealSize(): void
    {
        $options = $this->captureOptions('crudit://mycode:mytoken@crudit-studio.example.com');

        self::assertContains('Accept-Encoding: identity', $options['headers']);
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
        yield 'size text' => ['max_size=abc'];
        yield 'size zero' => ['max_size=0'];
        yield 'size negative' => ['max_size=-5'];
        yield 'size empty' => ['max_size='];
        yield 'size array' => ['max_size[]=5'];
        yield 'size infinite' => ['max_size=1e999'];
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

    public function testPullRefusesAResponseLargerThanTenMegabytesByDefault(): void
    {
        $provider = $this->createProviderReturning(self::jsonOfAbout(11), 'crudit://mycode:mytoken@crudit-studio.example.com');

        try {
            $provider->read([], ['fr']);
            self::fail('A ProviderException was expected.');
        } catch (ProviderException $e) {
            self::assertStringContainsString('larger than 10 MB', $e->getMessage());
            self::assertStringContainsString('max_size', $e->getMessage());
        }
    }

    public function testPullAcceptsAResponseJustUnderTheDefaultLimit(): void
    {
        $provider = $this->createProviderReturning(self::jsonOfAbout(9), 'crudit://mycode:mytoken@crudit-studio.example.com');

        $bag = $provider->read([], ['fr']);

        self::assertNotEmpty($bag->getCatalogue('fr')->all('messages'));
    }

    public function testTheMaximumResponseSizeCanBeRaisedInTheDsn(): void
    {
        $provider = $this->createProviderReturning(self::jsonOfAbout(11), 'crudit://mycode:mytoken@crudit-studio.example.com?max_size=20');

        $bag = $provider->read([], ['fr']);

        self::assertNotEmpty($bag->getCatalogue('fr')->all('messages'));
    }

    public function testTheMaximumResponseSizeCanBeLoweredInTheDsn(): void
    {
        $provider = $this->createProviderReturning(self::jsonOfAbout(2), 'crudit://mycode:mytoken@crudit-studio.example.com?max_size=1.5');

        self::expectException(ProviderException::class);
        self::expectExceptionMessage('larger than 1.5 MB');

        $provider->read([], ['fr']);
    }

    public function testAnOversizedErrorResponseIsRefusedToo(): void
    {
        $client = new MockHttpClient(fn () => new MockResponse(str_repeat('x', 11 * 1024 * 1024), ['http_code' => 500]));
        $provider = (new CruditProviderFactory($client))->create(new Dsn('crudit://mycode:mytoken@crudit-studio.example.com'));

        self::expectException(ProviderException::class);
        self::expectExceptionMessage('larger than 10 MB');

        $provider->read([], ['fr']);
    }

    private function createProviderReturning(string $json, string $dsn): ProviderInterface
    {
        $client = new MockHttpClient(fn () => new MockResponse($json, [
            'response_headers' => ['content-type: application/json'],
        ]));

        return (new CruditProviderFactory($client))->create(new Dsn($dsn));
    }

    /**
     * A valid pull response of about $megabytes MB.
     */
    private static function jsonOfAbout(int $megabytes): string
    {
        $messages = [];
        $size = 0;
        for ($i = 0; $size < $megabytes * 1024 * 1024; ++$i) {
            $key = 'crudit.module.field.label_' . $i;
            $messages[$key] = 'Label of the field number ' . $i . ' to translate';
            $size += strlen($key) + strlen($messages[$key]) + 6;
        }

        return json_encode(['messages' => ['fr' => $messages]], JSON_THROW_ON_ERROR);
    }
}
