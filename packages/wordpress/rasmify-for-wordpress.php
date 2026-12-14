<?php
/**
 * Plugin Name:       Rasmify for WordPress
 * Plugin URI:        https://github.com/rasmi-omari/getrasmify
 * Description:       Convert, compress and clean Media Library images with your GetRasmify API key.
 * Version:           1.0.0
 * Requires at least: 6.4
 * Requires PHP:      8.2
 * Author:            Rasmi Al-Omari
 * Author URI:        https://getrasmify.com
 * License:           MIT
 * License URI:       https://opensource.org/license/mit
 * Text Domain:       rasmify-for-wordpress
 */

declare(strict_types=1);

defined('ABSPATH') || exit;

if (is_readable(__DIR__ . '/vendor/autoload.php')) {
    require_once __DIR__ . '/vendor/autoload.php';
} else {
    spl_autoload_register(static function (string $class): void {
        $prefix = 'Rasmify\\WordPress\\';
        if (!str_starts_with($class, $prefix)) {
            return;
        }
        $file = __DIR__ . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_readable($file)) {
            require_once $file;
        }
    });
}

(new Rasmify\WordPress\Plugin())->register();
