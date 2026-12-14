=== Rasmify for WordPress ===
Contributors: rasmi-omari
Tags: webp, image optimization, compress images, media library, wp-cli
Requires at least: 6.4
Tested up to: 7.2
Requires PHP: 8.2
Stable tag: 1.1.0
License: MIT
License URI: https://opensource.org/license/mit

Convert, compress and clean Media Library images with your GetRasmify API key.

== Description ==

Pick one operation under Settings > Rasmify: convert to WebP, compress to JPEG, strip metadata, or replace the background with white. Then run it on one image from the Media Library list, on many with the bulk action, or on the whole library with WP-CLI.

Results are saved as new files. Originals are never changed, and posts keep pointing at the original.

Quality is a number from 1 to 100 and starts at 82. Higher values keep more detail and make larger files.

Bulk jobs run in the background. They use Action Scheduler when WooCommerce or another plugin provides it, and WP-Cron otherwise. WP-Cron depends on site traffic, so large batches take longer.

You need a GetRasmify account. Each operation costs credits; see the [price list](https://getrasmify.com/developers/pricing/).

== Installation ==

1. Upload the plugin under Plugins > Add New and activate it.
2. Create an API key at https://getrasmify.com/account/api-keys/
3. Enter the key under Settings > Rasmify, or define `RASMIFY_API_KEY` in `wp-config.php`.

== Frequently Asked Questions ==

= How do I process an existing library? =

`wp rasmify process --dry-run` lists the images. `wp rasmify process --queue` hands them to the background queue after asking. Images the operation has already been run on are skipped. Add `--limit=500` to work in parts, or pass attachment IDs to pick the images yourself.

= What if a background job stalls? =

An image is not queued twice while its job is waiting. After 15 minutes without a result it can be queued again. The last error is shown under Settings > Rasmify.

= How is the API key stored? =

Encrypted with a key derived from the security salts in `wp-config.php`. If you change the salts, enter the API key again.

= What happens when credits run out? =

WP-CLI stops, queued images fail without being charged, and a notice appears in the Media Library. Add credits and run the failed images again.

== External services ==

This plugin sends the images you choose to process, and your API key, to the GetRasmify API at getrasmify.com. It also sends the key when you save it, to check that it works. Nothing is sent until you enter a key.

GetRasmify [terms](https://getrasmify.com/terms/) and [privacy policy](https://getrasmify.com/privacy/).

== Changelog ==

= 1.1.0 =
* New: `wp rasmify process` runs the chosen operation on many images from the command line.
* New: bulk jobs use Action Scheduler when WooCommerce or another plugin provides it.
* Retries now carry the same idempotency key.
* An image that is already queued is not queued again. A stalled job can be queued again after 15 minutes.
* A thumbnail error no longer discards an image that was already processed.

= 1.0.0 =
* First release.
