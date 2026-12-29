<?php
if (!defined('ABSPATH')) { exit; }

final class WPIE_Plugin {
    private static ?self $instance = null;
    public static function instance(): self {
        if (self::$instance === null) { self::$instance = new self(); }
        return self::$instance;
    }
    private function __construct() {
        $autoload = WPIE_PATH . 'vendor/autoload.php';
        if (is_readable($autoload)) { require_once $autoload; }
        require_once WPIE_PATH . 'includes/class-wpie-celcoin-itp.php';
        require_once WPIE_PATH . 'includes/class-wpie-efi-pix.php';
        require_once WPIE_PATH . 'includes/class-wpie-openpix.php';
        require_once WPIE_PATH . 'includes/class-wpie-extra-gateways.php';
        require_once WPIE_PATH . 'includes/class-wpie-commerce.php';
        require_once WPIE_PATH . 'includes/class-wpie-gateway-admin.php';
        new WPIE_Commerce();
        new WPIE_Gateway_Admin();
        add_action('init', [$this, 'register_post_types']);
        add_action('init', [$this, 'register_shortcodes']);
        add_action('admin_menu', [$this, 'admin_menu']);
        add_action('admin_init', [$this, 'register_settings']);
        add_action('wp_enqueue_scripts', [$this, 'register_assets']);
        add_action('admin_post_wpie_submit_event', [$this, 'handle_event_submission']);
        add_action('admin_post_nopriv_wpie_submit_event', [$this, 'handle_event_submission']);
        add_filter('the_content', [$this, 'append_event_details']);
    }
    public static function activate(): void { self::instance()->register_post_types(); WPIE_Commerce::activate(); flush_rewrite_rules(); }
    public static function deactivate(): void { flush_rewrite_rules(); }

