# NGS PHP Framework

NGS is a component-based PHP framework for building web applications and APIs.
It provides module routing, request handlers, Smarty templates, asset builders,
and database adapters.

## Requirements

- PHP 8.4 or later in the PHP 8 series, including PHP 8.6.
- Composer to install the framework and its dependencies.
- The Sass compiler uses `mbstring`.

## Quick start

Create a project and install NGS.

```sh
mkdir my-ngs-app
cd my-ngs-app
composer require naghashyan/ngs-php-framework
mkdir -p conf htdocs
```

Use this layout for a minimal application.

```text
my-ngs-app/
├── composer.json
├── conf/
│   ├── modules.json
│   └── routes.json
├── htdocs/
│   └── index.php
└── vendor/
```

Set the default module in `conf/modules.json`.

```json
{
  "default": {
    "default": { "dir": "app" }
  }
}
```

Start with an empty route map in `conf/routes.json`.

```json
{}
```

Create `htdocs/index.php` to check that Composer loads the framework and NGS
selects the default module.

```php
<?php

chdir(__DIR__);
$_SERVER['HTTP_HOST'] = 'localhost'; // Fixed host for this local bootstrap example.
require dirname(__DIR__) . '/vendor/autoload.php';

header('Content-Type: text/plain; charset=utf-8');
echo 'NGS module: ' . NGS()->getModulesRoutesEngine()->getModuleNS() . PHP_EOL;
```

From the application root, run the local PHP server.

```sh
php -S 127.0.0.1:8080 -t htdocs
```

Open [http://127.0.0.1:8080](http://127.0.0.1:8080). The response should read
`NGS module: app`. The smoke test exercises module selection. Add application
handlers and route definitions when wiring up page and API requests.

## Docker development

For teams using the NGS development image, save this as `compose.yaml` in the
application root. It mounts the project and publishes the web port on localhost.

```yaml
services:
  app:
    image: ngsadminuser/ngs-php-framework:latest
    working_dir: /var/www/html
    ports:
      - "127.0.0.1:8080:80"
    volumes:
      - .:/var/www/html
    environment:
      PHP_VERSION: "8.4"
      XDEBUG_ENABLED: "0"
```

Run the following commands from the application root. Check the PHP version
inside the container because it depends on the selected image.

```sh
docker compose up -d
docker compose exec app php -v
docker compose exec app composer require naghashyan/ngs-php-framework
```

Use the `conf/` and `htdocs/` files from the quick start, then open
[http://localhost:8080](http://localhost:8080).

### Optional team Compose template

Teams with access to the internal NGS Compose repository can add it as a
submodule.

```sh
git submodule add https://stash.naghashyan.com/scm/ngs/ngs-docker-compose.git docker-compose
```

For an existing checkout that already declares the submodule, fetch it with
`git submodule update --init --recursive`. Follow the template's instructions
for adding a Compose override, starting the project with `Start-Compose.ps1`,
or resetting local database data with `Remove-MySQL-Volume.ps1`. Resetting the
volume deletes the local database data stored in it.

## Publish Sass before deploying

Run the Sass build from the application root. Use the host and, for a
path-mounted module, the mount path that select the module.

```sh
vendor/bin/ngs-sass admin.example.com
vendor/bin/ngs-sass example.com --all /admin
```

The command compiles each bundle in the module's Sass `builder.json`. Use the
all-bundle build for deployments so changes to shared imports reach every
bundle. To rebuild a single bundle, pass its output name. The first publication
also builds the other configured bundles.

```sh
vendor/bin/ngs-sass admin.example.com im-styles.css
```

Use the Smarty helper to link to the published release.

```smarty
<link rel="stylesheet" href='{ngs cmd="get_sass_out_dir"}/im-styles.css'>
```

Changed CSS gets a new directory URL. Identical output keeps its URL, and a
failed build leaves the active release available. If set, the optional
`SASS_BUILD_VERSION` value stays in the URL as an `X.Y.Z` prefix.

### Deploying with a CDN

1. Publish the generated CSS directories from each module's `htdocs/out` to the
   CDN origin.
2. Activate the matching `.ngs-sass-release` pointer with the application after
   the CSS is available. By default, the pointer is in `htdocs/out/sass`, or in
   `htdocs/out/sass/<version>` when `SASS_BUILD_VERSION` is set.
3. Keep earlier CSS releases available while published pages or cached HTML
   still reference them.

Development requests routed to the Sass builder compile the current source
and send `Cache-Control: no-store`. Set `ENVIRONMENT` on the command when the
application loads environment-specific configuration.

## Smarty templates and caching

NGS uses Smarty 5. Templates can use expressions such as
`{$title ?? 'Untitled'}` and the existing `{ngs}`, `{nest}`, and `{nestLoad}`
plugins.

Smarty reuses compiled templates and checks source changes by default. For
production deployments with immutable template files, set a unique release ID
in the application's `conf/constants.php`.

```php
NGS()->define('SMARTY_CACHE_VERSION', 'your-release-id');
```

Change the ID when deploying new templates, Smarty plugins, or compiler
settings. NGS uses a release-specific subdirectory in both the configured
compile and cache directories. Production skips template modification checks
for that release. Development and staging keep checking template changes.
Keep both directories writable by PHP and outside the web root. Retire old
release directories once the corresponding application instances are gone.

Rendered output caching is opt-in. Use it for public fragments whose output
can be shared. Pass a key that covers every variant of the output, such as
locale or catalog version. Keep account data and session-specific values out
of shared fragments.

```php
$smarty = new \ngs\templater\NgsSmartyTemplater(false);
echo $smarty->fetchCachedFragment('public-navigation.tpl', 'navigation:en', 300, [
    'locale' => 'en',
]);
```

The lifetime is in seconds. Use
`$smarty->clearCachedFragment('public-navigation.tpl', 'navigation:en')` to clear
that entry in the active release. This API leaves normal response rendering
uncached.

## Upgrading an existing app

1. Check that the build, CLI, and web runtimes are all using at least PHP 8.4.
2. Update the application's Composer lockfile for the new NGS release. Review
   custom Smarty extensions against Smarty 5 and custom Sass builders against
   scssphp 2.
3. Run the all-bundle Sass command for each module. Check that templates using
   `get_sass_out_dir` reference the new release and that those URLs load through
   the CDN before switching production traffic.

## Contributing

See [AGENTS.md](AGENTS.md) for the repository workflow and verification commands.
[CLAUDE.md](CLAUDE.md) imports the same instructions for Claude Code.

NGS is distributed under the [MIT license](LICENSE).
