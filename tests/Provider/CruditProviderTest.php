<?php

declare(strict_types=1);

namespace Lle\CruditTranslationProvider\Tests\Provider;

use Lle\CruditTranslationProvider\Provider\CruditProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Translation\Exception\InvalidArgumentException;
use Symfony\Component\Translation\Exception\LogicException;
use Symfony\Component\Translation\Exception\ProviderException;
use Symfony\Component\Translation\MessageCatalogue;
use Symfony\Component\Translation\TranslatorBag;

class CruditProviderTest extends TestCase
{
    private const BASE_URI = 'https://crudit-studio.example.com/api/project/translation/';

    private function createProvider(MockHttpClient $client): CruditProvider
    {
        return new CruditProvider(
            $client->withOptions(['base_uri' => self::BASE_URI]),
            'mycode',
            'crudit-studio.example.com'
        );
    }

    public function testToString(): void
    {
        $provider = $this->createProvider(new MockHttpClient());

        self::assertSame('crudit://crudit-studio.example.com', (string)$provider);
    }

    public function testReadBuildsATranslatorBagFromThePullResponse(): void
    {
        $requestedUrl = null;
        $client = new MockHttpClient(function (string $method, string $url) use (&$requestedUrl) {
            $requestedUrl = $url;

            return new JsonMockResponse([
                'messages' => [
                    'fr' => ['field.name' => 'Nom', 'action.save' => 'Enregistrer'],
                    'en' => ['field.name' => 'Name', 'action.save' => 'Save'],
                ],
                'validators' => [
                    'fr' => ['error.required' => 'Champ obligatoire'],
                    'en' => ['error.required' => 'Required field'],
                ],
            ]);
        });

        $translatorBag = $this->createProvider($client)->read(['messages', 'validators'], ['fr', 'en']);

        self::assertSame(
            self::BASE_URI . 'pull/mycode?domains=messages%2Cvalidators&locales=fr%2Cen',
            $requestedUrl
        );
        self::assertSame('Nom', $translatorBag->getCatalogue('fr')->get('field.name', 'messages'));
        self::assertSame('Champ obligatoire', $translatorBag->getCatalogue('fr')->get('error.required', 'validators'));
        self::assertSame('Name', $translatorBag->getCatalogue('en')->get('field.name', 'messages'));
        self::assertSame('Save', $translatorBag->getCatalogue('en')->get('action.save', 'messages'));
    }

    public function testReadOmitsEmptyFiltersSoTheServerAppliesItsDefaults(): void
    {
        $requestedUrl = null;
        $client = new MockHttpClient(function (string $method, string $url) use (&$requestedUrl) {
            $requestedUrl = $url;

            return new JsonMockResponse([
                'messages' => ['fr' => ['field.name' => 'Nom']],
            ]);
        });

        $translatorBag = $this->createProvider($client)->read([], []);

        self::assertSame(self::BASE_URI . 'pull/mycode', $requestedUrl);
        self::assertSame('Nom', $translatorBag->getCatalogue('fr')->get('field.name', 'messages'));
    }

    public function testReadCreatesAnEmptyCatalogueForARequestedLocaleAbsentFromTheResponse(): void
    {
        $client = new MockHttpClient(fn () => new JsonMockResponse([
            'messages' => ['fr' => ['field.name' => 'Nom']],
        ]));

        $translatorBag = $this->createProvider($client)->read(['messages'], ['fr', 'de']);

        self::assertSame([], $translatorBag->getCatalogue('de')->all());
    }

