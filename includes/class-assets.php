<?php
namespace Cantuaria_AMO_JS_Offload;

if (!defined('ABSPATH')) {
    exit;
}

final class Assets
{
    private static ?self $instance = null;
    private string $table;
    private string $settings_table;

    public static function instance(): self
    {
        return self::$instance ??= new self();
    }

    private function __construct()
    {
        global $wpdb;
        $this->table = $wpdb->prefix . 'amo_js_assets';
        $this->settings_table = $wpdb->prefix . 'amo_js_asset_settings';
    }

    public function init(): void
    {
        add_filter('script_loader_src', [$this, 'rewrite_script_src'], 9999, 2);
        add_filter('style_loader_src', [$this, 'rewrite_style_src'], 9999, 2);
        add_action('wp_enqueue_scripts', [$this, 'inspect_enqueued_scripts'], 9999);
        add_action('admin_enqueue_scripts', [$this, 'inspect_admin_scripts'], 9999);
        add_action('cantuaria_amo_js_process_queue', [$this, 'process_queue']);
        add_action('wp_ajax_cantuaria_amo_js_scan', [$this, 'ajax_scan']);
        add_action('wp_ajax_cantuaria_amo_js_upload', [$this, 'ajax_upload']);
        add_action('wp_ajax_cantuaria_amo_js_toggle', [$this, 'ajax_toggle']);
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

        global $wp_scripts, $wp_styles;

        foreach (['js' => $wp_scripts, 'css' => $wp_styles] as $extension => $dependencies) {
            if (!$dependencies instanceof \WP_Dependencies) {
                continue;
            }

            foreach (array_unique(array_merge((array) $dependencies->queue, (array) $dependencies->to_do)) as $handle) {
                if (isset($dependencies->registered[$handle])) {
                    $this->register_from_dependency($dependencies->registered[$handle], $handle, $extension);
                }
            }
        }
    }

