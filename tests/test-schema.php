<?php

$root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . uniqid('amo-schema-', true);
mkdir($root . '/wp-admin/includes', 0777, true);
file_put_contents($root . '/wp-admin/includes/upgrade.php', "<?php\n");
define('ABSPATH', $root . '/');
define('ARRAY_A', 'ARRAY_A');
$previous_error_log = ini_get('error_log');
ini_set('error_log', $root . '/expected-error.log');

class Schema_Test_DB
{
    public $prefix = 'wp_';
    public $last_error = '';
    public $columns = ['id', 'source_type', 'relative_path', 'file_hash'];
    public $indexes = ['hash_source' => ['source_type', 'file_hash']];
    public $settings_columns = [];
    public $settings_indexes = [];
    public $omit_settings = false;
    public $rows = [
        ['source_type' => 'core', 'relative_path' => 'js/example.js', 'file_hash' => 'old-hash', 'path_hash' => ''],
    ];

    public function get_charset_collate() { return 'DEFAULT CHARACTER SET utf8mb4'; }
    public function get_col($sql)
    {
        return strpos($sql, 'amo_js_asset_settings') !== false ? $this->settings_columns : $this->columns;
    }
    public function get_results($sql, $format)
    {
        $indexes = strpos($sql, 'amo_js_asset_settings') !== false ? $this->settings_indexes : $this->indexes;
        preg_match("/Key_name = '([^']+)'/", $sql, $match);
        $result = [];
        foreach ($indexes[$match[1]] ?? [] as $column) {
            $result[] = ['Column_name' => $column, 'Non_unique' => 0];
        }
        return $result;
    }
    public function get_var($sql)
    {
        if (strpos($sql, "Key_name = 'hash_source'") !== false) {
            return isset($this->indexes['hash_source']) ? 'wp_amo_js_assets' : null;
        }
        if (strpos($sql, 'COUNT(*)') !== false) {
            return (string) count(array_filter($this->rows, static function ($row) { return empty($row['path_hash']); }));
        }
        return null;
    }
    public function query($sql)
    {
        if (strpos($sql, 'UPDATE') === 0) {
            foreach ($this->rows as &$row) {
                if ($row['path_hash'] === '') {
                    $row['path_hash'] = hash('sha256', $row['source_type'] . ':' . $row['relative_path']);
                }
            }
            return 1;
        }
        if (strpos($sql, 'ALTER TABLE') === 0) {
            unset($this->indexes['hash_source']);
            return 1;
        }
        return false;
    }
}

$wpdb = new Schema_Test_DB();
$schema_version = null;
function add_filter($name, $callback) {}
function update_option($name, $value, $autoload = null) { global $schema_version; $schema_version = $value; return true; }
function dbDelta($sql)
{
    global $wpdb;
    if (strpos($sql, 'CREATE TABLE wp_amo_js_asset_settings') !== false) {
        if (!$wpdb->omit_settings) {
            $wpdb->settings_columns = ['path_hash', 'rewrite_enabled'];
            $wpdb->settings_indexes['PRIMARY'] = ['path_hash'];
        }
    } else {
        $wpdb->columns = array_merge($wpdb->columns, ['path_hash', 'warning_message']);
        $wpdb->indexes['asset_version'] = ['source_type', 'file_hash', 'path_hash'];
    }
}
function check($condition, $message)
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

try {
    require __DIR__ . '/../includes/class-plugin.php';
    $migration = new ReflectionMethod(\Cantuaria_AMO_JS_Offload\Plugin::instance(), 'install_schema');
    check($migration->invoke(\Cantuaria_AMO_JS_Offload\Plugin::instance()), 'Legacy schema migration failed.');
    check($schema_version === '2', 'Schema version was not saved.');
    check(!isset($wpdb->indexes['hash_source']) && isset($wpdb->indexes['asset_version']), 'Legacy unique index was not replaced.');
    check($wpdb->rows[0]['file_hash'] === 'old-hash' &&
        $wpdb->rows[0]['path_hash'] === hash('sha256', 'core:js/example.js'), 'Existing asset was not preserved.');
    check($migration->invoke(\Cantuaria_AMO_JS_Offload\Plugin::instance()), 'Schema migration is not repeatable.');

    $wpdb = new Schema_Test_DB();
    $wpdb->omit_settings = true;
    $schema_version = null;
    check(!$migration->invoke(\Cantuaria_AMO_JS_Offload\Plugin::instance()), 'Incomplete schema was accepted.');
    check($schema_version === null && isset($wpdb->indexes['hash_source']), 'Incomplete migration changed the version or removed the old index.');
    check(strpos(file_get_contents($root . '/expected-error.log'), 'Falha ao criar as configurações') !== false, 'Migration failure was not logged.');
    echo "Schema migration tests passed.\n";
} finally {
    ini_set('error_log', $previous_error_log);
    if (is_file($root . '/expected-error.log')) {
        unlink($root . '/expected-error.log');
    }
    unlink($root . '/wp-admin/includes/upgrade.php');
    rmdir($root . '/wp-admin/includes');
    rmdir($root . '/wp-admin');
    rmdir($root);
}