    public function testWritePushesEveryCatalogueEntry(): void
    {
        $requestedUrl = null;
        $requestedMethod = null;
        $requestedBody = null;
        $client = new MockHttpClient(
            function (string $method, string $url, array $options) use (&$requestedUrl, &$requestedMethod, &$requestedBody) {
                $requestedMethod = $method;
                $requestedUrl = $url;
                $requestedBody = json_decode($options['body'], true);

                return new JsonMockResponse([]);
            }
        );

        $catalogueFr = new MessageCatalogue('fr', [
            'messages' => ['field.name' => 'Nom'],
            'validators' => ['error.required' => 'Champ obligatoire'],
        ]);
        $catalogueEn = new MessageCatalogue('en', [
            'messages' => ['field.name' => 'Name'],
        ]);
        $translatorBag = new TranslatorBag();
        $translatorBag->addCatalogue($catalogueFr);
        $translatorBag->addCatalogue($catalogueEn);

        $this->createProvider($client)->write($translatorBag);

        self::assertSame('POST', $requestedMethod);
        self::assertSame(self::BASE_URI . 'push/mycode', $requestedUrl);
        self::assertEqualsCanonicalizing([
            ['key' => 'field.name', 'locale' => 'fr', 'domain' => 'messages', 'content' => 'Nom'],
            ['key' => 'error.required', 'locale' => 'fr', 'domain' => 'validators', 'content' => 'Champ obligatoire'],
            ['key' => 'field.name', 'locale' => 'en', 'domain' => 'messages', 'content' => 'Name'],
        ], $requestedBody['translations']);
    }

