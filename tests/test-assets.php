<?php

$root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . uniqid('amo-js-', true);
mkdir($root . '/wp-includes/js', 0777, true);
mkdir($root . '/wp-content/plugins/demo', 0777, true);
mkdir($root . '/wp-content/themes/demo', 0777, true);
mkdir($root . '/wp-content/uploads', 0777, true);
file_put_contents($root . '/wp-includes/js/queued.js', 'queued');
file_put_contents($root . '/wp-includes/js/footer.js', 'footer');
file_put_contents($root . '/wp-includes/js/admin.js', 'admin');
file_put_contents($root . '/wp-includes/js/queued.css', 'body { color: red; }');
file_put_contents($root . '/wp-content/plugins/demo/plugin.js', 'plugin');
file_put_contents($root . '/wp-content/themes/demo/theme.js', 'theme');
file_put_contents($root . '/wp-content/themes/demo/theme-copy.js', 'theme');
file_put_contents($root . '/wp-content/uploads/outside.js', 'outside');
file_put_contents($root . '/wp-content/plugins/demo/safe.css', 'body { background: url("https://example.test/a.png"); }');
file_put_contents($root . '/wp-content/themes/demo/relative.css', 'body { background: url(../image.png); }');
file_put_contents($root . '/wp-content/themes/demo/import.css', '@import "other.css";');
file_put_contents($root . '/wp-content/themes/demo/escape.css', 'body { background: \\75rl(image.png); }');
file_put_contents($root . '/wp-content/themes/demo/long.css', "/* heading */\nbody{}\n" . str_repeat('a', 200000) . ' url(../target.png);');

define('ABSPATH', $root . '/');
define('WPINC', 'wp-includes');
define('WP_CONTENT_DIR', $root . '/wp-content');

class WP_Dependencies
{
    public $base_url = 'https://example.test/wordpress';
    public $queue = [];
    public $to_do = [];
    public $registered = [];
}

class WP_Scripts extends WP_Dependencies {}
class WP_Styles extends WP_Dependencies {}

class Test_DB
{
    public $prefix = 'wp_';
    public $insert_id = 0;
    public $last_error = '';
    public $rows = [];
    public $settings = [];

    public function prepare($sql, ...$args)
    {
        foreach ($args as $arg) {
            $replacement = is_int($arg) ? (string) $arg : "'" . $arg . "'";
            $sql = preg_replace('/%[sd]/', $replacement, $sql, 1);
        }
        return $sql;
    }

    public function get_row($sql)
    {
        if (preg_match('/WHERE id = (\d+)/', $sql, $id)) {
            return $this->rows[(int) $id[1]] ?? null;
        }
        preg_match("/file_hash = '([^']+)'/", $sql, $match);
        preg_match("/source_type = '([^']+)'/", $sql, $type);
        preg_match("/path_hash = '([^']+)'/", $sql, $path);
        foreach ($this->rows as $row) {
            if ($row->file_hash === ($match[1] ?? '') &&
                $row->source_type === ($type[1] ?? '') &&
                $row->path_hash === ($path[1] ?? '') &&
                (strpos($sql, "status = 'active'") === false || $row->status === 'active')) {
                $result = clone $row;
                if (strpos($sql, 'COALESCE(s.rewrite_enabled') !== false) {
                    $result->rewrite_enabled = $this->settings[$row->path_hash] ?? 1;
                }
                return $result;
            }
        }
        return null;
    }

    public function get_var($sql)
    {
        if (preg_match("/path_hash = '([^']+)'/", $sql, $match)) {
            $rows = array_filter($this->rows, static function ($row) use ($match) { return $row->path_hash === $match[1]; });
            if (strpos($sql, 'MAX(version_no)') !== false) {
                return $rows ? max(array_map(static function ($row) { return $row->version_no; }, $rows)) : null;
            }
            if (strpos($sql, 'SELECT rewrite_enabled') !== false) {
                $row = $rows ? end($rows) : null;
                return $row ? $row->rewrite_enabled : null;
            }
        }
        return null;
    }

