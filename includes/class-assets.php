<?php
namespace Cantuaria_AMO_JS_Offload;

if (!defined('ABSPATH')) {
    exit;
}

final class Assets
{
    private static ?self $instance = null;
    private string $table;

    public static function instance(): self
    {
        return self::$instance ??= new self();
    }

    private function __construct()
    {
        global $wpdb;
        $this->table = $wpdb->prefix . 'amo_js_assets';
    }

    public function init(): void
    {
        add_filter('script_loader_src', [$this, 'rewrite_script_src'], 9999, 2);
        add_action('wp_enqueue_scripts', [$this, 'inspect_enqueued_scripts'], 9999);
        add_action('admin_enqueue_scripts', [$this, 'inspect_admin_scripts'], 9999);
        add_action('cantuaria_amo_js_process_queue', [$this, 'process_queue']);
        add_action('wp_ajax_cantuaria_amo_js_scan', [$this, 'ajax_scan']);
        add_action('wp_ajax_cantuaria_amo_js_upload', [$this, 'ajax_upload']);
        add_action('wp_ajax_cantuaria_amo_js_delete_version', [$this, 'ajax_delete_version']);
    }

    public function inspect_enqueued_scripts(): void
    {
        $this->inspect_current_scripts();
    }

    public function inspect_admin_scripts(): void
    {
        $this->inspect_current_scripts();
    }

    private function inspect_current_scripts(): void
    {
        if (!$this->enabled()) {
            return;
        }

        global $wp_scripts;

        if (!$wp_scripts instanceof \WP_Scripts) {
            return;
        }

        foreach ((array) $wp_scripts->queue as $handle) {
            if (isset($wp_scripts->registered[$handle])) {
                $this->register_from_dependency($wp_scripts->registered[$handle], $handle);
            }
        }

        foreach ((array) $wp_scripts->to_do as $handle) {
            if (isset($wp_scripts->registered[$handle])) {
                $this->register_from_dependency($wp_scripts->registered[$handle], $handle);
            }
        }
    }

