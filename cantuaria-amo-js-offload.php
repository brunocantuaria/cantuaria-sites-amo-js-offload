<?php
/**
 * Plugin Name: Cantuaria Sites - AMO Extension - JS Offload
 * Plugin URI: https://cantuaria.net.br/
 * Description: Extensão do Advanced Media Offloader para hospedar scripts JS locais do WordPress Core no CDN configurado pelo AMO, mantendo os arquivos locais e usando versões imutáveis.
 * Version: 1.1.0
 * Author: Cantuaria Sites
 * Author URI: https://cantuaria.net.br/
 * License: GPL-2.0-or-later
 * Requires at least: 6.0
 * Requires PHP: 8.1
 * Text Domain: cantuaria-amo-js-offload
 */

if (!defined('ABSPATH')) {
    exit;
}

define('CANTUARIA_AMO_JS_VERSION', '1.1.0');
define('CANTUARIA_AMO_JS_FILE', __FILE__);
define('CANTUARIA_AMO_JS_DIR', plugin_dir_path(__FILE__));

add_filter('cantuaria_update_plugins', function ($plugins) {
    $plugins[] = array(
        'plugin'  => 'cantuaria-amo-js-offload',
        'file'    => __FILE__,
        'version' => CANTUARIA_CORE::plugin_version(__FILE__)
    );
    return $plugins;
});

require_once CANTUARIA_AMO_JS_DIR . 'includes/class-plugin.php';

register_activation_hook(CANTUARIA_AMO_JS_FILE, ['Cantuaria_AMO_JS_Offload\Plugin', 'activate_plugin']);
register_deactivation_hook(CANTUARIA_AMO_JS_FILE, ['Cantuaria_AMO_JS_Offload\Plugin', 'deactivate_plugin']);

add_action('plugins_loaded', static function () {
    Cantuaria_AMO_JS_Offload\Plugin::instance()->init();
});
