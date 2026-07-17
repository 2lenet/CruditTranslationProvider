<?php

namespace Lle\CruditTranslationProvider\Provider;

use Symfony\Component\Translation\Exception\LogicException;
use Symfony\Component\Translation\Exception\ProviderException;
use Symfony\Component\Translation\MessageCatalogue;
use Symfony\Component\Translation\Provider\ProviderInterface;
use Symfony\Component\Translation\TranslatorBag;
use Symfony\Component\Translation\TranslatorBagInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

class CruditProvider implements ProviderInterface
{
    public function __construct(
        protected HttpClientInterface $client,
        protected string $projectCode,
        protected string $endpoint,
    ) {
    }

    public function __toString(): string
    {
        return sprintf('crudit://%s', $this->endpoint);
    }

    /**
     * crudit-studio never overwrites a key that already exists server-side (a translator may
     * have edited it through the crudit-studio UI), so pushing is always safe. The very first
     * push against an empty project is also how a project is migrated in (there is no separate
     * init endpoint).
     */
    public function write(TranslatorBagInterface $translatorBag): void
    {
        $entries = [];
        foreach ($translatorBag->getCatalogues() as $catalogue) {
            foreach ($catalogue->getDomains() as $domain) {
                foreach ($catalogue->all($domain) as $key => $content) {
                    $entries[] = [
                        'key' => $key,
                        'locale' => $catalogue->getLocale(),
                        'domain' => $domain,
                        'content' => $content,
                    ];
                }
            }
        }

        if ($entries === []) {
            return;
        }

        $response = $this->client->request('POST', sprintf('push/%s', $this->projectCode), [
            'json' => ['translations' => $entries],
        ]);

        $this->checkResponse($response, 'Unable to push translations to crudit-studio.');
    }

    public function read(array $domains, array $locales): TranslatorBag
    {
        $query = [];
        if ($domains !== []) {
            $query['domains'] = implode(',', $domains);
        }
        if ($locales !== []) {
            $query['locales'] = implode(',', $locales);
        }

        $response = $this->client->request('GET', sprintf('pull/%s', $this->projectCode), [
            'query' => $query,
        ]);

        $this->checkResponse($response, 'Unable to pull translations from crudit-studio.');

        /** @var array<string, array<string, array<string, string|null>>> $content domain => locale => key => content */
        $content = $response->toArray(false);

        $messagesByLocale = [];
        foreach ($locales as $locale) {
            $messagesByLocale[$locale] = [];
        }
        foreach ($content as $domain => $translationsByLocale) {
            foreach ($translationsByLocale as $locale => $messages) {
                $messagesByLocale[$locale][$domain] = $messages;
            }
        }

        $translatorBag = new TranslatorBag();
        foreach ($messagesByLocale as $locale => $messagesByDomain) {
            $catalogue = new MessageCatalogue($locale);
            foreach ($messagesByDomain as $domain => $messages) {
                $catalogue->add(array_filter($messages, fn (?string $message) => $message !== null), $domain);
            }
            $translatorBag->addCatalogue($catalogue);
        }

        return $translatorBag;
    }

    public function delete(TranslatorBagInterface $translatorBag): void
    {
        throw new LogicException(
            'The crudit-studio provider does not support deleting translations: '
            . 'crudit-studio is the authority, remove keys through its UI instead.'
        );
    }

    protected function checkResponse(ResponseInterface $response, string $message): void
    {
        $statusCode = $response->getStatusCode();
        if ($statusCode >= 200 && $statusCode < 300) {
            return;
        }

        try {
            $detail = $response->toArray(false)['message'] ?? null;
        } catch (ExceptionInterface) {
            $detail = null;
        }

        throw new ProviderException(
            sprintf('%s (HTTP %d)', $detail ?? $message, $statusCode),
            $response
        );
    }
}
