# The DSN

```dotenv
CRUDIT_TRANSLATION_DSN=crudit://PROJECT_CODE:TOKEN@crudit-studio.example.com
```

- `PROJECT_CODE`: your project's `code` in crudit-studio,
- `TOKEN`: the project's API token,
- host (and optional port) of your crudit-studio instance, always reached over HTTPS.

## Special characters

The `PROJECT_CODE` and the `TOKEN` are URL-decoded: percent-encode the special characters they contain
(`@`, `/`, `:`, `?`, `#`, `%`).

## Plain HTTP (local development)

For a local crudit-studio over plain HTTP, add `?scheme=http`. It is only accepted for `localhost`, `127.0.0.1` and
`[::1]`: the token would travel unencrypted otherwise.

```dotenv
CRUDIT_TRANSLATION_DSN=crudit://PROJECT_CODE:TOKEN@localhost:8328?scheme=http
```

## Limits of a request

| Option | Default | Meaning |
|---|---|---|
| `timeout` | `30` | Seconds without receiving any data. |
| `max_duration` | `120` | Total seconds of a request. |
| `max_size` | `10` | Megabytes of the response, counted as received (the pull asks for an uncompressed response). |

The three options must be numbers greater than 0, otherwise the DSN is refused.

```dotenv
CRUDIT_TRANSLATION_DSN=crudit://PROJECT_CODE:TOKEN@crudit-studio.example.com?timeout=60&max_duration=600&max_size=25
```

A response larger than `max_size` is cut while it is downloaded and the command fails with
`The response is larger than 10 MB`. The whole response is decoded in memory (about 5 times its size): 10 MB
(about 80 000 translations) needs around 50 MB. Raise `max_size` only if your catalogue is bigger and your
`memory_limit` allows it.

## Redirects

Redirects are not followed: put the final URL of crudit-studio in the DSN. A redirect is reported as an error with its
status code.
