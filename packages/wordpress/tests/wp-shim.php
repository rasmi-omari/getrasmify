<?php

// Just enough of WordPress, in memory, for the plugin to run. No database, no network.

declare(strict_types=1);

define('ABSPATH', __DIR__ . '/wp-root/');
define('MINUTE_IN_SECONDS', 60);
define('DAY_IN_SECONDS', 86400);

final class Site
{
    public static string $salt;
    /** @var array<string, mixed> */
    public static array $options;
    /** @var array<string, mixed> */
    public static array $transients;
    /** @var array<string, list<callable>> */
    public static array $hooks = [];
    /** @var list<array{url: string, args: array<string, mixed>}> */
    public static array $requests;
    /** @var list<array<string, mixed>|WP_Error> */
    public static array $replies;
    /** @var array<int, array<string, mixed>> */
    public static array $posts;
    /** @var list<array{int, string, array<mixed>}> */
    public static array $events;
    /** @var list<array{int, string, array<mixed>, string}> */
    public static array $actions;
    /** @var array<string, object> */
    public static array $commands = [];
    /** @var list<string> */
    public static array $output;
    /** @var list<string> */
    public static array $caps;
    public static bool $nonceValid;
    public static bool $cronAccepts;
    public static ?Throwable $thumbnailError;
    public static string $screen;
    public static string $uploads;

    public static function reset(): void
    {
        self::$salt = 'auth-key-one' . 'auth-salt-one';
        self::$options = self::$transients = self::$requests = self::$replies = [];
        self::$posts = self::$events = self::$actions = self::$output = [];
        self::$caps = ['manage_options', 'upload_files', 'edit_post'];
        self::$nonceValid = self::$cronAccepts = true;
        self::$thumbnailError = null;
        self::$screen = 'upload';
        self::$uploads = sys_get_temp_dir() . '/rasmify-' . bin2hex(random_bytes(6));
        mkdir(self::$uploads);
        $_GET = $_POST = [];
    }

    /** @param array<string, string|list<string>> $headers */
    public static function willReply(int $status, string $body, array $headers = []): void
    {
        self::$replies[] = [
            'response' => ['code' => $status],
            'headers' => array_change_key_case($headers),
            'body' => $body,
        ];
    }
}

final class Halted extends Exception
{
}

final class WP_Error
{
    public function __construct(private string $code, private string $message)
    {
    }

    public function get_error_code(): string
    {
        return $this->code;
    }

    public function get_error_message(): string
    {
        return $this->message;
    }
}

final class WP_CLI
{
    public static function add_command($name, $command) { Site::$commands[$name] = $command; }
    public static function log($message) { Site::$output[] = $message; }
    public static function success($message) { Site::$output[] = "Success: $message"; }
    public static function warning($message) { Site::$output[] = "Warning: $message"; }
    public static function error($message) { throw new Halted("exit 1: $message"); }
    public static function confirm($question, $options = []) {
        if (empty($options['yes'])) {
            throw new Halted("asked: $question");
        }
    }
}

final class WP_Post
{
    public function __construct(public int $ID, public string $post_mime_type)
    {
    }
}

function add_filter($hook, $callback, $priority = 10, $args = 1) { Site::$hooks[$hook][] = $callback; return true; }
function add_action($hook, $callback, $priority = 10, $args = 1) { return add_filter($hook, $callback, $priority, $args); }
function apply_filters($hook, $value, ...$rest) {
    foreach (Site::$hooks[$hook] ?? [] as $callback) {
        $value = $callback($value, ...$rest);
    }
    return $value;
}
function do_action($hook, ...$args) {
    foreach (Site::$hooks[$hook] ?? [] as $callback) {
        $callback(...$args);
    }
}

function wp_salt($scheme = 'auth') { return Site::$salt; }
function get_option($name, $default = false) { return Site::$options[$name] ?? $default; }
function update_option($name, $value, $autoload = null) { Site::$options[$name] = $value; return true; }
function delete_option($name) { unset(Site::$options[$name]); return true; }
function get_transient($name) { return Site::$transients[$name] ?? false; }
function set_transient($name, $value, $ttl = 0) { Site::$transients[$name] = $value; return true; }
function delete_transient($name) { unset(Site::$transients[$name]); return true; }

function wp_remote_request($url, $args = []) {
    Site::$requests[] = ['url' => $url, 'args' => $args];
    return array_shift(Site::$replies) ?? throw new LogicException("Unexpected request to $url");
}
function is_wp_error($thing) { return $thing instanceof WP_Error; }
function wp_remote_retrieve_response_code($response) { return $response['response']['code'] ?? ''; }
function wp_remote_retrieve_body($response) { return $response['body'] ?? ''; }
function wp_remote_retrieve_header($response, $header) { return $response['headers'][strtolower($header)] ?? ''; }
function wp_parse_url($url) { return parse_url($url); }
function wp_generate_uuid4() {
    return vsprintf('%s%s-%s-4%.3s-8%.3s-%s%s%s', str_split(bin2hex(random_bytes(16)), 4));
}
function wp_json_encode($value) { return json_encode($value); }

