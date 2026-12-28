# Upgrade from 1.0 to 1.1

1.1 hardens the provider (security audit, 2lenet/crudit#719). The token is no longer sent over a weak connection,
and the response of crudit-studio is checked before `translation:pull` writes files from it.
Most changes need nothing from your application, but some of them can make a command fail: read the
[checklist](#checklist) first, then the [behavior changes](#behavior-changes-without-action).

The commands below are run from the root of your project.

## Checklist

### 1. Use https in the DSN

`?scheme=http` is only accepted for `localhost`, `127.0.0.1` and `[::1]`. For any other host the DSN is refused
(`InvalidArgumentException`) when the provider is created, because the token would travel unencrypted.
The `scheme` option only accepts `http` and `https` (any other value, an empty value or an array is refused too).

```bash
grep -rn "crudit://" .env* config/
```

Remove `?scheme=http` (https is the default), or reach crudit-studio through https.

### 2. Point the DSN at the final URL of crudit-studio

HTTP redirects are no longer followed (`max_redirects: 0`): following one could send the token to another
host or over another scheme. A redirect (301, 302...) is now reported as an error with its status code.

If crudit-studio is behind a proxy that redirects (http to https, `www.` host, trailing slash), put the final host
in the DSN.

### 3. Check the long and the large pulls and pushes

Every HTTP request is now limited: `timeout` is the time without receiving any data (30 s by default) and
`max_duration` the total duration of a request (120 s by default). A `translation:pull` that takes longer than
`max_duration` fails. Raise the limits in the DSN, in seconds:

```dotenv
CRUDIT_TRANSLATION_DSN=crudit://PROJECT_CODE:TOKEN@crudit-studio.example.com?timeout=60&max_duration=600
```

A response is also limited in size: `max_size`, in megabytes (10 by default). A bigger response is cut while it is
downloaded and `translation:pull` fails with `The response is larger than 10 MB`. The whole response is decoded in
memory (about 5 times its size), so 10 MB (about 80 000 translations, for example 10 000 keys in 8 locales) already
needs around 50 MB. Raise it only if your catalogue is bigger and your `memory_limit` allows it:

```dotenv
CRUDIT_TRANSLATION_DSN=crudit://PROJECT_CODE:TOKEN@crudit-studio.example.com?max_size=25
```

The three options must be numbers greater than 0, otherwise the DSN is refused.

### 4. Stop extending the classes of the bundle

`CruditProvider`, `CruditProviderFactory`, `LleCruditTranslationProviderBundle` and
`LleCruditTranslationProviderExtension` are now `final`, and their `protected` members are `private`
(`CruditProvider::$client`, `$projectCode`, `$endpoint`, `checkResponse()`, `CruditProviderFactory::$client`).
Use composition (decorate the service) instead of inheritance.

```bash
grep -rn "extends CruditProvider\|extends CruditProviderFactory" src/
```

### 5. Percent-encode the project code and the token in the DSN

They are URL-decoded when the DSN is read (it has always been so). A `@`, `/`, `:`, `?`, `#` or `%` in the project
code or in the token must be written `%40`, `%2F`, `%3A`, `%3F`, `%23`, `%25`. Nothing changes if yours contain
only letters, digits, `-`, `_` and `.`.

## Behavior changes without action

Your users may notice these changes, but your code does not have to change.

**`translation:pull`**
- The domains and the locales of the response must be plain names. A domain must match
  `^[A-Za-z0-9][A-Za-z0-9_.+-]*$` without `..`, and a locale `^[A-Za-z]{2,3}([_-][A-Za-z0-9]{2,8})*(@[A-Za-z0-9]{2,8})?$`
  (`fr`, `fr_FR`, `zh-Hant`, `sr@latin`); a trailing line feed is refused too. Anything else (`../`, `/`, `\`, an empty name...) makes the command fail with a
  `ProviderException`: they end up in the names of the files written by Symfony.
- A message must be a string or `null`; an array, a number or a boolean makes the command fail.
- The domains and the locales you did not ask for (the `domains` and `locales` of your configuration) are
  ignored when the response contains them, and they are not validated: only what is kept must have a valid name.
  A requested locale missing from the response still gives an empty catalogue, as before.
- `messages+intl-icu` and `messages` designate the same domain when you filter, and `fr-FR` and `fr_FR` the same
  locale (the data is stored under the locale as you wrote it in your configuration). If the response has both
  spellings, the exact one wins. The domains sent to crudit-studio lose their `+intl-icu` suffix, as the server
  stores and filters them without it.
- The pull requests an uncompressed response (`Accept-Encoding: identity`): `max_size` counts the bytes received,
  so a compressed response could otherwise be far larger once decoded. A pull is therefore a bit heavier on the
  network.
- Review the result with `git diff` before committing it, as with any provider.

**`translation:push`**
- The domains and the locales are checked with the same rules as when pulling, before anything is sent: an
  `InvalidArgumentException` is thrown for a domain such as `_admin` or a locale such as `fr/x`, which `translation:pull`
  would refuse anyway.
- The translations are sent by batches of 1000 entries, so a large catalogue makes several requests. If a batch
  fails, the command stops with the error of crudit-studio: the previous batches are already stored (crudit-studio
  never overwrites a key it knows), and running the command again is safe.
- The project code is percent-encoded in the path of the request.

**Errors**
- A network error (DNS, connection refused, timeout, TLS), a body that is not JSON (maintenance page of a proxy) and
  an unexpected response are now `Symfony\Component\Translation\Exception\ProviderException`. Before, the raw
  `TransportException`, `JsonException` or `TypeError` came out. Catch the right type if you wrap the provider.
- The message sent by crudit-studio in an error response is only used if it is a string; control characters are
  escaped and it is shortened to 200 characters.

**Security**
- The DSN contains the token: keep it in `.env.local`, in the environment of your servers or in Symfony secrets.
  If it leaks, rotate the token in crudit-studio.
- A `ProviderException` holds the HTTP response, whose debug information may include the request headers
  (`Authorization`). Do not send these exceptions unfiltered to a third-party service.

## Dependencies

- Required directly now: `symfony/config`, `symfony/dependency-injection`, `symfony/http-kernel`,
  `symfony/http-client-contracts` (`^3.0`) and `symfony/translation-contracts` (`^3.0`). They were already installed
  by `symfony/framework-bundle` and `symfony/translation`: nothing to do unless you pin them.
- `composer.lock` is no longer versioned: a bundle does not need it, the dependencies are resolved by your project.
