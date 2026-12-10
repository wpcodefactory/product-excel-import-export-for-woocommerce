# Vendored dependencies

All third-party libraries used by the plugin live in the root `vendor/` folder
and are managed by the root `composer.json`:

- `phpoffice/phpspreadsheet` (and its dependencies: `markbaker/matrix`,
  `markbaker/complex`, `maennchen/zipstream-php`, `psr/simple-cache`,
  `composer/pcre`)
- `wpfactory/wpfactory-cross-selling`
- `wpfactory/wpfactory-admin-menu`

WordPress loads all plugins in a single process, so every library the plugin
bundles must use a unique namespace. The third-party packages above are shipped
with their namespaces rewritten to the plugin's own `WPFactory\PEIE\Vendor\` prefix
(e.g. `PhpOffice\PhpSpreadsheet\` becomes `WPFactory\PEIE\Vendor\PhpOffice\PhpSpreadsheet\`).
The two `wpfactory/*` packages already use the unique `WPFactory\` namespace and
are left untouched.

## Updating the libraries

1. Change the version in `composer.json`, e.g.:

   composer require "phpoffice/phpspreadsheet:^3.12" --no-update

2. Install the new versions:

   composer update

   Composer rewrites the third-party namespaces automatically afterwards via the
   `post-install-cmd` / `post-update-cmd` scripts in `composer.json`. If you need
   to run it by hand (e.g. after touching `vendor/` manually):

   php composer-build/prefix.php

3. Commit `vendor/`, `composer.json` and `composer.lock`.

The prefixed PSR-4 mappings are declared in the `autoload` section of the root
`composer.json`, so Composer generates a correct autoloader automatically on
every `composer install` / `composer update` — there is nothing else to run.

## Notes

- The prefix step is idempotent: it skips files that already contain the
  `WPFactory\PEIE\Vendor\` prefix.
- Dead files removed by `composer-build/prefix.php` (PhpSpreadsheet's PHPUnit-only
  `Helper/Handler.php` and `maennchen/zipstream-php`'s `results.sarif`) are also
  excluded from the release zip in `.distignore`/`.gitattributes` as a belt and
  suspenders measure.

## Gotchas

- `markbaker/complex` and `markbaker/matrix` dists contain no `functions/` /
  `operations/` directories; PhpSpreadsheet uses only their class APIs
  (`Complex\Functions::*`, `Complex->add()`, `Matrix\Functions::*`). Do not
  re-add the old global-function files or a `files` autoload entry for them —
  the prefixed PSR-4 mappings in `composer.json` are all that is needed.
- `composer.lock` is committed for reproducible builds but excluded from the
  plugin zip via `.gitattributes` (and `.distignore`), so it never ships to
  WordPress.org.
