<?php

namespace Lle\CruditTranslationProvider\Tests\Provider;

use Lle\CruditTranslationProvider\Provider\CruditProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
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
}
