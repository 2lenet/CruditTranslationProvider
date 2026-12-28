<?php

declare(strict_types=1);

namespace Lle\CruditTranslationProvider\Provider;

use Symfony\Component\Translation\Exception\InvalidArgumentException;
use Symfony\Component\Translation\Exception\LogicException;
use Symfony\Component\Translation\Exception\ProviderException;
use Symfony\Component\Translation\MessageCatalogue;
use Symfony\Component\Translation\Provider\ProviderInterface;
use Symfony\Component\Translation\TranslatorBag;
use Symfony\Component\Translation\TranslatorBagInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

final class CruditProvider implements ProviderInterface
{
    private const DOMAIN_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9_.+-]*$/D';
    /** Translations sent per request: a first push can carry the whole catalogue of a project. */
    private const PUSH_BATCH_SIZE = 1000;
    private const MAX_MESSAGE_LENGTH = 200;
    private const LOCALE_PATTERN = '/^[A-Za-z]{2,3}([_-][A-Za-z0-9]{2,8})*(@[A-Za-z0-9]{2,8})?$/D';

    public function __construct(
        private readonly HttpClientInterface $client,
        private readonly string $projectCode,
        private readonly string $endpoint,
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
            if (!$this->isValidLocale($catalogue->getLocale())) {
                throw new InvalidArgumentException(sprintf('Unable to push the locale "%s": it is not a valid locale name.', $this->printable($catalogue->getLocale())));
            }
            foreach ($catalogue->getDomains() as $domain) {
                $domain = (string)$domain; // PHP turns a numeric domain such as "404" into an int key
                // Same rule as when pulling: what is pushed must be something that can be pulled back.
                if (!$this->isValidDomain($domain)) {
                    throw new InvalidArgumentException(sprintf('Unable to push the domain "%s": it is not a valid domain name.', $this->printable($domain)));
                }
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

        foreach (array_chunk($entries, self::PUSH_BATCH_SIZE) as $batch) {
            $response = $this->client->request('POST', sprintf('push/%s', rawurlencode($this->projectCode)), [
                'json' => ['translations' => $batch],
            ]);

            $this->checkResponse($response, 'Unable to push translations to crudit-studio.');
        }
    }

    public function read(array $domains, array $locales): TranslatorBag
    {
        $query = [];
        if ($domains !== []) {
            // crudit-studio stores the domains without "+intl-icu" (see write()) and filters on the exact name.
            $query['domains'] = implode(',', array_unique(array_map($this->baseDomain(...), $domains)));
        }
        if ($locales !== []) {
            $query['locales'] = implode(',', $locales);
        }

        $response = $this->client->request('GET', sprintf('pull/%s', rawurlencode($this->projectCode)), [
            'query' => $query,
        ]);

        $this->checkResponse($response, 'Unable to pull translations from crudit-studio.');

        try {
            $content = $response->toArray(false);
        } catch (TransportExceptionInterface $e) {
            throw $this->transportError('Unable to pull translations from crudit-studio.', $response, $e);
        } catch (ExceptionInterface $e) {
            throw $this->invalidPayload('the body is not valid JSON', $response, $e);
        }

        $messagesByLocale = [];
        foreach ($locales as $locale) {
            $messagesByLocale[$locale] = [];
        }
        foreach ($this->selectTranslations($content, $domains, $locales, $response) as $locale => $messagesByDomain) {
            foreach ($messagesByDomain as $domain => $messages) {
                $messagesByLocale[$locale][$domain] = $messages;
            }
        }

        $translatorBag = new TranslatorBag();
        foreach ($messagesByLocale as $locale => $messagesByDomain) {
            $catalogue = new MessageCatalogue((string)$locale);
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
     * translation:pull, so only plain names are accepted. What was not requested is ignored
     * (it is never written), so it is not validated either.
     *
     * @param array<string> $domains
     * @param array<string> $locales
     *
     * @return array<string, array<string, array<int|string, string|null>>> messages by locale then by domain
     */
    private function selectTranslations(mixed $content, array $domains, array $locales, ResponseInterface $response): array
    {
        if (!is_array($content)) {
            throw $this->invalidPayload('the response is not an object', $response);
        }

        $requestedDomains = array_map($this->baseDomain(...), $domains);

        $selected = [];
        foreach ($content as $domain => $translationsByLocale) {
            $domain = (string)$domain;
            if ($requestedDomains !== [] && !in_array($this->baseDomain($domain), $requestedDomains, true)) {
                continue;
            }
            if (!$this->isValidDomain($domain)) {
                throw $this->invalidPayload(sprintf('invalid domain "%s"', $this->printable($domain)), $response);
            }
            if (!is_array($translationsByLocale)) {
                throw $this->invalidPayload(sprintf('domain "%s" is not an object', $domain), $response);
            }

            $present = array_map('strval', array_keys($translationsByLocale));
            foreach ($translationsByLocale as $locale => $messages) {
                $locale = (string)$locale;
                $target = $locale;
                if ($locales !== []) {
                    // The exact spelling wins; the other one is only used when the exact one is absent.
                    $target = $this->matchRequestedLocale($locale, $locales, $present);
                    if ($target === null) {
                        continue;
                    }
                }
                if (!$this->isValidLocale($locale)) {
                    throw $this->invalidPayload(sprintf('invalid locale "%s"', $this->printable($locale)), $response);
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

                $selected[$target][$domain] = $messages;
            }
        }

        return $selected;
    }

    /**
     * "fr-FR" and "fr_FR" are the same locale: the data goes to the locale as it was requested,
     * unless the response also has that exact locale for the domain.
     *
     * @param array<string> $requested
     * @param array<string> $present locales of the response for the domain
     */
    private function matchRequestedLocale(string $locale, array $requested, array $present): ?string
    {
        if (in_array($locale, $requested, true)) {
            return $locale;
        }
        foreach ($requested as $candidate) {
            if ($this->normalizeLocale($candidate) === $this->normalizeLocale($locale) && !in_array($candidate, $present, true)) {
                return $candidate;
            }
        }

        return null;
    }

    private function isValidDomain(string $domain): bool
    {
        return preg_match(self::DOMAIN_PATTERN, $domain) === 1 && !str_contains($domain, '..');
    }

    private function isValidLocale(string $locale): bool
    {
        return preg_match(self::LOCALE_PATTERN, $locale) === 1;
    }

    private function normalizeLocale(string $locale): string
    {
        return strtolower(str_replace('-', '_', $locale));
    }

    private function baseDomain(string $domain): string
    {
        return str_ends_with($domain, MessageCatalogue::INTL_DOMAIN_SUFFIX)
            ? substr($domain, 0, -strlen(MessageCatalogue::INTL_DOMAIN_SUFFIX))
            : $domain;
    }

    private function invalidPayload(string $reason, ResponseInterface $response, ?\Throwable $previous = null): ProviderException
    {
        return new ProviderException(
            sprintf('Unexpected response from crudit-studio: %s.', $reason),
            $response,
            0,
            $previous instanceof \Exception ? $previous : null
        );
    }

    private function transportError(string $message, ResponseInterface $response, TransportExceptionInterface $e): ProviderException
    {
        // The HTTP client wraps what on_progress throws: look at the previous exception too.
        $tooLarge = $e instanceof ResponseTooLargeException ? $e : $e->getPrevious();
        $reason = $tooLarge instanceof ResponseTooLargeException
            ? $tooLarge->getMessage()
            : 'Network error: ' . $this->printable($e->getMessage(), self::MAX_MESSAGE_LENGTH);

        return new ProviderException(sprintf('%s %s', $message, $reason), $response, 0, $e instanceof \Exception ? $e : null);
    }

    private function printable(string $value, int $length = 40): string
    {
        return addcslashes(mb_substr($value, 0, $length), "\0..\37\177");
    }

    private function checkResponse(ResponseInterface $response, string $message): void
    {
        try {
            $statusCode = $response->getStatusCode();
        } catch (TransportExceptionInterface $e) {
            throw $this->transportError($message, $response, $e);
        }

        if ($statusCode >= 200 && $statusCode < 300) {
            return;
        }

        try {
            $detail = $response->toArray(false)['message'] ?? null;
        } catch (ExceptionInterface) {
            $detail = null;
        }

        // The server message is shown as is in the terminal and the logs: keep it a short plain string.
        $detail = is_string($detail) ? trim($this->printable($detail, self::MAX_MESSAGE_LENGTH)) : '';

        throw new ProviderException(
            sprintf('%s (HTTP %d)', $detail !== '' ? $detail : $message, $statusCode),
            $response
        );
    }
}
