# Usage

```bash
# Send local translations to crudit-studio.
# crudit-studio NEVER overwrites a key it already knows (it may have been edited
# by a translator through its UI), so pushing is always safe.
bin/console translation:push crudit

# Fetch translations from crudit-studio into your local files
bin/console translation:pull crudit --force
```

## Initial migration

There is no dedicated init command: the very first `translation:push crudit` against an empty
crudit-studio project uploads your whole local catalogue (every key, locale and domain) and
becomes the starting point managed in crudit-studio.

A large catalogue is sent by batches of 1000 entries (one request each).

## Domains and locales

The `domains` and `locales` of the configuration filter what is pulled. `messages` and `messages+intl-icu` are the
same domain, and `fr-FR` and `fr_FR` the same locale. The names of the domains and of the locales must be plain names
(see [Security](security.md)).

## Translation file formats

The provider itself never reads or writes files: it exchanges message catalogues with the
standard Symfony commands, which handle the local files.

- `translation:push` loads your local files through Symfony's registered loaders, so **every
  format supported by the Translation component works out of the box**: YAML, XLIFF, JSON,
  PHP, CSV, INI, gettext (`.po`/`.mo`), Qt XML (`.ts`), ResourceBundle...
- `translation:pull` writes local files in the format you ask for with `--format`
  (XLIFF 1.2 by default):

```bash
bin/console translation:pull crudit --force --format=yaml
```

## Not supported

`translation:push --delete-missing` (the provider `delete()` operation) is not supported yet:
for now, crudit-studio is the authority and keys are removed through its UI.
