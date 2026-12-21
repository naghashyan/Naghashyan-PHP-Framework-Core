# NGS PHP Framework

This repository is the Composer library `naghashyan/ngs-php-framework`.
Target PHP 8.4 as the minimum and maintain compatibility through PHP 8.6.

## Working in this repository

- Read `README.md` and `composer.json` before changing runtime requirements,
  dependencies, or deployment behavior.
- Check `git status --short` and preserve existing work.
- Preserve public APIs, configuration keys, and template helpers unless
  the task calls for a breaking change. Document any migration steps.
- Trace routing changes through `src/routes/`, `src/Dispatcher.php`,
  and the affected request, session, template, or file-streaming code.
- The framework bootstraps from a consuming application's `htdocs`
  directory. Use a small application fixture for integration checks.

## Sass changes

- Follow `bin/ngs-sass`, `src/util/SassBuilder.php`, and the Smarty
  `get_sass_out_dir` helper when changing build or URL behavior.
- A change to compiled CSS should produce a new URL. Identical output
  should keep its URL, and a failed build should leave the active release
  available. Keep earlier releases available for cached pages.
- Update the README when CLI arguments, output locations, or deployment
  steps change.

## Verification

- Run `composer validate --strict`, PHP lint on affected files, and
  `git diff --check`.
- Run affected PHP flows on 8.4 and 8.6. For Sass changes, check first
  publication, rebuilds, failed builds, and the URL rendered by Smarty.
- When updating dependencies, run the corresponding advisory audit
  against the resolved versions and report any checks still pending.
