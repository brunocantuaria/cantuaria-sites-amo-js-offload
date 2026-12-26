<?php
namespace Cantuaria_AMO_JS_Offload;

if (!defined('ABSPATH')) {
    exit;
}

final class Admin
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
        add_action('admin_menu', [$this, 'menu']);
    }

    public function menu(): void
    {
        add_submenu_page(
            'cantuaria-sites',
            'AMO JS Offload',
            'AMO JS Offload',
            'manage_options',
            'cantuaria-amo-js-offload',
            [$this, 'page']
        );
    }

    public function page(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }

        if (isset($_POST['cantuaria_amo_js_save'])) {
            check_admin_referer('cantuaria_amo_js_settings');

            $options = [
                'core_enabled'  => !empty($_POST['core_enabled']) ? 1 : 0,
                'async_upload'  => !empty($_POST['async_upload']) ? 1 : 0,
                'frontend_only' => !empty($_POST['frontend_only']) ? 1 : 0,
            ];

            update_option('cantuaria_amo_js_options', $options, false);

            echo '<div class="notice notice-success is-dismissible"><p>Configurações salvas.</p></div>';
        }

        $options = get_option('cantuaria_amo_js_options', [
            'core_enabled' => 1,
            'async_upload' => 1,
        ]);

        global $wpdb;

        $stats = $wpdb->get_results(
            "SELECT status, COUNT(*) total FROM {$this->table} GROUP BY status",
            OBJECT_K
        );
        if ($wpdb->last_error !== '') {
            error_log('[Cantuaria AMO JS Offload] Falha ao consultar status: ' . $wpdb->last_error);
            wp_die('Não foi possível consultar os arquivos. Consulte o log de erros.');
        }

        $sources = ['core' => ['core', 'core_css'], 'plugin' => ['plugin', 'plugin_css'], 'theme' => ['theme', 'theme_css']];
        $statuses = ['sent' => ['active'], 'pending' => ['pending', 'uploading'], 'ineligible' => ['failed']];
        $source = isset($_GET['asset_source']) && is_string($_GET['asset_source']) ? sanitize_key(wp_unslash($_GET['asset_source'])) : '';
        $status = isset($_GET['asset_status']) && is_string($_GET['asset_status']) ? sanitize_key(wp_unslash($_GET['asset_status'])) : '';
        $source = isset($sources[$source]) ? $source : '';
        $status = isset($statuses[$status]) ? $status : '';
        $where = [];
        $params = [];
        foreach (['source_type' => $sources[$source] ?? [], 'status' => $statuses[$status] ?? []] as $column => $values) {
            if ($values) {
                $where[] = 'a.' . $column . ' IN (' . implode(', ', array_fill(0, count($values), '%s')) . ')';
                $params = array_merge($params, $values);
            }
        }
        $condition = $where ? ' WHERE ' . implode(' AND ', $where) : '';
        $count_sql = "SELECT COUNT(*) FROM {$this->table} a{$condition}";
        $total = $wpdb->get_var($params ? $wpdb->prepare($count_sql, ...$params) : $count_sql);
        if ($total === null) {
            error_log('[Cantuaria AMO JS Offload] Falha ao consultar arquivos: ' . $wpdb->last_error);
            wp_die('Não foi possível consultar os arquivos. Consulte o log de erros.');
        }
        $per_page = 20;
        $pages = max(1, (int) ceil((int) $total / $per_page));
        $page_number = isset($_GET['asset_paged']) && is_scalar($_GET['asset_paged']) ? absint($_GET['asset_paged']) : 1;
        $page_number = min($pages, max(1, $page_number));
        $assets = $wpdb->get_results($wpdb->prepare(
            "SELECT a.*, COALESCE(s.rewrite_enabled, 1) AS rewrite_enabled FROM {$this->table} a
             LEFT JOIN {$this->settings_table} s ON s.path_hash = a.path_hash
             {$condition} ORDER BY a.id DESC LIMIT %d OFFSET %d",
            ...array_merge($params, [$per_page, ($page_number - 1) * $per_page])
        ));
        if ($assets === null || $wpdb->last_error !== '') {
            error_log('[Cantuaria AMO JS Offload] Falha ao consultar arquivos: ' . $wpdb->last_error);
            wp_die('Não foi possível consultar os arquivos. Consulte o log de erros.');
        }
        ?>
        <div class="wrap">
            <h1>Cantuaria Sites - AMO Extension - JS Offload</h1>

            <p>
                Hospeda arquivos JavaScript e CSS locais do WordPress Core, de plugins e de temas no CDN configurado
                pelo Advanced Media Offloader. Os arquivos locais nunca são removidos.
            </p>

            <form method="post">
                <?php wp_nonce_field('cantuaria_amo_js_settings'); ?>
                <table class="form-table">
                    <tr>
                        <th scope="row">Arquivos locais</th>
                        <td>
                            <label>
                                <input type="checkbox" name="core_enabled" value="1" <?php checked(!empty($options['core_enabled'])); ?>>
                                Ativar offload de JS e CSS locais
                            </label>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row">Substituição</th>
                        <td>
                            <label>
                                <input type="checkbox" name="frontend_only" value="1" <?php checked(!empty($options['frontend_only'])); ?>>
                                Substituir URLs pelo CDN somente no frontend
                            </label>
                            <p class="description">
                                Quando ativado, o painel administrativo continua podendo detectar e enviar os arquivos, mas os URLs do CDN não são utilizados dentro do wp-admin.
                            </p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row">Upload</th>
                        <td>
                            <label>
                                <input type="checkbox" name="async_upload" value="1" <?php checked(!empty($options['async_upload'])); ?>>
                                Enviar em segundo plano e continuar servindo o arquivo local até o upload terminar
                            </label>
                        </td>
                    </tr>
                </table>

                <p>
                    <button class="button button-primary" name="cantuaria_amo_js_save" value="1">Salvar configurações</button>
                </p>
            </form>

            <hr>

            <h2>Status</h2>
            <p>
                <?php
                $labels = ['sent' => 'Enviados', 'pending' => 'Pendentes', 'ineligible' => 'Inaptos'];
                foreach ($labels as $key => $label) {
                    $count = 0;
                    foreach ($statuses[$key] as $stored_status) {
                        $count += isset($stats[$stored_status]) ? (int) $stats[$stored_status]->total : 0;
                    }
                    echo '<strong>' . esc_html($label) . ':</strong> ' . esc_html((string) $count) . '&nbsp;&nbsp;';
                }
                ?>
            </p>

            <p>
                <button type="button" class="button" id="cantuaria-amo-js-process">Processar fila agora</button>
                <span id="cantuaria-amo-js-result"></span>
            </p>

            <h2>Arquivos registrados</h2>
            <p class="description">
                Navegue pelas diferentes páginas públicas do site para detectar os arquivos JS e CSS carregados em cada uma. Páginas servidas pelo cache podem não executar essa detecção.
                CSS com referências potencialmente relativas ou sintaxe que impeça sua verificação permanece local, salvo envio forçado.
                A substituição é configurada por arquivo e vale para todas as versões.
                Limpe o cache das páginas após alterar a substituição.
            </p>

            <form method="get">
                <input type="hidden" name="page" value="cantuaria-amo-js-offload">
                <label for="asset-source">Origem</label>
                <select id="asset-source" name="asset_source">
                    <option value="">Todas</option>
                    <option value="core" <?php selected($source, 'core'); ?>>WordPress Core</option>
                    <option value="plugin" <?php selected($source, 'plugin'); ?>>Plugins</option>
                    <option value="theme" <?php selected($source, 'theme'); ?>>Temas</option>
                </select>
                <label for="asset-status">Status</label>
                <select id="asset-status" name="asset_status">
                    <option value="">Todos</option>
                    <option value="sent" <?php selected($status, 'sent'); ?>>Enviado</option>
                    <option value="pending" <?php selected($status, 'pending'); ?>>Pendente</option>
                    <option value="ineligible" <?php selected($status, 'ineligible'); ?>>Inapto</option>
                </select>
                <button class="button" type="submit">Filtrar</button>
            </form>

            <style>
                .cantuaria-switch { position: relative; display: inline-block; width: 40px; height: 22px; }
                .cantuaria-switch input { position: absolute; opacity: 0; width: 1px; height: 1px; }
                .cantuaria-switch .slider { display: block; height: 22px; border-radius: 11px; background: #646970; }
                .cantuaria-switch .slider::before { content: ''; display: block; width: 16px; height: 16px; position: relative; top: 3px; left: 3px; border-radius: 50%; background: #fff; }
                .cantuaria-switch input:checked + .slider { background: #2271b1; }
                .cantuaria-switch input:checked + .slider::before { transform: translateX(18px); }
                .cantuaria-switch input:focus-visible + .slider { outline: 2px solid #2271b1; outline-offset: 2px; }
                .cantuaria-switch input:disabled + .slider { opacity: .5; }
            </style>
            <table class="widefat striped">
                <thead>
                    <tr>
                        <th>Handle</th>
                        <th>Origem</th>
                        <th>Arquivo</th>
                        <th>Versão</th>
                        <th>Hash</th>
                        <th>Status</th>
                        <th>CDN</th>
                        <th>Substituição</th>
                    </tr>
                </thead>
                <tbody>
                <?php if (!$assets): ?>
                    <tr><td colspan="8">Nenhum arquivo encontrado.</td></tr>
                <?php else: ?>
                    <?php foreach ($assets as $asset): ?>
                        <tr>
                            <td><?php echo esc_html($asset->handle); ?></td>
                            <td>
                                <?php
                                $origins = ['core' => 'WordPress Core', 'core_css' => 'WordPress Core', 'plugin' => 'Plugin', 'plugin_css' => 'Plugin', 'theme' => 'Tema', 'theme_css' => 'Tema'];
                                echo esc_html($origins[$asset->source_type] ?? $asset->source_type);
                                ?>
                            </td>
                            <td><code><?php echo esc_html($asset->relative_path); ?></code></td>
                            <td>v<?php echo esc_html($asset->version_no); ?></td>
                            <td><code><?php echo esc_html(substr($asset->file_hash, 0, 16)); ?>…</code></td>
                            <td>
                                <?php
                                $status_labels = ['active' => 'Enviado', 'pending' => 'Pendente', 'uploading' => 'Pendente (enviando)', 'failed' => 'Inapto'];
                                echo esc_html($status_labels[$asset->status] ?? $asset->status);
                                $warning = Assets::instance()->asset_warning($asset);
                                if ($warning !== ''):
                                    $warning = function_exists('mb_substr') ? mb_substr($warning, 0, 300) : wp_html_excerpt($warning, 300);
                                ?>
                                    <button type="button" class="button-link cantuaria-warning" data-warning="<?php echo esc_attr($warning); ?>" aria-label="Ver motivo do alerta para <?php echo esc_attr($asset->relative_path); ?>">
                                        <span class="dashicons dashicons-warning" aria-hidden="true"></span>
                                    </button>
                                <?php endif; ?>
                                <?php if ($asset->status === 'failed'): ?>
                                    <br><button type="button" class="button cantuaria-force-upload" data-id="<?php echo esc_attr((string) $asset->id); ?>">Forçar envio</button>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if ($asset->cloud_url): ?>
                                    <a href="<?php echo esc_url($asset->cloud_url); ?>" target="_blank" rel="noopener">Abrir</a>
                                <?php else: ?>
                                    —
                                <?php endif; ?>
                            </td>
                            <td>
                                <label class="cantuaria-switch">
                                    <input type="checkbox" role="switch" class="cantuaria-rewrite-toggle" data-id="<?php echo esc_attr((string) $asset->id); ?>" data-path="<?php echo esc_attr($asset->path_hash); ?>"
                                        <?php checked(!empty($asset->rewrite_enabled)); ?> <?php disabled($asset->status !== 'active'); ?>>
                                    <span class="slider" aria-hidden="true"></span>
                                    <span class="screen-reader-text">Substituição de <?php echo esc_html($asset->relative_path); ?></span>
                                </label>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
                </tbody>
            </table>
            <p>
                <?php
                $pagination_args = ['page' => 'cantuaria-amo-js-offload', 'asset_source' => $source, 'asset_status' => $status];
                if ($page_number > 1):
                    $previous = add_query_arg(array_merge($pagination_args, ['asset_paged' => $page_number - 1]), admin_url('admin.php'));
                ?>
                    <a class="button" href="<?php echo esc_url($previous); ?>">Anterior</a>
                <?php endif; ?>
                Página <?php echo esc_html((string) $page_number); ?> de <?php echo esc_html((string) $pages); ?>
                (<?php echo esc_html((string) $total); ?> arquivos)
                <?php if ($page_number < $pages):
                    $next = add_query_arg(array_merge($pagination_args, ['asset_paged' => $page_number + 1]), admin_url('admin.php'));
                ?>
                    <a class="button" href="<?php echo esc_url($next); ?>">Próxima</a>
                <?php endif; ?>
            </p>
        </div>

        <script>
        const cantuariaNonce = '<?php echo esc_js(wp_create_nonce('cantuaria_amo_js_admin')); ?>';
        function cantuariaRequest(action, values) {
            const body = new URLSearchParams(Object.assign({action, nonce: cantuariaNonce}, values));
            return fetch(ajaxurl, {
                method: 'POST',
                headers: {'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8'},
                body
            }).then(r => r.json()).then(data => {
                if (!data.success) {
                    throw new Error(data.data?.message || 'Não foi possível concluir a operação.');
                }
                return data;
            });
        }
        document.querySelectorAll('.cantuaria-warning').forEach(button => {
            button.addEventListener('click', () => window.alert(button.dataset.warning));
        });
        document.querySelectorAll('.cantuaria-force-upload').forEach(button => {
            button.addEventListener('click', () => {
                if (!window.confirm('Forçar o envio pode quebrar referências do arquivo. A substituição ficará desativada. Continuar?')) {
                    return;
                }
                button.disabled = true;
                cantuariaRequest('cantuaria_amo_js_upload', {id: button.dataset.id, force: '1'})
                    .then(() => window.location.reload())
                    .catch(error => {
                        button.disabled = false;
                        const message = Array.from(error.message).slice(0, 300).join('');
                        const warning = button.closest('td').querySelector('.cantuaria-warning');
                        if (warning) {
                            warning.dataset.warning = message;
                        }
                        window.alert(message);
                    });
            });
        });
        document.querySelectorAll('.cantuaria-rewrite-toggle').forEach(toggle => {
            toggle.addEventListener('change', () => {
                const enabled = toggle.checked;
                toggle.disabled = true;
                cantuariaRequest('cantuaria_amo_js_toggle', {id: toggle.dataset.id, enabled: enabled ? '1' : '0'})
                    .then(() => {
                        document.querySelectorAll('.cantuaria-rewrite-toggle').forEach(other => {
                            if (other.dataset.path === toggle.dataset.path) {
                                other.checked = enabled;
                            }
                        });
                    })
                    .catch(error => {
                        toggle.checked = !enabled;
                        window.alert(Array.from(error.message).slice(0, 300).join(''));
                    })
                    .finally(() => toggle.disabled = false);
            });
        });
        document.getElementById('cantuaria-amo-js-process')?.addEventListener('click', function () {
            const result = document.getElementById('cantuaria-amo-js-result');
            result.textContent = ' Processando…';

            const body = new URLSearchParams({
                action: 'cantuaria_amo_js_scan',
                nonce: '<?php echo esc_js(wp_create_nonce('cantuaria_amo_js_admin')); ?>'
            });

            fetch(ajaxurl, {
                method: 'POST',
                headers: {'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8'},
                body
            })
            .then(r => r.json())
            .then(data => {
                result.textContent = data.success ? ' Concluído.' : ' Falhou.';
                if (data.success) {
                    window.location.reload();
                }
            })
            .catch(() => result.textContent = ' Falha de comunicação.');
        });
        </script>
        <?php
    }
}
