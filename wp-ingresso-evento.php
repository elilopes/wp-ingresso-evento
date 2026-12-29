<?php
/**
 * Plugin Name: WP Ingresso Eventos
 * Description: Gerenciamento de eventos, venda de ingressos e mesas, descontos e check-in por QR Code.
 * Version: 0.12.11
 * Requires at least: 6.4
 * Requires PHP: 8.1
 * Author: WP Ingresso Eventos
 * Text Domain: wp-ingresso-evento
 * License: GPL-2.0-or-later
 */
if (!defined('ABSPATH')) { exit; }

define('WPIE_VERSION', '0.12.11');
define('WPIE_FILE', __FILE__);
define('WPIE_PATH', plugin_dir_path(__FILE__));
define('WPIE_URL', plugin_dir_url(__FILE__));

require_once WPIE_PATH . 'includes/class-wpie-plugin.php';

register_activation_hook(__FILE__, ['WPIE_Plugin', 'activate']);
register_deactivation_hook(__FILE__, ['WPIE_Plugin', 'deactivate']);

add_action('plugins_loaded', static function () {
    WPIE_Plugin::instance();
});