    private function register_from_dependency(object $dependency, string $handle): ?int
    {
        $src = isset($dependency->src) ? (string) $dependency->src : '';
        if ($src === '') {
            return null;
        }

        $path = $this->resolve_core_path($src);
        if (!$path || !is_file($path) || strtolower(pathinfo($path, PATHINFO_EXTENSION)) !== 'js') {
            return null;
        }

        $hash = hash_file('sha256', $path);
        if (!$hash) {
            return null;
        }

        global $wpdb;
        $now = current_time('mysql', true);
        $relative = ltrim(str_replace(wp_normalize_path(ABSPATH . WPINC . '/'), '', wp_normalize_path($path)), '/');
        $filename = wp_basename($path);

        $existing = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT * FROM {$this->table} WHERE source_type = 'core' AND file_hash = %s LIMIT 1",
                $hash
            )
        );

        if ($existing) {
            $wpdb->update(
                $this->table,
                [
                    'last_seen_at' => $now,
                    'handle'       => $handle,
                    'source_path'  => $path,
                    'source_url'   => $src,
                ],
                ['id' => (int) $existing->id],
                ['%s', '%s', '%s', '%s'],
                ['%d']
            );
            return (int) $existing->id;
        }

        $latest = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT MAX(version_no) FROM {$this->table} WHERE source_type = 'core' AND relative_path = %s",
                $relative
            )
        );
        $version = max(1, ((int) $latest) + 1);

        $slug = $this->asset_slug($relative);
        $cloud_key = 'assets/wordpress/js/' . $slug . '/v' . $version . '/' . $filename;

        $wpdb->insert(
            $this->table,
            [
                'source_type'   => 'core',
                'source_path'   => $path,
                'source_url'    => $src,
                'handle'        => $handle,
                'filename'      => $filename,
                'relative_path' => $relative,
                'file_hash'     => $hash,
                'file_size'     => (int) filesize($path),
                'version_no'    => $version,
                'cloud_key'     => $cloud_key,
                'cloud_url'     => '',
                'status'        => 'pending',
                'first_seen_at' => $now,
                'last_seen_at'  => $now,
            ],
            ['%s','%s','%s','%s','%s','%s','%s','%d','%d','%s','%s','%s','%s','%s']
        );

        $id = (int) $wpdb->insert_id;

        // First request keeps serving local. Upload happens through the queue.
        if (!$this->async_upload()) {
            $this->upload_asset($id);
        } elseif (!wp_next_scheduled('cantuaria_amo_js_process_queue')) {
            wp_schedule_single_event(time() + 5, 'cantuaria_amo_js_process_queue');
        }

        return $id ?: null;
    }

    public function rewrite_script_src(string $src, string $handle): string
    {
        if (!$this->can_rewrite() || $this->is_external_url($src)) {
            return $src;
        }

        $path = $this->resolve_core_path($src);
        if (!$path || !is_file($path) || strtolower(pathinfo($path, PATHINFO_EXTENSION)) !== 'js') {
            return $src;
        }

        $hash = hash_file('sha256', $path);
        if (!$hash) {
            return $src;
        }

        global $wpdb;

        $asset = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT * FROM {$this->table} WHERE source_type = 'core' AND file_hash = %s AND status = 'active' LIMIT 1",
                $hash
            )
        );

        if (!$asset || empty($asset->cloud_url)) {
            $this->register_from_dependency((object) ['src' => $src], $handle);
            return $src;
        }

        return $asset->cloud_url;
    }

    private function resolve_core_path(string $src): ?string
    {
        $url = preg_split('/[?#]/', $src, 2)[0];
        if (!$url) {
            return null;
        }

        $home = home_url('/');
        $site = site_url('/');
        $wp_content = content_url('/');
        $wp_includes = includes_url();

        $relative = null;

        foreach ([$wp_includes, $home, $site, $wp_content] as $base) {
            $base = trailingslashit($base);
            if (str_starts_with($url, $base)) {
                $relative = ltrim(substr($url, strlen($base)), '/');
                if ($base === trailingslashit($wp_includes)) {
                    $candidate = ABSPATH . WPINC . '/' . $relative;
                    return $this->safe_core_path($candidate);
                }
            }
        }

        // Handle absolute URLs with the same host, including alternate site URLs.
        $parts = wp_parse_url($url);
        $home_parts = wp_parse_url(home_url('/'));
        if (!empty($parts['host']) && !empty($home_parts['host']) && strtolower($parts['host']) === strtolower($home_parts['host'])) {
            $path = isset($parts['path']) ? wp_normalize_path($parts['path']) : '';
            $needle = '/' . WPINC . '/';
            $pos = strpos($path, $needle);
            if ($pos !== false) {
                $candidate = ABSPATH . WPINC . '/' . ltrim(substr($path, $pos + strlen($needle)), '/');
                return $this->safe_core_path($candidate);
            }
        }

        return null;
    }

    private function safe_core_path(string $path): ?string
    {
        $real = realpath($path);
        $root = realpath(ABSPATH . WPINC);

        if (!$real || !$root) {
            return null;
        }

        $real = wp_normalize_path($real);
        $root = trailingslashit(wp_normalize_path($root));

        return str_starts_with($real, $root) ? $real : null;
    }

    private function asset_slug(string $relative): string
    {
        $relative = preg_replace('/\.js$/i', '', $relative);
        $relative = trim(strtolower($relative), '/');
        $relative = preg_replace('/[^a-z0-9\/_-]+/i', '-', $relative);
        $relative = trim($relative, '/');
        return str_replace('/', '__', $relative);
    }

    private function enabled(): bool
    {
        $options = get_option('cantuaria_amo_js_options', []);
        return !empty($options['core_enabled']);
    }

    private function frontend_only(): bool
    {
        $options = get_option('cantuaria_amo_js_options', []);
        return !empty($options['frontend_only']);
    }

    private function can_rewrite(): bool
    {
        if (!$this->enabled()) {
            return false;
        }

        if ($this->frontend_only() && is_admin()) {
            return false;
        }

        return true;
    }

    private function async_upload(): bool
    {
        $options = get_option('cantuaria_amo_js_options', []);
        return !empty($options['async_upload']);
    }

    public function process_queue(): void
    {
        global $wpdb;

        $ids = $wpdb->get_col(
            "SELECT id FROM {$this->table} WHERE status = 'pending' ORDER BY id ASC LIMIT 10"
        );

        foreach ($ids as $id) {
            $this->upload_asset((int) $id);
        }
    }

    public function upload_asset(int $id): bool
    {
        global $wpdb;

        $asset = $wpdb->get_row(
            $wpdb->prepare("SELECT * FROM {$this->table} WHERE id = %d LIMIT 1", $id)
        );

        if (!$asset || $asset->status === 'active') {
            return $asset && $asset->status === 'active';
        }

        if (!is_file($asset->source_path)) {
            $wpdb->update(
                $this->table,
                ['status' => 'failed', 'error_message' => 'Arquivo local não encontrado.'],
                ['id' => $id],
                ['%s', '%s'],
                ['%d']
            );
            return false;
        }

        $wpdb->update(
            $this->table,
            ['status' => 'uploading', 'error_message' => ''],
            ['id' => $id],
            ['%s', '%s'],
            ['%d']
        );

        try {
            $provider_key = function_exists('advmo_get_cloud_provider_key')
                ? advmo_get_cloud_provider_key()
                : '';

            if (!$provider_key) {
                throw new \RuntimeException('Nenhum provider do Advanced Media Offloader está configurado.');
            }

            $provider = \Advanced_Media_Offloader\Factories\CloudProviderFactory::create($provider_key);

            if (!is_object($provider) || !method_exists($provider, 'uploadFile')) {
                throw new \RuntimeException('O provider do Advanced Media Offloader não suporta uploadFile().');
            }

            $result = $provider->uploadFile($asset->source_path, $asset->cloud_key);

            if (!$result) {
                throw new \RuntimeException('O provider retornou falha no upload.');
            }

            $domain = method_exists($provider, 'getDomain') ? (string) $provider->getDomain() : '';
            $cloud_url = $domain ? trailingslashit($domain) . ltrim($asset->cloud_key, '/') : (string) $result;
            $cloud_url = esc_url_raw($cloud_url);

            $cors = $this->verify_cors_header($cloud_url);

            if (!$cors['valid']) {
                $wpdb->update(
                    $this->table,
                    [
                        'status'        => 'failed',
                        'cloud_url'     => $cloud_url,
                        'error_message' => 'Upload concluído, mas o CDN não retornou um Access-Control-Allow-Origin válido. Retornado: ' . ($cors['header'] ?: 'ausente'),
                    ],
                    ['id' => $id],
                    ['%s', '%s', '%s'],
                    ['%d']
                );

                if (defined('WP_DEBUG_LOG') && WP_DEBUG_LOG) {
                    error_log('[Cantuaria AMO JS Offload] CORS inválido para ' . $cloud_url . ': ' . ($cors['header'] ?: 'ausente'));
                }

                return false;
            }

            $wpdb->update(
                $this->table,
                [
                    'status'        => 'active',
                    'cloud_url'     => $cloud_url,
                    'uploaded_at'  => current_time('mysql', true),
                    'error_message' => '',
                ],
                ['id' => $id],
                ['%s', '%s', '%s', '%s'],
                ['%d']
            );

            return true;
        } catch (\Throwable $e) {
            $wpdb->update(
                $this->table,
                [
                    'status'        => 'failed',
                    'error_message' => mb_substr($e->getMessage(), 0, 2000),
                ],
                ['id' => $id],
                ['%s', '%s'],
                ['%d']
            );

            if (defined('WP_DEBUG_LOG') && WP_DEBUG_LOG) {
                error_log('[Cantuaria AMO JS Offload] ' . $e->getMessage());
            }

            return false;
        }
    }

    private function is_external_url(string $src): bool
    {
        $src_no_query = preg_split('/[?#]/', $src, 2)[0];
        if (!$src_no_query) {
            return true;
        }

        $parts = wp_parse_url($src_no_query);
        if (empty($parts['host'])) {
            return false;
        }

        $site_host = wp_parse_url(home_url('/'));
        return empty($site_host['host']) || strtolower($parts['host']) !== strtolower($site_host['host']);
    }

    /**
     * Verify that the uploaded CDN object exposes an appropriate CORS header.
     *
     * Accepted values:
     * - *
     * - The site's origin (recommended)
     *
     * A missing or unrelated Access-Control-Allow-Origin causes the asset to
     * remain failed/local instead of being activated on the CDN.
     */
    private function verify_cors_header(string $url): array
    {
        $response = wp_remote_head(
            $url,
            [
                'timeout'     => 10,
                'redirection' => 3,
                'sslverify'   => true,
            ]
        );

        if (is_wp_error($response)) {
            return [
                'valid'  => false,
                'header' => '',
                'error'  => $response->get_error_message(),
            ];
        }

        $header = wp_remote_retrieve_header($response, 'access-control-allow-origin');
        $header = is_string($header) ? trim($header) : '';

        $origin = untrailingslashit(home_url());
        $valid = $header === '*' || $header === $origin;

        return [
            'valid'  => $valid,
            'header' => $header,
            'error'  => '',
        ];
    }

    public function ajax_scan(): void
    {
        check_ajax_referer('cantuaria_amo_js_admin', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Permissão negada.'], 403);
        }

        $this->inspect_current_scripts();
        $this->process_queue();

        wp_send_json_success(['message' => 'Scripts utilizados nesta requisição foram processados.']);
    }

    public function ajax_upload(): void
    {
        check_ajax_referer('cantuaria_amo_js_admin', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Permissão negada.'], 403);
        }

        $id = isset($_POST['id']) ? absint($_POST['id']) : 0;
        wp_send_json_success(['uploaded' => $this->upload_asset($id)]);
    }

    public function ajax_delete_version(): void
    {
        check_ajax_referer('cantuaria_amo_js_admin', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Permissão negada.'], 403);
        }

        global $wpdb;
        $id = isset($_POST['id']) ? absint($_POST['id']) : 0;

        $asset = $wpdb->get_row(
            $wpdb->prepare("SELECT * FROM {$this->table} WHERE id = %d LIMIT 1", $id)
        );

        if (!$asset) {
            wp_send_json_error(['message' => 'Versão não encontrada.'], 404);
        }

        if ($asset->status === 'active') {
            wp_send_json_error(['message' => 'A versão ativa não pode ser excluída.'], 400);
        }

        // A V1 mantém o arquivo físico no bucket. A exclusão remota será
        // adicionada quando o AMO expuser uma API pública de delete por key.
        $wpdb->delete($this->table, ['id' => $id], ['%d']);

        wp_send_json_success(['message' => 'Registro removido. O objeto remoto não foi apagado.']);
    }
}
