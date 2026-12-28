<h1 align="center">CruditTranslationProvider</h1>

<p align="center">
    <a href="https://github.com/2lenet/CruditTranslationProvider/actions" target="_blank">
        <img src="https://github.com/2lenet/CruditTranslationProvider/actions/workflows/phpstan.yml/badge.svg?branch=main" alt="PHPStan status">
    </a>
    <a href="https://github.com/2lenet/CruditTranslationProvider/actions" target="_blank">
        <img src="https://github.com/2lenet/CruditTranslationProvider/actions/workflows/phpunit.yml/badge.svg?branch=main" alt="PHPUnit status">
    </a>
    <a href="https://github.com/2lenet/CruditTranslationProvider/actions" target="_blank">
        <img src="https://github.com/2lenet/CruditTranslationProvider/actions/workflows/validate.yml/badge.svg?branch=main" alt="PHPCS status">
    </a>
</p>

Symfony **Translation Provider** backed by crudit-studio:
your project's translations are centrally managed in crudit-studio, and synchronized with the
standard `translation:pull` / `translation:push` commands, exactly like the official Loco,
Crowdin or Lokalise providers, through a `crudit://` DSN.

## Installation

```bash
composer require 2lenet/crudit-translation-provider
```

If your app doesn't use Symfony Flex, register the bundle in `config/bundles.php`:

```php
Lle\CruditTranslationProvider\LleCruditTranslationProviderBundle::class => ['all' => true],
```

## Setting up

Declare the provider in `config/packages/translation.yaml`:

```yaml
framework:
    translator:
        providers:
            crudit:
                dsn: '%env(CRUDIT_TRANSLATION_DSN)%'
                domains: []   # empty = all domains
                locales: []   # empty = your app's enabled_locales
```

And set the DSN in your `.env.local`:

```dotenv
CRUDIT_TRANSLATION_DSN=crudit://PROJECT_CODE:TOKEN@crudit-studio.example.com
```

Then:

```bash
bin/console translation:push crudit
bin/console translation:pull crudit --force
```

## Upgrade

- From 1.0 to 1.1: see [UPGRADE-1.1.md](UPGRADE-1.1.md).

## Recipes

- [The DSN: special characters, local HTTP, timeouts and size limit](docs/dsn.md)
- [Usage: push, pull, initial migration, file formats](docs/usage.md)
- [Security: the token and the validation of the response](docs/security.md)

## Development

```bash
composer install
vendor/bin/phpunit
vendor/bin/phpcs
vendor/bin/phpstan analyse
```
