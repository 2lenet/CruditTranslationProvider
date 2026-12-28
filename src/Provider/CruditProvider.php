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
    private const DOMAIN_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9_.+-]*$/';
    private const LOCALE_PATTERN = '/^[A-Za-z]{2,3}([_-][A-Za-z0-9]{2,8})*$/';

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
        foreach ($this->validatePayload($content, $response) as $domain => $translationsByLocale) {
            if ($domains !== [] && !in_array($this->baseDomain((string)$domain), $domains, true)) {
                continue;
            }

            foreach ($translationsByLocale as $locale => $messages) {
                if ($locales !== [] && !in_array((string)$locale, $locales, true)) {
                    continue;
                }

                $messagesByLocale[$locale][$domain] = $messages;
            }
        }

        $translatorBag = new TranslatorBag();
        foreach ($messagesByLocale as $locale => $messagesByDomain) {
            $catalogue = new MessageCatalogue($locale);
            foreach ($messagesByDomain as $domain => $messages) {
                $catalogue->add(array_filter($messages, fn (?string $message) => $message !== null), (string)$domain);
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

    /**
     * The response is not trusted: domains and locales end up in file names written by
     * translation:pull, so only plain names are accepted.
     *
     * @return array<int|string, array<int|string, array<int|string, string|null>>>
     */
    protected function validatePayload(mixed $content, ResponseInterface $response): array
    {
        if (!is_array($content)) {
            throw $this->invalidPayload('the response is not an object', $response);
        }

        foreach ($content as $domain => $translationsByLocale) {
            if (preg_match(self::DOMAIN_PATTERN, (string)$domain) !== 1 || str_contains((string)$domain, '..')) {
                throw $this->invalidPayload(sprintf('invalid domain "%s"', $this->printable((string)$domain)), $response);
            }
            if (!is_array($translationsByLocale)) {
                throw $this->invalidPayload(sprintf('domain "%s" is not an object', $domain), $response);
            }

            foreach ($translationsByLocale as $locale => $messages) {
                if (preg_match(self::LOCALE_PATTERN, (string)$locale) !== 1) {
                    throw $this->invalidPayload(sprintf('invalid locale "%s"', $this->printable((string)$locale)), $response);
                }
                if (!is_array($messages)) {
                    throw $this->invalidPayload(sprintf('locale "%s" of domain "%s" is not an object', $locale, $domain), $response);
                }

                foreach ($messages as $key => $message) {
                    if ($message !== null && !is_string($message)) {
                        throw $this->invalidPayload(
                            sprintf('message "%s" (%s, %s) is not a string', $this->printable((string)$key), $domain, $locale),
                            $response
                        );
                    }
                }
            }
        }

        return $content;
    }

    private function baseDomain(string $domain): string
    {
        return str_ends_with($domain, MessageCatalogue::INTL_DOMAIN_SUFFIX)
            ? substr($domain, 0, -strlen(MessageCatalogue::INTL_DOMAIN_SUFFIX))
            : $domain;
    }

    private function invalidPayload(string $reason, ResponseInterface $response): ProviderException
    {
        return new ProviderException(sprintf('Unexpected response from crudit-studio: %s.', $reason), $response);
    }

    private function printable(string $value): string
    {
        return addcslashes(mb_substr($value, 0, 40), "\0..\37\177");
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