    public function insert($table, $data, $format)
    {
        $this->insert_id++;
        $this->rows[$this->insert_id] = (object) array_merge(['id' => $this->insert_id], $data);
    }

    public function query($sql)
    {
        if (preg_match("/VALUES \\('([^']+)', (\\d)\\)/", $sql, $match)) {
            $this->settings[$match[1]] = (int) $match[2];
            return 1;
        }
        return false;
    }

    public function update($table, $data, $where, $format, $where_format)
    {
        foreach ($this->rows as $row) {
            if ((isset($where['id']) && $row->id !== $where['id']) ||
                (isset($where['path_hash']) && $row->path_hash !== $where['path_hash'])) {
                continue;
            }
            foreach ($data as $key => $value) {
                $row->$key = $value;
            }
        }
        return 1;
    }
}

$wpdb = new Test_DB();
$wp_scripts = new WP_Scripts();
$wp_styles = new WP_Styles();
$hooks = [];
$options = ['core_enabled' => 1, 'async_upload' => 1, 'frontend_only' => 1];
$is_admin = false;
$uploads = [];
$cors_header = '*';

class Test_Provider
{
    public function uploadFile($path, $key) { global $uploads; $uploads[] = [$path, $key]; return true; }
    public function getDomain() { return 'https://cdn.example.test'; }
}
class Test_Provider_Factory
{
    public static function create($key) { return new Test_Provider(); }
}
class_alias('Test_Provider_Factory', 'Advanced_Media_Offloader\\Factories\\CloudProviderFactory');

function add_action($name, $callback, $priority = 10, $args = 1) { global $hooks; $hooks[$name] = $callback; }
function add_filter($name, $callback, $priority = 10, $args = 1) { add_action($name, $callback, $priority, $args); }
function get_option($name, $default = []) { global $options; return $options; }
function is_admin() { global $is_admin; return $is_admin; }
function home_url($path = '') { return 'https://example.test' . $path; }
function site_url($path = '') { return 'https://example.test/wordpress' . $path; }
function content_url($path = '') { return site_url('/wp-content' . $path); }
function includes_url() { return site_url('/wp-includes/'); }
function trailingslashit($value) { return rtrim($value, '/\\') . '/'; }
function untrailingslashit($value) { return rtrim($value, '/\\'); }
function wp_parse_url($url) { return parse_url($url); }
function wp_normalize_path($path) { return str_replace('\\', '/', $path); }
function wp_basename($path) { return basename($path); }
function current_time($type, $gmt) { return '2026-01-01 00:00:00'; }
function wp_next_scheduled($hook) { return true; }
function wp_schedule_single_event($time, $hook) { throw new RuntimeException('Unexpected scheduling'); }
function advmo_get_cloud_provider_key() { return 'test'; }
function esc_url_raw($url) { return $url; }
function wp_remote_head($url, $args) { global $cors_header; return ['access-control-allow-origin' => $cors_header]; }
function is_wp_error($value) { return false; }
function wp_remote_retrieve_header($response, $name) { return $response[$name] ?? ''; }
function absint($value) { return abs((int) $value); }
function check_ajax_referer($action, $field) { if (($_POST[$field] ?? '') !== 'valid') { throw new RuntimeException('Invalid nonce'); } }
function current_user_can($capability) { global $allowed; return $allowed; }
class Ajax_Result extends Exception
{
    public $success;
    public $payload;
    public function __construct($success, $payload) { $this->success = $success; $this->payload = $payload; }
}
function wp_send_json_success($data) { throw new Ajax_Result(true, $data); }
function wp_send_json_error($data, $status = null) { throw new Ajax_Result(false, $data); }

