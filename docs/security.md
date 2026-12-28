# Security

## The token

The DSN contains the API token of your project: keep it in `.env.local`, in the environment of your servers
or in Symfony secrets, never in a versioned `.env`. If it leaks, rotate the token in crudit-studio.

The token is only sent over HTTPS (plain HTTP is accepted on loopback only), and never follows a redirect.

A `ProviderException` holds the HTTP response, whose debug information may include the request headers
(`Authorization`). Do not send these exceptions unfiltered to a third-party service.

## The response of crudit-studio

The response is not trusted: the domains and the locales end up in the names of the files written by
`translation:pull`. They are checked before anything is written, and the command fails with a `ProviderException`
if one is not valid.

| | Accepted |
|---|---|
| Domain | `^[A-Za-z0-9][A-Za-z0-9_.+-]*$`, without `..` |
| Locale | `^[A-Za-z]{2,3}([_-][A-Za-z0-9]{2,8})*(@[A-Za-z0-9]{2,8})?$` (`fr`, `fr_FR`, `zh-Hant`, `sr@latin`) |
| Message | a string or `null` |

What you did not ask for (`domains` and `locales` of the configuration) is ignored and not validated. The same
rules apply to `translation:push`, before anything is sent.

The error messages sent by crudit-studio are shortened to 200 characters and their control characters are escaped.
Review the result of a pull with `git diff` before committing it, as with any provider.
