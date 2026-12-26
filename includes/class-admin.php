<?php
namespace Cantuaria_AMO_JS_Offload;

if (!defined('ABSPATH')) {
    exit;
}

final class Admin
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

        $assets = $wpdb->get_results(
            "SELECT * FROM {$this->table} ORDER BY id DESC LIMIT 100"
        );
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
                $labels = ['active' => 'Ativos', 'pending' => 'Pendentes', 'uploading' => 'Enviando', 'failed' => 'Falhos'];
                foreach ($labels as $key => $label) {
                    $count = isset($stats[$key]) ? (int) $stats[$key]->total : 0;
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
                CSS com referências potencialmente relativas ou sintaxe que impeça sua verificação permanece local.
            </p>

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
                    </tr>
                </thead>
                <tbody>
                <?php if (!$assets): ?>
                    <tr><td colspan="7">Nenhum arquivo foi detectado ainda.</td></tr>
                <?php else: ?>
                    <?php foreach ($assets as $asset): ?>
                        <tr>
                            <td><?php echo esc_html($asset->handle); ?></td>
                            <td><?php echo esc_html($asset->source_type); ?></td>
                            <td><code><?php echo esc_html($asset->relative_path); ?></code></td>
                            <td>v<?php echo esc_html($asset->version_no); ?></td>
                            <td><code><?php echo esc_html(substr($asset->file_hash, 0, 16)); ?>…</code></td>
                            <td>
                                <?php echo esc_html($asset->status); ?>
                                <?php if (!empty($asset->error_message)): ?>
                                    <br><?php echo esc_html($asset->error_message); ?>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if ($asset->cloud_url): ?>
                                    <a href="<?php echo esc_url($asset->cloud_url); ?>" target="_blank" rel="noopener">Abrir</a>
                                <?php else: ?>
                                    —
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
                </tbody>
            </table>
        </div>

        <script>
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
