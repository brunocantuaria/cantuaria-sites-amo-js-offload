<?php
namespace Cantuaria_AMO_JS_Offload;

if (!defined('ABSPATH')) {
    exit;
}

final class Plugin
{
    private const SCHEMA_VERSION = '2';
    private static ?self $instance = null;
    private bool $initialized = false;

    public static function instance(): self
    {
        return self::$instance ??= new self();
    }

    private function __construct()
    {
    }

    public function init(): void
    {
        if ($this->initialized) {
            return;
        }

        $this->initialized = true;

        if (!$this->dependency_available()) {
            add_action('admin_notices', [$this, 'dependency_notice']);
            return;
        }

        if (get_option('cantuaria_amo_js_schema_version') !== self::SCHEMA_VERSION && !$this->install_schema()) {
            add_action('admin_notices', [$this, 'schema_notice']);
            return;
        }

        require_once CANTUARIA_AMO_JS_DIR . 'includes/class-assets.php';
        require_once CANTUARIA_AMO_JS_DIR . 'includes/class-admin.php';

        Assets::instance()->init();
        Admin::instance()->init();
    }

    public static function activate_plugin(): void
    {
        self::instance()->activate();
    }

    public static function deactivate_plugin(): void
    {
        wp_clear_scheduled_hook('cantuaria_amo_js_process_queue');
    }

    public function activate(): void
    {
        if (!$this->install_schema()) {
            wp_die('Não foi possível atualizar a tabela do AMO JS Offload. Consulte o log de erros.');
        }

        if (get_option('cantuaria_amo_js_options', null) === null) {
            add_option('cantuaria_amo_js_options', [
                'core_enabled' => 1,
                'rewrite_query_string' => 0,
                'async_upload' => 1,
            ], '', false);
        }

        if (!wp_next_scheduled('cantuaria_amo_js_process_queue')) {
            wp_schedule_event(time() + 60, 'five_minutes', 'cantuaria_amo_js_process_queue');
        }
    }

    private function install_schema(): bool
    {
        global $wpdb;

        $table = $wpdb->prefix . 'amo_js_assets';
        $charset = $wpdb->get_charset_collate();

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $sql = "CREATE TABLE {$table} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            source_type varchar(20) NOT NULL DEFAULT 'core',
            source_path text NOT NULL,
            source_url text NOT NULL,
            handle varchar(191) NOT NULL DEFAULT '',
            filename varchar(255) NOT NULL DEFAULT '',
            relative_path text NOT NULL,
            path_hash char(64) NOT NULL DEFAULT '',
            file_hash char(64) NOT NULL,
            file_size bigint(20) unsigned NOT NULL DEFAULT 0,
            version_no bigint(20) unsigned NOT NULL DEFAULT 1,
            cloud_key text NOT NULL,
            cloud_url text NOT NULL,
            status varchar(20) NOT NULL DEFAULT 'pending',
            error_message text NULL,
            warning_message text NULL,
            first_seen_at datetime NOT NULL,
            last_seen_at datetime NOT NULL,
            uploaded_at datetime NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY asset_version (source_type(20), file_hash, path_hash),
            KEY source_path_hash (source_type(20), file_hash),
            KEY status (status),
            KEY handle (handle)
        ) {$charset};";

        dbDelta($sql);
        $settings_table = $wpdb->prefix . 'amo_js_asset_settings';
        dbDelta("CREATE TABLE {$settings_table} (
            path_hash char(64) NOT NULL,
            rewrite_enabled tinyint(1) NOT NULL DEFAULT 1,
            PRIMARY KEY  (path_hash)
        ) {$charset};");

        $columns = $wpdb->get_col("SHOW COLUMNS FROM {$table}");
        foreach (['path_hash', 'warning_message'] as $column) {
            if (!in_array($column, $columns, true)) {
                error_log('[Cantuaria AMO JS Offload] Falha ao atualizar a tabela: ' . $wpdb->last_error);
                return false;
            }
        }
        $settings_columns = $wpdb->get_col("SHOW COLUMNS FROM {$settings_table}");
        $primary = $wpdb->get_results("SHOW INDEX FROM {$settings_table} WHERE Key_name = 'PRIMARY'", ARRAY_A);
        if (!in_array('path_hash', $settings_columns, true) || !in_array('rewrite_enabled', $settings_columns, true) || !is_array($primary) ||
            count($primary) !== 1 || $primary[0]['Column_name'] !== 'path_hash') {
            error_log('[Cantuaria AMO JS Offload] Falha ao criar as configurações dos arquivos: ' . $wpdb->last_error);
            return false;
        }
        $index = $wpdb->get_results("SHOW INDEX FROM {$table} WHERE Key_name = 'asset_version'", ARRAY_A);
        if (!is_array($index) || count($index) !== 3 || array_column($index, 'Column_name') !== ['source_type', 'file_hash', 'path_hash'] ||
            (int) $index[0]['Non_unique'] !== 0) {
            error_log('[Cantuaria AMO JS Offload] Não foi possível criar o índice das versões: ' . $wpdb->last_error);
            return false;
        }
        $updated = $wpdb->query("UPDATE {$table} SET path_hash = SHA2(CONCAT(source_type, ':', relative_path), 256) WHERE path_hash = ''");
        $remaining = $wpdb->get_var("SELECT COUNT(*) FROM {$table} WHERE path_hash = '' OR path_hash IS NULL");
        if ($updated === false || $remaining === null || (int) $remaining !== 0) {
            error_log('[Cantuaria AMO JS Offload] Falha ao atualizar a identificação dos arquivos: ' . $wpdb->last_error);
            return false;
        }
        $old_index = $wpdb->get_var("SHOW INDEX FROM {$table} WHERE Key_name = 'hash_source'");
        if (($old_index === null && $wpdb->last_error !== '') ||
            ($old_index !== null && $wpdb->query("ALTER TABLE {$table} DROP INDEX hash_source") === false)) {
            error_log('[Cantuaria AMO JS Offload] Falha ao atualizar o índice dos arquivos: ' . $wpdb->last_error);
            return false;
        }
        update_option('cantuaria_amo_js_schema_version', self::SCHEMA_VERSION, false);
        return true;
    }

    public function dependency_available(): bool
    {
        return function_exists('advmo_get_cloud_provider_key')
            && class_exists('\Advanced_Media_Offloader\Factories\CloudProviderFactory');
    }

    public function dependency_notice(): void
    {
        if (!current_user_can('activate_plugins')) {
            return;
        }

        echo '<div class="notice notice-error"><p>';
        echo esc_html__('Cantuaria Sites - AMO Extension - JS Offload requer o Advanced Media Offloader ativo e atualizado.', 'cantuaria-amo-js-offload');
        echo '</p></div>';
    }

    public function schema_notice(): void
    {
        if (current_user_can('activate_plugins')) {
            echo '<div class="notice notice-error"><p>Não foi possível atualizar a tabela do AMO JS Offload. Consulte o log de erros.</p></div>';
        }
    }
}

add_filter('cron_schedules', static function (array $schedules): array {
    if (!isset($schedules['five_minutes'])) {
        $schedules['five_minutes'] = [
            'interval' => 300,
            'display'  => __('A cada 5 minutos', 'cantuaria-amo-js-offload'),
        ];
    }
    return $schedules;
});
