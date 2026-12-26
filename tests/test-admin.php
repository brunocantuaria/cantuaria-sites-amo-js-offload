<?php

define('ABSPATH', __DIR__ . '/');
define('OBJECT_K', 'OBJECT_K');

class Admin_Test_DB
{
    public $prefix = 'wp_';
    public $last_error = '';
    public $rows = [];

    public function prepare($sql, ...$args)
    {
        foreach ($args as $arg) {
            $sql = preg_replace('/%[sd]/', is_int($arg) ? (string) $arg : "'" . $arg . "'", $sql, 1);
        }
        return $sql;
    }

    private function filtered($sql)
    {
        $rows = $this->rows;
        foreach (['source_type', 'status'] as $column) {
            if (preg_match('/a\.' . $column . ' IN \(([^)]+)\)/', $sql, $match)) {
                preg_match_all("/'([^']+)'/", $match[1], $values);
                $rows = array_filter($rows, static function ($row) use ($column, $values) {
                    return in_array($row->$column, $values[1], true);
                });
            }
        }
        return array_reverse(array_values($rows));
    }

    public function get_var($sql)
    {
        return count($this->filtered($sql));
    }

    public function get_results($sql, $format = null)
    {
        if ($format === OBJECT_K) {
            $stats = [];
            foreach ($this->rows as $row) {
                if (!isset($stats[$row->status])) {
                    $stats[$row->status] = (object) ['total' => 0];
                }
                $stats[$row->status]->total++;
            }
            return $stats;
        }
        preg_match('/LIMIT (\d+) OFFSET (\d+)/', $sql, $match);
        return array_slice($this->filtered($sql), (int) $match[2], (int) $match[1]);
    }
}

$wpdb = new Admin_Test_DB();
class Admin_Test_Assets
{
    public static function instance() { return new self(); }
    public function asset_warning($asset) { return !empty($asset->error_message) ? $asset->error_message : $asset->warning_message; }
}
class_alias('Admin_Test_Assets', 'Cantuaria_AMO_JS_Offload\\Assets');
for ($id = 1; $id <= 31; $id++) {
    $wpdb->rows[] = (object) [
        'id' => $id,
        'handle' => 'handle-' . $id,
        'source_type' => $id <= 26 ? 'plugin_css' : ($id <= 29 ? 'theme' : 'core'),
        'relative_path' => 'demo/file-' . $id . '.css',
        'path_hash' => hash('sha256', (string) $id),
        'version_no' => 1,
        'file_hash' => str_repeat('a', 64),
        'status' => $id <= 26 ? 'failed' : ($id <= 29 ? 'active' : ($id === 30 ? 'pending' : 'uploading')),
        'error_message' => $id <= 26 ? 'Linha 2: ' . str_repeat('x', 400) : '',
        'warning_message' => $id === 29 ? 'Aviso preservado' : '',
        'cloud_url' => $id >= 27 && $id <= 29 ? 'https://cdn.example.test/file.css' : '',
        'rewrite_enabled' => 1,
    ];
}

function current_user_can($capability) { return true; }
function get_option($name, $default = []) { return ['core_enabled' => 1, 'async_upload' => 1]; }
function sanitize_key($value) { return preg_replace('/[^a-z0-9_\-]/', '', strtolower($value)); }
function wp_unslash($value) { return $value; }
function absint($value) { return abs((int) $value); }
function esc_html($value) { return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); }
function esc_attr($value) { return esc_html($value); }
function esc_url($value) { return esc_html($value); }
function esc_js($value) { return addslashes($value); }
function selected($actual, $expected) { if ($actual === $expected) { echo 'selected="selected"'; } }
function checked($value) { if ($value) { echo 'checked="checked"'; } }
function disabled($value) { if ($value) { echo 'disabled="disabled"'; } }
function wp_nonce_field($action) { echo '<input type="hidden" name="nonce">'; }
function wp_create_nonce($action) { return 'nonce'; }
function wp_html_excerpt($text, $length) { return substr(strip_tags($text), 0, $length); }
function admin_url($path) { return 'https://example.test/wp-admin/' . $path; }
function add_query_arg($args, $url) { return $url . '?' . http_build_query($args); }
function wp_die($message) { throw new RuntimeException($message); }

function check($condition, $message)
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function render_admin($query)
{
    $_GET = $query;
    $_POST = [];
    ob_start();
    \Cantuaria_AMO_JS_Offload\Admin::instance()->page();
    return ob_get_clean();
}

require __DIR__ . '/../includes/class-admin.php';

if (($argv[1] ?? '') === '--render') {
    echo render_admin([]);
    return;
}

$first = render_admin(['asset_source' => 'plugin', 'asset_status' => 'ineligible']);
check(substr_count($first, 'cantuaria-force-upload" data-id=') === 20, 'First filtered page must contain 20 items.');
check(strpos($first, 'Página 1 de 2') !== false && strpos($first, '26 arquivos') !== false, 'Incorrect filtered page count.');
check(strpos($first, 'asset_source=plugin') !== false && strpos($first, 'asset_status=ineligible') !== false, 'Pagination dropped filters.');
preg_match('/data-warning="([^"]*)"/', $first, $warning);
check(isset($warning[1]) && mb_strlen(html_entity_decode($warning[1], ENT_QUOTES, 'UTF-8')) <= 300, 'Warning exceeds 300 characters.');
check(strpos($warning[1], 'Linha 2:') === 0, 'Warning lost its line reference.');

$second = render_admin(['asset_source' => 'plugin', 'asset_status' => 'ineligible', 'asset_paged' => '2']);
check(substr_count($second, 'cantuaria-force-upload" data-id=') === 6, 'Second filtered page must contain the remaining items.');
check(strpos($second, 'Página 2 de 2') !== false && strpos($second, 'Anterior') !== false, 'Previous page link is missing.');

$pending = render_admin(['asset_source' => 'core', 'asset_status' => 'pending']);
check(strpos($pending, '2 arquivos') !== false && strpos($pending, 'Pendente (enviando)') !== false, 'Pending filter must include uploads in progress.');
$sent = render_admin(['asset_source' => 'theme', 'asset_status' => 'sent']);
check(strpos($sent, '3 arquivos') !== false && strpos($sent, 'Aviso preservado') !== false, 'Sent filter or persistent warning is incorrect.');
check(substr_count($sent, 'role="switch"') === 3, 'Sent files need individual switches.');
echo "Admin table tests passed.\n";
