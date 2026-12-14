# Rasmify for WordPress

Runs [GetRasmify](https://getrasmify.com) operations on Media Library images. WordPress 6.4+, PHP 8.2+. Install `rasmify-for-wordpress.zip` from [Releases](https://github.com/rasmi-omari/getrasmify/releases). User documentation is in [`readme.txt`](readme.txt).

## WP-CLI

```sh
wp rasmify process 120 121                  # these attachments
wp rasmify process --limit=500 --dry-run    # list what is left, free
wp rasmify process --queue --yes            # everything, in the background
```

Exits with `0` when every image succeeded and `1` otherwise. A rejected key or an empty balance stops the run.

`--queue` and the bulk action use [Action Scheduler](https://actionscheduler.org) when a plugin such as WooCommerce loads it. Jobs are in the `rasmify` group under Tools > Scheduled Actions. Without it they fall back to WP-Cron.

## Development

```sh
composer install
composer test
composer analyse
scripts/package.sh    # writes rasmify-for-wordpress.zip
```

The tests run against an in-memory stand-in for WordPress, so they need no database.