    public function register_post_types(): void {
        register_post_type('wpie_event', [
            'labels' => ['name' => __('Eventos', 'wp-ingresso-evento'), 'singular_name' => __('Evento', 'wp-ingresso-evento'), 'add_new_item' => __('Adicionar evento', 'wp-ingresso-evento')],
            'public' => true, 'show_in_rest' => true, 'has_archive' => true,
            'rewrite' => ['slug' => 'eventos'], 'menu_icon' => 'dashicons-tickets-alt',
            'supports' => ['title', 'editor', 'thumbnail', 'excerpt', 'author'],
            'capability_type' => 'post', 'map_meta_cap' => true,
        ]);
        register_post_type('wpie_ticket_type', [
            'labels' => ['name' => __('Tipos de ingresso', 'wp-ingresso-evento'), 'singular_name' => __('Tipo de ingresso', 'wp-ingresso-evento')],
            'public' => false, 'show_ui' => true, 'show_in_rest' => false, 'supports' => ['title'], 'menu_icon' => 'dashicons-tickets',
        ]);
    }
    public function register_assets(): void {
        wp_register_style('wpie-public', WPIE_URL . 'assets/css/public.css', [], WPIE_VERSION);
    }
    public function register_shortcodes(): void {
        add_shortcode('wpie_eventos', [$this, 'render_events']);
        add_shortcode('wpie_cadastro_evento', [$this, 'render_submission_form']);
    }
    public function render_events($atts = []): string {
        wp_enqueue_style('wpie-public');
        $q = new WP_Query(['post_type' => 'wpie_event', 'post_status' => 'publish', 'posts_per_page' => 12, 'orderby' => 'meta_value', 'meta_key' => '_wpie_start_at', 'order' => 'ASC']);
        ob_start(); echo '<div class="wpie-events">';
        if ($q->have_posts()) {
            while ($q->have_posts()) { $q->the_post(); $date = get_post_meta(get_the_ID(), '_wpie_start_at', true);
                echo '<article class="wpie-event-card">';
                if (has_post_thumbnail()) { echo '<a href="' . esc_url(get_permalink()) . '">' . get_the_post_thumbnail(get_the_ID(), 'medium_large') . '</a>'; }
                echo '<h3><a href="' . esc_url(get_permalink()) . '">' . esc_html(get_the_title()) . '</a></h3>';
                if ($date) { echo '<p class="wpie-event-date">' . esc_html(mysql2date(get_option('date_format') . ' ' . get_option('time_format'), $date)) . '</p>'; }
                echo '<div>' . esc_html(get_the_excerpt()) . '</div></article>';
            } wp_reset_postdata();
        } else { echo '<p>' . esc_html__('Nenhum evento publicado no momento.', 'wp-ingresso-evento') . '</p>'; }
        echo '</div>'; return (string) ob_get_clean();
    }
    public function append_event_details(string $content): string {
        if (!is_singular('wpie_event') || !in_the_loop() || !is_main_query()) { return $content; }
        $id = get_the_ID(); $start = get_post_meta($id, '_wpie_start_at', true);
        $venue = get_post_meta($id, '_wpie_venue', true); $address = get_post_meta($id, '_wpie_address', true);
        $details = '<section class="wpie-event-meta">';
        if ($start) { $details .= '<p><strong>' . esc_html__('Data:', 'wp-ingresso-evento') . '</strong> ' . esc_html(mysql2date(get_option('date_format') . ' ' . get_option('time_format'), $start)) . '</p>'; }
        if ($venue) { $details .= '<p><strong>' . esc_html__('Local:', 'wp-ingresso-evento') . '</strong> ' . esc_html($venue) . '</p>'; }
        if ($address) { $details .= '<p>' . esc_html($address) . '</p>'; }
        return $content . $details . '</section>';
    }
    public function admin_menu(): void {
        add_submenu_page('edit.php?post_type=wpie_event', __('Configurações', 'wp-ingresso-evento'), __('Configurações', 'wp-ingresso-evento'), 'manage_options', 'wpie-settings', [$this, 'render_settings']);
    }
    public function register_settings(): void { register_setting('wpie_settings_group', 'wpie_settings', ['sanitize_callback' => [$this, 'sanitize_settings']]); }
    public function sanitize_settings($input): array {
        $input = is_array($input) ? $input : [];
        return ['submission_enabled' => !empty($input['submission_enabled']) ? 1 : 0, 'submission_mode' => (($input['submission_mode'] ?? '') === 'publish') ? 'publish' : 'review',
            'service_fee_type' => (($input['service_fee_type'] ?? 'percent') === 'fixed') ? 'fixed' : 'percent',
            'service_fee_value' => max(0, min(100, (float) ($input['service_fee_value'] ?? 0)))];
    }
    public function render_settings(): void {
        if (!current_user_can('manage_options')) { return; }
        $s = get_option('wpie_settings', ['submission_enabled' => 0, 'submission_mode' => 'review', 'service_fee_type' => 'percent', 'service_fee_value' => 0]); ?>
        <div class="wrap"><h1><?php esc_html_e('WP Ingresso Eventos', 'wp-ingresso-evento'); ?></h1>
        <form method="post" action="options.php"><?php settings_fields('wpie_settings_group'); ?><table class="form-table">
        <tr><th><?php esc_html_e('Permitir submissão pública', 'wp-ingresso-evento'); ?></th><td><label><input type="checkbox" name="wpie_settings[submission_enabled]" value="1" <?php checked(!empty($s['submission_enabled'])); ?>> <?php esc_html_e('Habilitar formulário público', 'wp-ingresso-evento'); ?></label></td></tr>
        <tr><th><?php esc_html_e('Publicação de eventos enviados', 'wp-ingresso-evento'); ?></th><td><select name="wpie_settings[submission_mode]"><option value="review" <?php selected($s['submission_mode'], 'review'); ?>><?php esc_html_e('Revisar antes de publicar', 'wp-ingresso-evento'); ?></option><option value="publish" <?php selected($s['submission_mode'], 'publish'); ?>><?php esc_html_e('Publicar automaticamente', 'wp-ingresso-evento'); ?></option></select></td></tr>
        <tr><th><?php esc_html_e('Taxa de serviço', 'wp-ingresso-evento'); ?></th><td><input type="number" min="0" max="100" step="0.01" name="wpie_settings[service_fee_value]" value="<?php echo esc_attr($s['service_fee_value'] ?? 0); ?>"> <select name="wpie_settings[service_fee_type]"><option value="percent" <?php selected(($s['service_fee_type'] ?? 'percent'), 'percent'); ?>><?php esc_html_e('% sobre o ingresso', 'wp-ingresso-evento'); ?></option><option value="fixed" <?php selected(($s['service_fee_type'] ?? 'percent'), 'fixed'); ?>><?php esc_html_e('Valor fixo em reais', 'wp-ingresso-evento'); ?></option></select><p class="description"><?php esc_html_e('A taxa é adicionada ao preço pago pelo comprador. O valor do ingresso é contabilizado para o organizador; a taxa, para a plataforma.', 'wp-ingresso-evento'); ?></p></td></tr>
        </table><?php submit_button(); ?></form><p><?php esc_html_e('Shortcodes: [wpie_eventos], [wpie_cadastro_evento] e [wpie_area_usuario].', 'wp-ingresso-evento'); ?></p></div><?php
    }
    public function render_submission_form(): string {
        $s = get_option('wpie_settings', []);
        if (empty($s['submission_enabled'])) { return current_user_can('manage_options') ? '<p>' . esc_html__('Ative a submissão pública nas configurações do plugin.', 'wp-ingresso-evento') . '</p>' : ''; }
        wp_enqueue_style('wpie-public'); ob_start(); ?>
        <form class="wpie-submission" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
        <input type="hidden" name="action" value="wpie_submit_event"><?php wp_nonce_field('wpie_submit_event', 'wpie_nonce'); ?>
        <p><label><?php esc_html_e('Nome do evento', 'wp-ingresso-evento'); ?><input required maxlength="180" name="event_title"></label></p>
        <p><label><?php esc_html_e('Descrição', 'wp-ingresso-evento'); ?><textarea required name="event_description" rows="5"></textarea></label></p>
        <p><label><?php esc_html_e('Data e hora', 'wp-ingresso-evento'); ?><input required type="datetime-local" name="start_at"></label></p>
        <p><label><?php esc_html_e('Local', 'wp-ingresso-evento'); ?><input required maxlength="180" name="venue"></label></p>
        <p><label><?php esc_html_e('Endereço', 'wp-ingresso-evento'); ?><input maxlength="255" name="address"></label></p>
        <p><label><?php esc_html_e('E-mail do responsável', 'wp-ingresso-evento'); ?><input required type="email" name="organizer_email"></label></p>
        <p><button type="submit"><?php esc_html_e('Enviar evento para cadastro', 'wp-ingresso-evento'); ?></button></p></form><?php
        return (string) ob_get_clean();
    }
    public function handle_event_submission(): void {
        if (!isset($_POST['wpie_nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['wpie_nonce'])), 'wpie_submit_event')) { wp_die(esc_html__('Solicitação inválida.', 'wp-ingresso-evento'), 403); }
        $settings = get_option('wpie_settings', []);
        if (empty($settings['submission_enabled'])) { wp_die(esc_html__('Cadastro público desabilitado.', 'wp-ingresso-evento'), 403); }
        $title = sanitize_text_field(wp_unslash($_POST['event_title'] ?? '')); $description = sanitize_textarea_field(wp_unslash($_POST['event_description'] ?? ''));
        $start = sanitize_text_field(wp_unslash($_POST['start_at'] ?? '')); $venue = sanitize_text_field(wp_unslash($_POST['venue'] ?? ''));
        $address = sanitize_text_field(wp_unslash($_POST['address'] ?? '')); $email = sanitize_email(wp_unslash($_POST['organizer_email'] ?? ''));
        if (!$title || !$description || !$start || !$venue || !is_email($email)) { wp_die(esc_html__('Preencha os campos obrigatórios corretamente.', 'wp-ingresso-evento'), 400); }
        $status = (($settings['submission_mode'] ?? 'review') === 'publish') ? 'publish' : 'pending';
        $id = wp_insert_post(['post_type' => 'wpie_event', 'post_status' => $status, 'post_title' => $title, 'post_content' => $description, 'post_author' => get_current_user_id()], true);
        if (is_wp_error($id)) { wp_die(esc_html($id->get_error_message()), 500); }
        update_post_meta($id, '_wpie_start_at', sanitize_text_field(str_replace('T', ' ', $start)));
        update_post_meta($id, '_wpie_venue', $venue); update_post_meta($id, '_wpie_address', $address); update_post_meta($id, '_wpie_organizer_email', $email);
        wp_safe_redirect(add_query_arg('wpie_submission', 'received', wp_get_referer() ?: home_url('/'))); exit;
    }
}