function ajax_call($callback, $data)
{
    $_POST = array_merge(['nonce' => 'valid'], $data);
    try { $callback(); } catch (Ajax_Result $result) { return $result; }
    throw new RuntimeException('AJAX request did not return a response.');
}

function check($condition, $message)
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

try {
    require __DIR__ . '/../includes/class-assets.php';
    \Cantuaria_AMO_JS_Offload\Assets::instance()->init();

    $wp_scripts->registered['queued'] = (object) ['src' => '/wp-includes/js/queued.js'];
    $wp_scripts->queue = ['queued'];
    $hooks['wp_enqueue_scripts']();
    check(count($wpdb->rows) === 1, 'Frontend queued script was not detected.');
    check($wpdb->rows[1]->relative_path === 'js/queued.js', 'Incorrect relative path for a subdirectory installation.');

    $url = 'https://example.test/wordpress/wp-includes/js/footer.js?ver=1';
    check($hooks['script_loader_src']($url, 'footer') === $url, 'Pending script must remain local.');
    check(count($wpdb->rows) === 2, 'Script printed after enqueueing was not detected.');
    $wpdb->rows[2]->status = 'active';
    $wpdb->rows[2]->cloud_url = 'https://cdn.example.test/footer.js';
    check($hooks['script_loader_src']($url, 'footer') === $wpdb->rows[2]->cloud_url, 'Active frontend script was not rewritten.');

    $is_admin = true;
    check($hooks['script_loader_src']($url, 'footer') === $url, 'Frontend-only setting must keep admin scripts local.');
    $admin_url = 'https://example.test/wordpress/wp-includes/js/admin.js';
    check($hooks['script_loader_src']($admin_url, 'admin') === $admin_url, 'Pending admin script must remain local.');
    check(count($wpdb->rows) === 3, 'Frontend-only setting prevented admin detection.');

    $is_admin = false;
    $external = 'https://other.example.test/wordpress/wp-includes/js/footer.js';
    check($hooks['script_loader_src']($external, 'external') === $external, 'External script was modified.');

    $plugin = site_url('/wp-content/plugins/demo/plugin.js');
    $theme = site_url('/wp-content/themes/demo/theme.js');
    $hooks['script_loader_src']($plugin, 'plugin');
    $hooks['script_loader_src']($theme, 'theme');
    check($wpdb->rows[4]->source_type === 'plugin', 'Local plugin JS was not detected.');
    check($wpdb->rows[5]->source_type === 'theme', 'Local theme JS was not detected.');
    foreach ([
        site_url('/wp-content/uploads/outside.js'),
        site_url('/other/wp-includes/js/footer.js'),
        site_url('/wp-content/plugins/../uploads/outside.js'),
        site_url('/wp-content/plugins/demo/plugin.js%00'),
        'https://other.example.test/wordpress/wp-content/plugins/demo/plugin.js',
    ] as $outside) {
        check($hooks['script_loader_src']($outside, 'outside') === $outside, 'Disallowed script was modified.');
    }
    check(count($wpdb->rows) === 5, 'Disallowed script was registered.');

    $safe = site_url('/wp-content/plugins/demo/safe.css');
    $relative = site_url('/wp-content/themes/demo/relative.css');
    $import = site_url('/wp-content/themes/demo/import.css');
    $escape = site_url('/wp-content/themes/demo/escape.css');
    foreach ([$safe, $relative, $import, $escape] as $style) {
        check($hooks['style_loader_src']($style, 'style') === $style, 'Pending CSS must remain local.');
    }
    check($wpdb->rows[6]->source_type === 'plugin_css', 'Plugin CSS was not detected.');
    check($wpdb->rows[7]->source_type === 'theme_css', 'Theme CSS was not detected.');
    $assets = \Cantuaria_AMO_JS_Offload\Assets::instance();
    $validator = new ReflectionMethod($assets, 'validate_css_for_offload');
    try {
        $validator->invoke($assets, $root . '/wp-content/themes/demo/long.css');
        throw new RuntimeException('Minified relative CSS was accepted.');
    } catch (RuntimeException $error) {
        check(strpos($error->getMessage(), 'Linha 3: url(../target.png)') !== false, 'Minified CSS warning lacks the offending reference.');
        check(mb_strlen($error->getMessage()) <= 300, 'Minified CSS warning is too long.');
    }
    check($assets->upload_asset(6), 'Safe CSS upload failed.');
    check($hooks['style_loader_src']($safe, 'style') === $wpdb->rows[6]->cloud_url, 'Active CSS was not rewritten.');
    foreach ([7, 8, 9] as $id) {
        check(!$assets->upload_asset($id), 'Potentially relative CSS was uploaded.');
        check($wpdb->rows[$id]->status === 'failed' && !empty($wpdb->rows[$id]->error_message), 'CSS rejection was not reported.');
        check(strpos($wpdb->rows[$id]->error_message, 'Linha 1:') !== false, 'CSS warning does not identify a line.');
    }
    check(count($uploads) === 1, 'Unexpected CSS upload.');
    check($hooks['style_loader_src']($relative, 'style') === $relative, 'Rejected CSS must remain local.');
    $warning = $wpdb->rows[7]->error_message;
    $allowed = true;
    $result = ajax_call($hooks['wp_ajax_cantuaria_amo_js_upload'], ['id' => '7', 'force' => '1']);
    check($result->success && $wpdb->rows[7]->status === 'active', 'Forced upload failed.');
    check($wpdb->rows[7]->warning_message === $warning, 'Forced upload lost its warning.');
    check($wpdb->settings[$wpdb->rows[7]->path_hash] === 0 && $hooks['style_loader_src']($relative, 'style') === $relative, 'Forced upload must remain local.');
    $result = ajax_call($hooks['wp_ajax_cantuaria_amo_js_toggle'], ['id' => '7', 'enabled' => '1']);
    check($result->success && $hooks['style_loader_src']($relative, 'style') === $wpdb->rows[7]->cloud_url, 'Enabling a forced asset did not rewrite.');
    $is_admin = true;
    check($hooks['style_loader_src']($relative, 'style') === $relative, 'Frontend-only setting must override the file toggle.');
    $options['frontend_only'] = 0;
    check($hooks['style_loader_src']($relative, 'style') === $wpdb->rows[7]->cloud_url, 'Enabled asset did not rewrite in admin.');
    $options['frontend_only'] = 1;
    $is_admin = false;
    $result = ajax_call($hooks['wp_ajax_cantuaria_amo_js_toggle'], ['id' => '7', 'enabled' => '0']);
    check($result->success && $hooks['style_loader_src']($relative, 'style') === $relative, 'Disabling an asset did not keep it local.');
    $allowed = false;
    $result = ajax_call($hooks['wp_ajax_cantuaria_amo_js_toggle'], ['id' => '7', 'enabled' => '1']);
    check(!$result->success && $wpdb->settings[$wpdb->rows[7]->path_hash] === 0, 'Unauthorized toggle was accepted.');
    $allowed = true;
    $result = ajax_call($hooks['wp_ajax_cantuaria_amo_js_toggle'], ['id' => '7', 'enabled' => 'invalid']);
    check(!$result->success, 'Invalid toggle value was accepted.');
    file_put_contents($root . '/wp-content/themes/demo/relative.css', 'body { background: url(../new-image.png); }');
    $hooks['style_loader_src']($relative, 'style');
    $new_version = $wpdb->rows[10];
    check($new_version->version_no === 2 && $new_version->path_hash === $wpdb->rows[7]->path_hash &&
        $wpdb->settings[$new_version->path_hash] === 0, 'New version did not inherit the file setting.');
    check($assets->upload_asset(10, true) === false, 'A pending asset was force-uploaded.');
    $wpdb->rows[8]->error_message = 'CSS mantido local: contém referências potencialmente relativas ou sintaxe que impede sua verificação.';
    $import_warning = $assets->asset_warning($wpdb->rows[8]);
    check(strpos($import_warning, 'Linha 1: @import') !== false, 'Legacy CSS warning was not enriched.');
    $cors_header = '';
    check(!$assets->upload_asset(8, true), 'Forced upload bypassed CORS verification.');
    check($wpdb->rows[8]->warning_message === $import_warning, 'A failed forced upload lost the original warning.');
    $cors_header = '*';
    check($assets->upload_asset(8, true) && $wpdb->rows[8]->warning_message === $import_warning, 'Retry lost the original warning.');
    $is_admin = true;
    check($hooks['style_loader_src']($safe, 'style') === $safe, 'Frontend-only setting must keep admin CSS local.');
    $is_admin = false;
    $wp_styles->registered['queued-style'] = (object) ['src' => '/wp-includes/js/queued.css'];
    $wp_styles->queue = ['queued-style'];
    $hooks['wp_enqueue_scripts']();
    check($wpdb->rows[11]->source_type === 'core_css', 'Queued core CSS was not detected.');
    check($assets->upload_asset(4), 'Local plugin JS upload failed.');
    $wpdb->rows[5]->source_url = site_url('/wp-content/uploads/outside.js');
    check(!$assets->upload_asset(5), 'A queued asset with an invalid source was uploaded.');
    check($wpdb->rows[5]->status === 'failed' && !empty($wpdb->rows[5]->error_message), 'Invalid queued source was not reported.');
    check(!$assets->upload_asset(5, true), 'Forced upload bypassed the local source restriction.');
    check(count($uploads) === 5, 'An invalid source reached the provider.');
    $copy = site_url('/wp-content/themes/demo/theme-copy.js');
    $hooks['script_loader_src']($copy, 'theme-copy');
    check($wpdb->rows[12]->file_hash === $wpdb->rows[5]->file_hash &&
        $wpdb->rows[12]->path_hash !== $wpdb->rows[5]->path_hash, 'Identical files were not registered independently.');
    $outside_style = 'https://other.example.test/wordpress/wp-content/plugins/demo/safe.css';
    check($hooks['style_loader_src']($outside_style, 'external') === $outside_style, 'External CSS was modified.');
    $options['core_enabled'] = 0;
    check($hooks['script_loader_src']($url, 'footer') === $url, 'Disabled offload rewrote a script.');
    check($hooks['style_loader_src']($safe, 'style') === $safe, 'Disabled offload rewrote CSS.');
    check(count($wpdb->rows) === 12, 'Unexpected asset registration.');
    echo "Asset detection tests passed.\n";
} finally {
    unlink($root . '/wp-includes/js/queued.js');
    unlink($root . '/wp-includes/js/footer.js');
    unlink($root . '/wp-includes/js/admin.js');
    unlink($root . '/wp-includes/js/queued.css');
    unlink($root . '/wp-content/plugins/demo/plugin.js');
    unlink($root . '/wp-content/themes/demo/theme.js');
    unlink($root . '/wp-content/themes/demo/theme-copy.js');
    unlink($root . '/wp-content/uploads/outside.js');
    unlink($root . '/wp-content/plugins/demo/safe.css');
    unlink($root . '/wp-content/themes/demo/relative.css');
    unlink($root . '/wp-content/themes/demo/import.css');
    unlink($root . '/wp-content/themes/demo/escape.css');
    unlink($root . '/wp-content/themes/demo/long.css');
    rmdir($root . '/wp-includes/js');
    rmdir($root . '/wp-includes');
    rmdir($root . '/wp-content/plugins/demo');
    rmdir($root . '/wp-content/plugins');
    rmdir($root . '/wp-content/themes/demo');
    rmdir($root . '/wp-content/themes');
    rmdir($root . '/wp-content/uploads');
    rmdir($root . '/wp-content');
    rmdir($root);
}
