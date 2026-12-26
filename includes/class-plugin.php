<?php
namespace Cantuaria_AMO_JS_Offload;

if (!defined('ABSPATH')) {
    exit;
}

final class Plugin
{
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
            file_hash char(64) NOT NULL,
            file_size bigint(20) unsigned NOT NULL DEFAULT 0,
            version_no bigint(20) unsigned NOT NULL DEFAULT 1,
            cloud_key text NOT NULL,
            cloud_url text NOT NULL,
            status varchar(20) NOT NULL DEFAULT 'pending',
            error_message text NULL,
            first_seen_at datetime NOT NULL,
            last_seen_at datetime NOT NULL,
            uploaded_at datetime NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY hash_source (source_type(20), file_hash),
            KEY source_path_hash (source_type(20), file_hash),
            KEY status (status),
            KEY handle (handle)
        ) {$charset};";

        dbDelta($sql);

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
