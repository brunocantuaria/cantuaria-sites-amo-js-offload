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
file_put_contents($root . '/wp-content/uploads/outside.js', 'outside');
file_put_contents($root . '/wp-content/plugins/demo/safe.css', 'body { background: url("https://example.test/a.png"); }');
file_put_contents($root . '/wp-content/themes/demo/relative.css', 'body { background: url(../image.png); }');
file_put_contents($root . '/wp-content/themes/demo/import.css', '@import "other.css";');
file_put_contents($root . '/wp-content/themes/demo/escape.css', 'body { background: \\75rl(image.png); }');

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
    public $rows = [];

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
        foreach ($this->rows as $row) {
            if ($row->file_hash === ($match[1] ?? '') &&
                $row->source_type === ($type[1] ?? '') &&
                (strpos($sql, "status = 'active'") === false || $row->status === 'active')) {
                return $row;
            }
        }
        return null;
    }

    public function get_var($sql)
    {
        return null;
    }

    public function insert($table, $data, $format)
    {
        $this->insert_id++;
        $this->rows[$this->insert_id] = (object) array_merge(['id' => $this->insert_id], $data);
    }

    public function update($table, $data, $where, $format, $where_format)
    {
        foreach ($data as $key => $value) {
            $this->rows[$where['id']]->$key = $value;
        }
    }
}

$wpdb = new Test_DB();
$wp_scripts = new WP_Scripts();
$wp_styles = new WP_Styles();
$hooks = [];
$options = ['core_enabled' => 1, 'async_upload' => 1, 'frontend_only' => 1];
$is_admin = false;
$uploads = [];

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
function wp_remote_head($url, $args) { return ['access-control-allow-origin' => '*']; }
function is_wp_error($value) { return false; }
function wp_remote_retrieve_header($response, $name) { return $response[$name] ?? ''; }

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
    check($assets->upload_asset(6), 'Safe CSS upload failed.');
    check($hooks['style_loader_src']($safe, 'style') === $wpdb->rows[6]->cloud_url, 'Active CSS was not rewritten.');
    foreach ([7, 8, 9] as $id) {
        check(!$assets->upload_asset($id), 'Potentially relative CSS was uploaded.');
        check($wpdb->rows[$id]->status === 'failed' && !empty($wpdb->rows[$id]->error_message), 'CSS rejection was not reported.');
    }
    check(count($uploads) === 1, 'Unexpected CSS upload.');
    check($hooks['style_loader_src']($relative, 'style') === $relative, 'Rejected CSS must remain local.');
    $is_admin = true;
    check($hooks['style_loader_src']($safe, 'style') === $safe, 'Frontend-only setting must keep admin CSS local.');
    $is_admin = false;
    $wp_styles->registered['queued-style'] = (object) ['src' => '/wp-includes/js/queued.css'];
    $wp_styles->queue = ['queued-style'];
    $hooks['wp_enqueue_scripts']();
    check($wpdb->rows[10]->source_type === 'core_css', 'Queued core CSS was not detected.');
    check($assets->upload_asset(4), 'Local plugin JS upload failed.');
    $wpdb->rows[5]->source_url = site_url('/wp-content/uploads/outside.js');
    check(!$assets->upload_asset(5), 'A queued asset with an invalid source was uploaded.');
    check($wpdb->rows[5]->status === 'failed' && !empty($wpdb->rows[5]->error_message), 'Invalid queued source was not reported.');
    check(count($uploads) === 2, 'An invalid source reached the provider.');
    $outside_style = 'https://other.example.test/wordpress/wp-content/plugins/demo/safe.css';
    check($hooks['style_loader_src']($outside_style, 'external') === $outside_style, 'External CSS was modified.');
    $options['core_enabled'] = 0;
    check($hooks['script_loader_src']($url, 'footer') === $url, 'Disabled offload rewrote a script.');
    check($hooks['style_loader_src']($safe, 'style') === $safe, 'Disabled offload rewrote CSS.');
    check(count($wpdb->rows) === 10, 'Unexpected asset registration.');
    echo "Asset detection tests passed.\n";
} finally {
    unlink($root . '/wp-includes/js/queued.js');
    unlink($root . '/wp-includes/js/footer.js');
    unlink($root . '/wp-includes/js/admin.js');
    unlink($root . '/wp-includes/js/queued.css');
    unlink($root . '/wp-content/plugins/demo/plugin.js');
    unlink($root . '/wp-content/themes/demo/theme.js');
    unlink($root . '/wp-content/uploads/outside.js');
    unlink($root . '/wp-content/plugins/demo/safe.css');
    unlink($root . '/wp-content/themes/demo/relative.css');
    unlink($root . '/wp-content/themes/demo/import.css');
    unlink($root . '/wp-content/themes/demo/escape.css');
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
