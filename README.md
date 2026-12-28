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
standard `translation:pull` / `translation:push` commands — exactly like the official Loco,
Crowdin or Lokalise providers, through a `crudit://` DSN.

## Installation

```bash
composer require 2lenet/crudit-translation-provider
```

If your app doesn't use Symfony Flex, register the bundle in `config/bundles.php`:

```php
Lle\CruditTranslationProvider\LleCruditTranslationProviderBundle::class => ['all' => true],
```

## Configuration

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

- `PROJECT_CODE` — your project's `code` in crudit-studio,
- `TOKEN` — the project's API token,
- host (and optional port) of your crudit-studio instance, always reached over HTTPS.

The `PROJECT_CODE` and the `TOKEN` are URL-decoded: percent-encode the special characters they contain
(`@`, `/`, `:`, `?`, `#`, `%`).

For a local crudit-studio over plain HTTP, add `?scheme=http` (only accepted for `localhost`, `127.0.0.1` and
`[::1]`, the token would travel unencrypted otherwise):

```dotenv
CRUDIT_TRANSLATION_DSN=crudit://PROJECT_CODE:TOKEN@localhost:8328?scheme=http
```

Optional parameters to bound each HTTP request: `timeout` (seconds without receiving data, `30` by default),
`max_duration` (total seconds, `120` by default) and `max_size` (megabytes of the response, `10` by default).
Redirects are not followed.

```dotenv
CRUDIT_TRANSLATION_DSN=crudit://PROJECT_CODE:TOKEN@crudit-studio.example.com?timeout=60&max_duration=600&max_size=25
```

## Usage

```bash
# Send local translations to crudit-studio.
# crudit-studio NEVER overwrites a key it already knows (it may have been edited
# by a translator through its UI), so pushing is always safe.
bin/console translation:push crudit

# Fetch translations from crudit-studio into your local files
bin/console translation:pull crudit --force
```

### Initial migration

There is no dedicated init command: the very first `translation:push crudit` against an empty
crudit-studio project uploads your whole local catalogue (every key, locale and domain) and
becomes the starting point managed in crudit-studio.

### Translation file formats

The provider itself never reads or writes files — it exchanges message catalogues with the
standard Symfony commands, which handle the local files:

- `translation:push` loads your local files through Symfony's registered loaders, so **every
  format supported by the Translation component works out of the box**: YAML, XLIFF, JSON,
  PHP, CSV, INI, gettext (`.po`/`.mo`), Qt XML (`.ts`), ResourceBundle...
- `translation:pull` writes local files in the format you ask for with `--format`
  (XLIFF 1.2 by default):

```bash
bin/console translation:pull crudit --force --format=yaml
```

### Not supported

`translation:push --delete-missing` (the provider `delete()` operation) is not supported yet:
for now, crudit-studio is the authority and keys are removed through its UI. We are looking
into supporting this option in the near future.

## Security

The DSN contains the API token of your project: keep it in `.env.local`, in the environment of your servers
or in Symfony secrets, never in a versioned `.env`. The response of crudit-studio is checked before
`translation:pull` writes any file, but review the result with `git diff` before committing it.

## Development

```bash
composer install
vendor/bin/phpunit
vendor/bin/phpcs
vendor/bin/phpstan analyse
```

## Upgrade

- From 1.0 to 1.1: see [UPGRADE-1.1.md](UPGRADE-1.1.md).