function current_user_can($cap, ...$args) { return in_array($cap, Site::$caps, true); }
function get_current_user_id() { return 1; }
function check_admin_referer($action) { return Site::$nonceValid ? 1 : throw new Halted("bad nonce: $action"); }
function wp_nonce_url($url, $action) { return $url . '&_wpnonce=' . md5($action); }
function wp_nonce_field($action) { echo '<input type="hidden" name="_wpnonce" value="' . md5($action) . '">'; }
function wp_die($message, $title = '', $args = []) { throw new Halted("wp_die: $message"); }
function wp_safe_redirect($url) { throw new Halted("redirect: $url"); }
function admin_url($path = '') { return 'https://shop.example/wp-admin/' . $path; }
function get_current_screen() { return (object) ['id' => Site::$screen]; }
function add_options_page(...$args) { return 'settings_page_rasmify'; }
function wp_admin_notice($message, $args = []) { printf('<div class="notice notice-%s">%s</div>', $args['type'], $message); }
function submit_button() { echo '<button>Save</button>'; }
function disabled($value) { echo $value ? 'disabled="disabled"' : ''; }
function selected($value, $current) { echo $value === $current ? 'selected="selected"' : ''; }

function __($text, $domain) { return $text; }
function _n($one, $many, $count, $domain) { return $count === 1 ? $one : $many; }
function esc_html($text) { return htmlspecialchars((string) $text, ENT_QUOTES); }
function esc_attr($text) { return esc_html($text); }
function esc_url($url) { return esc_html($url); }
function esc_html__($text, $domain) { return esc_html($text); }
function esc_html_e($text, $domain) { echo esc_html($text); }
function sanitize_key($key) { return preg_replace('/[^a-z0-9_\-]/', '', strtolower($key)); }
function sanitize_text_field($text) { return trim(strip_tags($text)); }
function absint($value) { return abs((int) $value); }
function number_format_i18n($number, $decimals = 0) { return number_format($number, $decimals); }
function wp_unslash($value) { return is_string($value) ? stripslashes($value) : $value; }
function wp_slash($value) { return addslashes($value); }

function wp_schedule_single_event($when, $hook, $args = []) {
    if (Site::$cronAccepts) {
        Site::$events[] = [$when, $hook, $args];
    }
    return Site::$cronAccepts;
}
function wp_unschedule_hook($hook) {
    Site::$events = array_values(array_filter(Site::$events, static fn ($event) => $event[1] !== $hook));
}
function is_multisite() { return false; }

function get_attached_file($id) { return Site::$posts[$id]['file'] ?? false; }
function get_post_mime_type($id) { return Site::$posts[$id]['post_mime_type'] ?? false; }
function get_the_title($id) { return Site::$posts[$id]['post_title'] ?? ''; }
function get_post_field($field, $id) { return Site::$posts[$id][$field] ?? ''; }
function wp_get_post_parent_id($id) { return Site::$posts[$id]['post_parent'] ?? 0; }
function get_post_meta($id, $key, $single) { return Site::$posts[$id]['meta'][$key] ?? ''; }
function update_post_meta($id, $key, $value) { Site::$posts[$id]['meta'][$key] = wp_unslash($value); return true; }
function delete_post_meta($id, $key) { unset(Site::$posts[$id]['meta'][$key]); return true; }
function delete_post_meta_by_key($key) {
    foreach (array_keys(Site::$posts) as $id) {
        delete_post_meta($id, $key);
    }
}
function get_posts($args) {
    $matches = static function (array $query, array $meta) use (&$matches): bool {
        if (isset($query['key'])) {
            $value = $meta[$query['key']] ?? null;
            return match ($query['compare']) {
                'NOT EXISTS' => $value === null,
                '<' => $value !== null && $value < $query['value'],
            };
        }
        $any = ($query['relation'] ?? 'AND') === 'OR';
        unset($query['relation']);
        $results = array_map(static fn ($clause) => $matches($clause, $meta), $query);
        return $any ? in_array(true, $results, true) : !in_array(false, $results, true);
    };
    $found = array_filter(Site::$posts, static fn ($post) =>
        in_array($post['post_mime_type'], explode(',', $args['post_mime_type']), true)
        && $matches($args['meta_query'], $post['meta'] ?? []));
    ksort($found);
    return array_slice(array_keys($found), 0, $args['posts_per_page'] === -1 ? null : $args['posts_per_page']);
}
function wp_upload_bits($name, $deprecated, $bits) {
    $file = Site::$uploads . '/' . $name;
    for ($n = 1; file_exists($file); $n++) {
        $file = sprintf('%s/%s-%d.%s', Site::$uploads, pathinfo($name, PATHINFO_FILENAME), $n, pathinfo($name, PATHINFO_EXTENSION));
    }
    file_put_contents($file, $bits);
    return ['file' => $file, 'error' => false];
}
function wp_insert_attachment($post, $file, $parent = 0, $wp_error = false) {
    $id = max([0, ...array_keys(Site::$posts)]) + 1;
    Site::$posts[$id] = $post + ['file' => $file, 'meta' => []];
    return $id;
}
function wp_generate_attachment_metadata($id, $file) { return Site::$thumbnailError === null ? [] : throw Site::$thumbnailError; }
function wp_update_attachment_metadata($id, $data) { return true; }