    private function register_from_dependency(object $dependency, string $handle, string $extension): ?int
    {
        $src = isset($dependency->src) ? (string) $dependency->src : '';
        if ($src === '') {
            return null;
        }

        $source = $this->resolve_asset($src, $extension);
        if (!$source) {
            return null;
        }

        [$path, $source_type, $relative] = $source;
        $path_hash = $this->path_hash($source_type, $relative);
        $hash = hash_file('sha256', $path);
        if (!$hash) {
            return null;
        }

        global $wpdb;
        $now = current_time('mysql', true);
        $filename = wp_basename($path);

        $existing = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT * FROM {$this->table} WHERE source_type = %s AND file_hash = %s AND path_hash = %s LIMIT 1",
                $source_type,
                $hash,
                $path_hash
            )
        );
        if ($wpdb->last_error !== '') {
            error_log('[Cantuaria AMO JS Offload] Falha ao consultar arquivo: ' . $wpdb->last_error);
            return null;
        }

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
                "SELECT MAX(version_no) FROM {$this->table} WHERE path_hash = %s",
                $path_hash
            )
        );
        if ($wpdb->last_error !== '') {
            error_log('[Cantuaria AMO JS Offload] Falha ao consultar versões: ' . $wpdb->last_error);
            return null;
        }
        $version = max(1, ((int) $latest) + 1);

        $slug = $this->asset_slug($relative);
        if ($source_type !== 'core') {
            $slug .= '-' . substr(hash('sha256', $relative), 0, 12);
        }
        $directory = str_starts_with($source_type, 'core') ? 'wordpress' : (str_starts_with($source_type, 'plugin') ? 'plugins' : 'themes');
        $cloud_key = 'assets/' . $directory . '/' . $extension . '/' . $slug . '/v' . $version . '/' . $filename;

        $inserted = $wpdb->insert(
            $this->table,
            [
                'source_type'   => $source_type,
                'source_path'   => $path,
                'source_url'    => $src,
                'handle'        => $handle,
                'filename'      => $filename,
                'relative_path' => $relative,
                'path_hash'     => $path_hash,
                'file_hash'     => $hash,
                'file_size'     => (int) filesize($path),
                'version_no'    => $version,
                'cloud_key'     => $cloud_key,
                'cloud_url'     => '',
                'status'        => 'pending',
                'first_seen_at' => $now,
                'last_seen_at'  => $now,
            ],
            ['%s','%s','%s','%s','%s','%s','%s','%s','%d','%d','%s','%s','%s','%s','%s']
        );

        if ($inserted === false) {
            error_log('[Cantuaria AMO JS Offload] Falha ao registrar arquivo: ' . $wpdb->last_error);
            return null;
        }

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
        return $this->rewrite_asset_src($src, $handle, 'js');
    }

    public function rewrite_style_src(string $src, string $handle): string
    {
        return $this->rewrite_asset_src($src, $handle, 'css');
    }

    private function rewrite_asset_src(string $src, string $handle, string $extension): string
    {
        if (!$this->enabled()) {
            return $src;
        }

        $source = $this->resolve_asset($src, $extension);
        if (!$source) {
            return $src;
        }

        [$path, $source_type, $relative] = $source;
        $hash = hash_file('sha256', $path);
        if (!$hash) {
            return $src;
        }

        global $wpdb;

        $asset = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT a.*, COALESCE(s.rewrite_enabled, 1) AS rewrite_enabled FROM {$this->table} a
                 LEFT JOIN {$this->settings_table} s ON s.path_hash = a.path_hash
                 WHERE a.source_type = %s AND a.file_hash = %s AND a.path_hash = %s AND a.status = 'active' LIMIT 1",
                $source_type,
                $hash,
                $this->path_hash($source_type, $relative)
            )
        );
        if ($wpdb->last_error !== '') {
            error_log('[Cantuaria AMO JS Offload] Falha ao consultar substituição: ' . $wpdb->last_error);
            return $src;
        }

        if (!$asset || empty($asset->cloud_url)) {
            $this->register_from_dependency((object) ['src' => $src], $handle, $extension);
            return $src;
        }

        return $this->can_rewrite() && !empty($asset->rewrite_enabled) ? $asset->cloud_url : $src;
    }

    private function path_hash(string $source_type, string $relative): string
    {
        return hash('sha256', $source_type . ':' . $relative);
    }

    private function set_rewrite(string $path_hash, bool $enabled): bool
    {
        global $wpdb;
        return $wpdb->query($wpdb->prepare(
            "INSERT INTO {$this->settings_table} (path_hash, rewrite_enabled) VALUES (%s, %d)
             ON DUPLICATE KEY UPDATE rewrite_enabled = VALUES(rewrite_enabled)",
            $path_hash,
            $enabled ? 1 : 0
        )) !== false;
    }

    private function resolve_asset(string $src, string $extension): ?array
    {
        $url = preg_split('/[?#]/', $src, 2)[0] ?? '';
        if ($url === '') {
            return null;
        }

        if (str_starts_with($url, '/') && !str_starts_with($url, '//')) {
            global $wp_scripts, $wp_styles;
            $dependencies = $extension === 'css' ? $wp_styles : $wp_scripts;
            $base_url = $dependencies instanceof \WP_Dependencies && !empty($dependencies->base_url)
                ? $dependencies->base_url
                : site_url();
            $url = untrailingslashit($base_url) . $url;
        }

        $parts = wp_parse_url($url);
        if (!$parts || empty($parts['host']) || isset($parts['user']) || isset($parts['pass']) ||
            (isset($parts['scheme']) && !in_array(strtolower($parts['scheme']), ['http', 'https'], true))) {
            return null;
        }

        $local = false;
        foreach ([home_url('/'), site_url('/')] as $local_url) {
            $local_parts = wp_parse_url($local_url);
            if (!empty($local_parts['host']) && strtolower($parts['host']) === strtolower($local_parts['host']) &&
                ($parts['port'] ?? null) === ($local_parts['port'] ?? null)) {
                $local = true;
                break;
            }
        }
        if (!$local) {
            return null;
        }

        $roots = [
            'core' => [includes_url(), ABSPATH . WPINC],
            'plugin' => [content_url('/plugins/'), WP_CONTENT_DIR . '/plugins'],
            'theme' => [content_url('/themes/'), WP_CONTENT_DIR . '/themes'],
        ];
        $url_path = rawurldecode($parts['path'] ?? '');
        if (str_contains($url_path, "\0")) {
            return null;
        }

        foreach ($roots as $type => [$root_url, $root_path]) {
            $root_parts = wp_parse_url($root_url);
            if (empty($root_parts['host']) || strtolower($root_parts['host']) !== strtolower($parts['host']) ||
                ($root_parts['port'] ?? null) !== ($parts['port'] ?? null)) {
                continue;
            }
            $url_prefix = trailingslashit(rawurldecode($root_parts['path'] ?? '/'));
            if (!str_starts_with($url_path, $url_prefix)) {
                continue;
            }
            $root = realpath($root_path);
            $parent = realpath(dirname($root_path));
            $path = realpath($root_path . '/' . substr($url_path, strlen($url_prefix)));
            if (!$root || !$parent || !$path || !is_file($path)) {
                return null;
            }
            $expected_root = trailingslashit(wp_normalize_path($parent)) . basename($root_path);
            $actual_root = wp_normalize_path($root);
            if (DIRECTORY_SEPARATOR === '\\' ? strcasecmp($actual_root, $expected_root) !== 0 : $actual_root !== $expected_root) {
                return null;
            }
            $root = trailingslashit(wp_normalize_path($root));
            $path = wp_normalize_path($path);
            if (!str_starts_with($path, $root) || strtolower(pathinfo($path, PATHINFO_EXTENSION)) !== $extension) {
                return null;
            }
            return [$path, $type . ($extension === 'css' ? '_css' : ''), substr($path, strlen($root))];
        }

        return null;
    }

    private function asset_slug(string $relative): string
    {
        $relative = preg_replace('/\.(js|css)$/i', '', $relative);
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

    public function upload_asset(int $id, bool $force = false): bool
    {
        global $wpdb;

        $asset = $wpdb->get_row(
            $wpdb->prepare("SELECT * FROM {$this->table} WHERE id = %d LIMIT 1", $id)
        );

        if (!$asset || $asset->status === 'active') {
            return $asset && $asset->status === 'active';
        }

        if ($force && $asset->status !== 'failed') {
            return false;
        }
        $previous_error = $this->asset_warning($asset);
        $previous_warning = $asset->warning_message ?? '';
        if ($force && $previous_warning === '') {
            $previous_warning = $previous_error ?: 'Envio forçado pelo administrador.';
            if ($wpdb->update($this->table, ['warning_message' => $previous_warning], ['id' => $id], ['%s'], ['%d']) === false) {
                error_log('[Cantuaria AMO JS Offload] Não foi possível preservar o aviso: ' . $wpdb->last_error);
                return false;
            }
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

        $uploading = $wpdb->update(
            $this->table,
            ['status' => 'uploading', 'error_message' => ''],
            ['id' => $id],
            ['%s', '%s'],
            ['%d']
        );
        if ($uploading === false) {
            error_log('[Cantuaria AMO JS Offload] Não foi possível iniciar o envio: ' . $wpdb->last_error);
            return false;
        }

        try {
            $extension = str_ends_with($asset->source_type, '_css') ? 'css' : 'js';
            $source = $this->resolve_asset($asset->source_url, $extension);
            if (!$source || $source[0] !== wp_normalize_path($asset->source_path) || $source[1] !== $asset->source_type) {
                throw new \RuntimeException('Arquivo fora dos diretórios locais permitidos ou URL de origem inválida.');
            }
            if (hash_file('sha256', $source[0]) !== $asset->file_hash) {
                throw new \RuntimeException('O arquivo local foi alterado desde a detecção; aguarde uma nova detecção.');
            }
            if ($extension === 'css' && !$force) {
                $this->validate_css_for_offload($source[0]);
            }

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

            if ($force && !$this->set_rewrite($asset->path_hash, false)) {
                throw new \RuntimeException('Não foi possível desativar a substituição do arquivo após o envio forçado.');
            }

            $updated = $wpdb->update(
                $this->table,
                [
                    'status'        => 'active',
                    'cloud_url'     => $cloud_url,
                    'uploaded_at'  => current_time('mysql', true),
                    'error_message' => '',
                    'warning_message' => $previous_warning,
                ],
                ['id' => $id],
                ['%s', '%s', '%s', '%s', '%s'],
                ['%d']
            );

            if ($updated === false) {
                throw new \RuntimeException('Não foi possível registrar a conclusão do envio.');
            }
            return true;
        } catch (\Throwable $e) {
            $wpdb->update(
                $this->table,
                [
                    'status'        => 'failed',
                    'error_message' => function_exists('mb_substr') ? mb_substr($e->getMessage(), 0, 2000) : substr($e->getMessage(), 0, 2000),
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

    private function validate_css_for_offload(string $path): void
    {
        $css = file_get_contents($path);
        if ($css === false) {
            throw new \RuntimeException('Não foi possível ler o arquivo CSS.');
        }

        $offset = null;
        if (preg_match('~\\\\|@import\b|(?:image-set|image|src)\s*\(~i', $css, $unsafe, PREG_OFFSET_CAPTURE)) {
            $offset = $unsafe[0][1];
        }

        preg_match_all('/\burl\s*\(/i', $css, $starts, PREG_OFFSET_CAPTURE);
        foreach ($starts[0] as $start) {
            $position = $start[1];
            $matched = preg_match(
                '~\Gurl\s*\(\s*(?:"([^"\r\n]*)"|\'([^\'\r\n]*)\'|([^"\'()\s]*))\s*\)~i',
                $css,
                $match,
                PREG_UNMATCHED_AS_NULL,
                $position
            );
            $url = $match[1] ?? $match[2] ?? $match[3] ?? '';
            if (!$matched || !preg_match('~^(?:https?://|//|data:)~i', $url)) {
                $offset = $offset === null ? $position : min($offset, $position);
                break;
            }
        }

        if ($offset !== null) {
            $line = substr_count(substr($css, 0, $offset), "\n") + 1;
            $snippet = strtok(substr($css, $offset), "\r\n");
            $snippet = $snippet === false ? '' : $snippet;
            $snippet = function_exists('mb_substr') ? mb_substr($snippet, 0, 160) : substr($snippet, 0, 160);
            throw new \RuntimeException('CSS mantido local: referência potencialmente relativa ou sintaxe não verificável. Linha ' . $line . ': ' . $snippet);
        }
    }

    public function asset_warning(object $asset): string
    {
        $warning = !empty($asset->error_message) ? $asset->error_message : ($asset->warning_message ?? '');
        if ($asset->status !== 'failed' || $warning !== 'CSS mantido local: contém referências potencialmente relativas ou sintaxe que impede sua verificação.' ||
            !str_ends_with($asset->source_type, '_css')) {
            return $warning;
        }

        $source = $this->resolve_asset($asset->source_url, 'css');
        if (!$source || $source[0] !== wp_normalize_path($asset->source_path) || $source[1] !== $asset->source_type ||
            hash_file('sha256', $source[0]) !== $asset->file_hash) {
            return $warning;
        }
        try {
            $this->validate_css_for_offload($source[0]);
        } catch (\RuntimeException $error) {
            return $error->getMessage();
        }
        return $warning;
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
        $force = isset($_POST['force']) && $_POST['force'] === '1';
        if (!$this->upload_asset($id, $force)) {
            global $wpdb;
            $asset = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->table} WHERE id = %d LIMIT 1", $id));
            wp_send_json_error(['message' => $asset->error_message ?? 'Não foi possível enviar o arquivo.'], 400);
        }
        wp_send_json_success(['uploaded' => true]);
    }

    public function ajax_toggle(): void
    {
        check_ajax_referer('cantuaria_amo_js_admin', 'nonce');
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Permissão negada.'], 403);
        }

        $id = isset($_POST['id']) ? absint($_POST['id']) : 0;
        $value = $_POST['enabled'] ?? null;
        if ($value !== '0' && $value !== '1') {
            wp_send_json_error(['message' => 'Valor de substituição inválido.'], 400);
        }

        global $wpdb;
        $asset = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->table} WHERE id = %d LIMIT 1", $id));
        if (!$asset || $asset->status !== 'active') {
            wp_send_json_error(['message' => 'Somente arquivos enviados podem ser alterados.'], 400);
        }
        if (!$this->set_rewrite($asset->path_hash, $value === '1')) {
            wp_send_json_error(['message' => 'Não foi possível atualizar a substituição.'], 500);
        }
        wp_send_json_success(['enabled' => $value === '1']);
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