    public function testWriteMergesIntlIcuDomainsIntoTheirBaseDomain(): void
    {
        $requestedBody = null;
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$requestedBody) {
            $requestedBody = json_decode($options['body'], true);

            return new JsonMockResponse([]);
        });

        $catalogue = new MessageCatalogue('fr', [
            'messages+intl-icu' => ['field.count' => '{count} éléments'],
        ]);
        $translatorBag = new TranslatorBag();
        $translatorBag->addCatalogue($catalogue);

        $this->createProvider($client)->write($translatorBag);

        self::assertSame([
            ['key' => 'field.count', 'locale' => 'fr', 'domain' => 'messages', 'content' => '{count} éléments'],
        ], $requestedBody['translations']);
    }

    public function testWriteWithAnEmptyBagDoesNotCallTheApi(): void
    {
        $client = new MockHttpClient(function () {
            self::fail('No HTTP request should be sent for an empty TranslatorBag.');
        });

        $this->createProvider($client)->write(new TranslatorBag());

        self::assertSame(0, $client->getRequestsCount());
    }

    public function testReadThrowsAProviderExceptionOnHttpError(): void
    {
        $client = new MockHttpClient(fn () => new JsonMockResponse(
            ['message' => 'Project "mycode" not found.'],
            ['http_code' => 404]
        ));

        self::expectException(ProviderException::class);
        self::expectExceptionMessage('Project "mycode" not found.');

        $this->createProvider($client)->read([], ['fr']);
    }

    public function testWriteThrowsAProviderExceptionOnHttpError(): void
    {
        $client = new MockHttpClient(fn () => new JsonMockResponse(
            ['message' => 'Unauthorized.'],
            ['http_code' => 403]
        ));

        $catalogue = new MessageCatalogue('fr', ['messages' => ['field.name' => 'Nom']]);
        $translatorBag = new TranslatorBag();
        $translatorBag->addCatalogue($catalogue);

        self::expectException(ProviderException::class);
        self::expectExceptionMessage('Unauthorized.');

        $this->createProvider($client)->write($translatorBag);
    }

    public function testDeleteIsNotSupported(): void
    {
        $provider = $this->createProvider(new MockHttpClient());

        self::expectException(LogicException::class);

        $provider->delete(new TranslatorBag());
    }

    public function testReadIgnoresAnUnrequestedDomainEvenIfItsNameIsNotValid(): void
    {
        $client = new MockHttpClient(fn () => new JsonMockResponse([
            'messages' => ['fr' => ['a' => 'A']],
            '../../outside' => ['fr' => ['b' => 'B']],
            'other' => ['xx/yy' => ['c' => 'C']],
        ]));

        $bag = $this->createProvider($client)->read(['messages'], ['fr']);

        self::assertSame(['messages' => ['a' => 'A']], $bag->getCatalogue('fr')->all());
    }

    public function testReadStillRejectsAnInvalidDomainThatWasRequested(): void
    {
        $client = new MockHttpClient(fn () => new JsonMockResponse(['../../outside' => ['fr' => ['b' => 'B']]]));

        self::expectException(ProviderException::class);

        $this->createProvider($client)->read(['../../outside'], ['fr']);
    }

    public function testReadFindsTheRequestedIntlIcuDomain(): void
    {
        $client = new MockHttpClient(fn () => new JsonMockResponse([
            'messages' => ['fr' => ['a' => 'A']],
            'validators+intl-icu' => ['fr' => ['b' => 'B']],
        ]));

        $bag = $this->createProvider($client)->read(['messages+intl-icu', 'validators+intl-icu'], ['fr']);

        self::assertSame('A', $bag->getCatalogue('fr')->get('a', 'messages'));
        self::assertSame('B', $bag->getCatalogue('fr')->get('b', 'validators'));
    }

    public function testReadKeepsTheDataOfALocaleWrittenWithAnotherSeparator(): void
    {
        $client = new MockHttpClient(fn () => new JsonMockResponse(['messages' => ['fr_FR' => ['a' => 'A']]]));

        $bag = $this->createProvider($client)->read(['messages'], ['fr-FR']);

        self::assertSame(['fr-FR'], array_map(
            static fn ($catalogue) => $catalogue->getLocale(),
            array_values($bag->getCatalogues())
        ));
        self::assertSame('A', $bag->getCatalogue('fr-FR')->get('a', 'messages'));
    }

    public function testReadPrefersTheExactLocaleWhenBothSpellingsAreReturned(): void
    {
        $client = new MockHttpClient(fn () => new JsonMockResponse([
            'messages' => ['fr_FR' => ['a' => 'underscore'], 'fr-FR' => ['a' => 'dash']],
        ]));

        $bag = $this->createProvider($client)->read(['messages'], ['fr_FR']);

        self::assertSame('underscore', $bag->getCatalogue('fr_FR')->get('a', 'messages'));
        self::assertCount(1, $bag->getCatalogues());
    }

    public function testReadKeepsBothSpellingsApartWhenBothAreRequested(): void
    {
        $client = new MockHttpClient(fn () => new JsonMockResponse([
            'messages' => ['fr-FR' => ['a' => 'dash'], 'fr_FR' => ['a' => 'underscore']],
        ]));

        $bag = $this->createProvider($client)->read(['messages'], ['fr_FR', 'fr-FR']);

        self::assertSame('underscore', $bag->getCatalogue('fr_FR')->get('a', 'messages'));
        self::assertSame('dash', $bag->getCatalogue('fr-FR')->get('a', 'messages'));
    }

    public function testWriteSupportsANumericDomain(): void
    {
        $sent = [];
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$sent) {
            $sent = json_decode($options['body'], true)['translations'];

            return new JsonMockResponse([]);
        });
        $translatorBag = new TranslatorBag();
        $translatorBag->addCatalogue(new MessageCatalogue('fr', ['404' => ['title' => 'Introuvable']]));

        $this->createProvider($client)->write($translatorBag);

        self::assertSame('404', $sent[0]['domain']);
    }

    public function testReadAsksTheServerForTheBaseNameOfIntlIcuDomains(): void
    {
        $url = null;
        $client = new MockHttpClient(function (string $method, string $requested) use (&$url) {
            $url = $requested;

            return new JsonMockResponse([]);
        });

        $this->createProvider($client)->read(['messages+intl-icu', 'messages', 'validators+intl-icu'], ['fr']);

        // crudit-studio stores the domains without the suffix and filters on the exact name.
        self::assertSame(self::BASE_URI . 'pull/mycode?domains=messages%2Cvalidators&locales=fr', $url);
    }

    public function testReadAcceptsALocaleWithAModifier(): void
    {
        $client = new MockHttpClient(fn () => new JsonMockResponse(['messages' => ['sr@latin' => ['a' => 'A']]]));

        $bag = $this->createProvider($client)->read([], []);

        self::assertSame('A', $bag->getCatalogue('sr@latin')->get('a', 'messages'));
    }

    public function testWriteAcceptsTheNamesThatReadAccepts(): void
    {
        $sent = [];
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$sent) {
            $sent = json_decode($options['body'], true)['translations'];

            return new JsonMockResponse([]);
        });
        $translatorBag = new TranslatorBag();
        $translatorBag->addCatalogue(new MessageCatalogue('sr@latin', ['messages' => ['a' => 'A']]));

        $this->createProvider($client)->write($translatorBag);

        self::assertSame('sr@latin', $sent[0]['locale']);
    }

    /**
     * @param array<string, array<string, string>> $messages
     */
    #[DataProvider('provideNamesThatReadWouldRefuse')]
    public function testWriteRefusesTheNamesThatReadWouldRefuseAndSendsNothing(string $locale, array $messages): void
    {
        $requests = 0;
        $client = new MockHttpClient(function () use (&$requests) {
            ++$requests;

            return new JsonMockResponse([]);
        });
        $translatorBag = new TranslatorBag();
        $translatorBag->addCatalogue(new MessageCatalogue('fr', ['messages' => ['ok' => 'OK']]));
        $translatorBag->addCatalogue(new MessageCatalogue($locale, $messages));

        try {
            $this->createProvider($client)->write($translatorBag);
            self::fail('An InvalidArgumentException was expected.');
        } catch (InvalidArgumentException) {
            self::assertSame(0, $requests);
        }
    }

    /**
     * @return iterable<string, array{string, array<string, array<string, string>>}>
     */
    public static function provideNamesThatReadWouldRefuse(): iterable
    {
        yield 'domain starting with an underscore' => ['en', ['_admin' => ['k' => 'v']]];
        yield 'domain with a slash' => ['en', ['a/b' => ['k' => 'v']]];
        yield 'locale with a slash' => ['en/x', ['messages' => ['k' => 'v']]];
    }

    /**
     * @param array<mixed> $response
     */
    #[DataProvider('provideHostileDomainsAndLocales')]
    public function testReadRejectsDomainsAndLocalesThatCouldEscapeTheTranslationsDirectory(array $response): void
    {
        $client = new MockHttpClient(fn () => new JsonMockResponse($response));

        self::expectException(ProviderException::class);

        $this->createProvider($client)->read([], []);
    }

    /**
     * @return iterable<string, array{array<mixed>}>
     */
    public static function provideHostileDomainsAndLocales(): iterable
    {
        yield 'domain with parent directory' => [['../../src/Evil' => ['fr' => ['k' => 'v']]]];
        yield 'domain with slash' => [['sub/dir' => ['fr' => ['k' => 'v']]]];
        yield 'domain with backslash' => [['sub\\dir' => ['fr' => ['k' => 'v']]]];
        yield 'domain with null byte' => [["messages\0.php" => ['fr' => ['k' => 'v']]]];
        yield 'empty domain' => [['' => ['fr' => ['k' => 'v']]]];
        yield 'locale with parent directory' => [['messages' => ['fr/../../x' => ['k' => 'v']]]];
        yield 'locale with slash' => [['messages' => ['fr/x' => ['k' => 'v']]]];
        yield 'empty locale' => [['messages' => ['' => ['k' => 'v']]]];
        yield 'domain with a trailing line feed' => [["messages\n" => ['fr' => ['k' => 'v']]]];
        yield 'locale with a trailing line feed' => [['messages' => ["fr\n" => ['k' => 'v']]]];
    }

    public function testReadAcceptsRegularDomainsAndLocales(): void
    {
        $client = new MockHttpClient(fn () => new JsonMockResponse([
            'messages' => ['fr' => ['a' => 'A'], 'fr_FR' => ['a' => 'A'], 'zh-Hant' => ['a' => 'A']],
            'my-domain.v2' => ['fr' => ['b' => 'B']],
            'validators+intl-icu' => ['fr' => ['c' => 'C']],
        ]));

        $bag = $this->createProvider($client)->read([], []);

        self::assertSame('A', $bag->getCatalogue('zh-Hant')->get('a', 'messages'));
        self::assertSame('B', $bag->getCatalogue('fr')->get('b', 'my-domain.v2'));
        self::assertSame('C', $bag->getCatalogue('fr')->get('c', 'validators'));
    }

    public function testReadIgnoresDomainsAndLocalesThatWereNotRequested(): void
    {
        $client = new MockHttpClient(fn () => new JsonMockResponse([
            'messages' => ['fr' => ['a' => 'A'], 'de' => ['a' => 'A-de']],
            'other' => ['fr' => ['b' => 'B']],
        ]));

        $bag = $this->createProvider($client)->read(['messages'], ['fr']);

        self::assertSame(['fr'], array_map(
            static fn ($catalogue) => $catalogue->getLocale(),
            array_values($bag->getCatalogues())
        ));
        self::assertSame(['messages' => ['a' => 'A']], $bag->getCatalogue('fr')->all());
    }

    /**
     * @param array<mixed> $response
     */
    #[DataProvider('provideMalformedPayloads')]
    public function testReadThrowsAProviderExceptionOnAMalformedPayload(array $response): void
    {
        $client = new MockHttpClient(fn () => new JsonMockResponse($response));

        self::expectException(ProviderException::class);

        $this->createProvider($client)->read([], []);
    }

    /**
     * @return iterable<string, array{array<mixed>}>
     */
    public static function provideMalformedPayloads(): iterable
    {
        yield 'locale level is not an array' => [['messages' => 'oops']];
        yield 'messages level is not an array' => [['messages' => ['fr' => 'oops']]];
        yield 'message is an array' => [['messages' => ['fr' => ['k' => ['nested']]]]];
        yield 'message is an integer' => [['messages' => ['fr' => ['k' => 42]]]];
    }

    public function testReadThrowsAProviderExceptionWhenTheBodyIsNotJson(): void
    {
        $client = new MockHttpClient(fn () => new MockResponse('<html>Maintenance</html>', ['http_code' => 200]));

        self::expectException(ProviderException::class);

        $this->createProvider($client)->read([], ['fr']);
    }

    public function testReadThrowsAProviderExceptionOnATransportError(): void
    {
        $client = new MockHttpClient(fn () => new MockResponse('', ['error' => 'Connection refused']));

        self::expectException(ProviderException::class);
        self::expectExceptionMessage('Connection refused');

        $this->createProvider($client)->read([], ['fr']);
    }

    public function testWriteThrowsAProviderExceptionOnATransportError(): void
    {
        $client = new MockHttpClient(fn () => new MockResponse('', ['error' => 'Connection refused']));
        $translatorBag = new TranslatorBag();
        $translatorBag->addCatalogue(new MessageCatalogue('fr', ['messages' => ['k' => 'v']]));

        self::expectException(ProviderException::class);

        $this->createProvider($client)->write($translatorBag);
    }

    public function testReadFallsBackToTheDefaultMessageWhenTheServerMessageIsNotAString(): void
    {
        $client = new MockHttpClient(fn () => new JsonMockResponse(['message' => ['nested']], ['http_code' => 500]));

        self::expectException(ProviderException::class);
        self::expectExceptionMessage('Unable to pull translations from crudit-studio. (HTTP 500)');

        $this->createProvider($client)->read([], ['fr']);
    }

    public function testReadFallsBackToTheDefaultMessageWhenTheErrorBodyIsNotJson(): void
    {
        $client = new MockHttpClient(fn () => new MockResponse('<html>Bad gateway</html>', ['http_code' => 502]));

        self::expectException(ProviderException::class);
        self::expectExceptionMessage('Unable to pull translations from crudit-studio. (HTTP 502)');

        $this->createProvider($client)->read([], ['fr']);
    }

    public function testTheServerMessageIsStrippedOfControlCharactersAndTruncated(): void
    {
        $client = new MockHttpClient(fn () => new JsonMockResponse(
            ['message' => "\e[31mOops\e[0m" . str_repeat('x', 500)],
            ['http_code' => 400]
        ));

        try {
            $this->createProvider($client)->read([], ['fr']);
            self::fail('A ProviderException was expected.');
        } catch (ProviderException $e) {
            self::assertStringNotContainsString("\e", $e->getMessage());
            self::assertLessThan(260, strlen($e->getMessage()));
            self::assertStringContainsString('Oops', $e->getMessage());
        }
    }

    public function testRedirectsAreReportedAsErrors(): void
    {
        $client = new MockHttpClient(fn () => new MockResponse('', [
            'http_code' => 302,
            'response_headers' => ['Location: http://crudit-studio.example.com/'],
        ]));

        self::expectException(ProviderException::class);
        self::expectExceptionMessage('(HTTP 302)');

        $this->createProvider($client)->read([], ['fr']);
    }

    public function testTheProjectCodeIsEncodedInThePath(): void
    {
        $urls = [];
        $client = new MockHttpClient(function (string $method, string $url) use (&$urls) {
            $urls[] = $url;

            return new JsonMockResponse([]);
        });
        $provider = new CruditProvider(
            $client->withOptions(['base_uri' => self::BASE_URI]),
            'a/../b?c#d',
            'crudit-studio.example.com'
        );
        $translatorBag = new TranslatorBag();
        $translatorBag->addCatalogue(new MessageCatalogue('fr', ['messages' => ['k' => 'v']]));

        $provider->read([], ['fr']);
        $provider->write($translatorBag);

        self::assertSame(self::BASE_URI . 'pull/a%2F..%2Fb%3Fc%23d?locales=fr', $urls[0]);
        self::assertSame(self::BASE_URI . 'push/a%2F..%2Fb%3Fc%23d', $urls[1]);
    }

    public function testWriteSendsLargeCataloguesInBatches(): void
    {
        $batchSizes = [];
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$batchSizes) {
            $batchSizes[] = count(json_decode($options['body'], true)['translations']);

            return new JsonMockResponse([]);
        });
        $messages = [];
        for ($i = 0; $i < 2500; ++$i) {
            $messages['key.' . $i] = 'value ' . $i;
        }
        $translatorBag = new TranslatorBag();
        $translatorBag->addCatalogue(new MessageCatalogue('fr', ['messages' => $messages]));

        $this->createProvider($client)->write($translatorBag);

        self::assertSame([1000, 1000, 500], $batchSizes);
    }

    public function testWriteStopsAtTheFirstFailingBatch(): void
    {
        $requests = 0;
        $client = new MockHttpClient(function () use (&$requests) {
            ++$requests;

            return new JsonMockResponse(['message' => 'Too large.'], ['http_code' => $requests === 2 ? 413 : 200]);
        });
        $messages = [];
        for ($i = 0; $i < 2500; ++$i) {
            $messages['key.' . $i] = 'value ' . $i;
        }
        $translatorBag = new TranslatorBag();
        $translatorBag->addCatalogue(new MessageCatalogue('fr', ['messages' => $messages]));

        try {
            $this->createProvider($client)->write($translatorBag);
            self::fail('A ProviderException was expected.');
        } catch (ProviderException $e) {
            self::assertStringContainsString('Too large.', $e->getMessage());
            self::assertSame(2, $requests);
        }
    }
}
