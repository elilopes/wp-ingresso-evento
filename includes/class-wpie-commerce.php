<?php
if (!defined('ABSPATH')) { exit; }

/**
 * Ticket identity, service-fee accounting, customer area and one-time check-in.
 * Payment-provider split payouts are intentionally handled by gateway adapters;
 * this class never pretends that recording a fee is the same as transferring funds.
 */
final class WPIE_Commerce {
    public function __construct() {
        add_action('init', [$this, 'register_ticket_type']);
        add_shortcode('wpie_area_usuario', [$this, 'render_account_area']);
        add_action('rest_api_init', [$this, 'register_rest_routes']);
        add_action('admin_init', [$this, 'register_fee_settings']);
        add_action('show_user_profile', [$this, 'render_user_profile_fields']);
        add_action('edit_user_profile', [$this, 'render_user_profile_fields']);
        add_action('personal_options_update', [$this, 'save_user_profile_fields']);
        add_action('edit_user_profile_update', [$this, 'save_user_profile_fields']);
    }

    public function register_ticket_type(): void {
        register_post_type('wpie_ticket', [
            'labels' => ['name' => __('Ingressos emitidos', 'wp-ingresso-evento'), 'singular_name' => __('Ingresso', 'wp-ingresso-evento')],
            'public' => false, 'show_ui' => true, 'show_in_rest' => false,
            'supports' => ['title', 'author'], 'menu_icon' => 'dashicons-tickets-alt',
        ]);
    }

    public function register_fee_settings(): void {
        register_setting('wpie_settings_group', 'wpie_settings', [
            'sanitize_callback' => function ($input) {
                $input = is_array($input) ? $input : [];
                $old = get_option('wpie_settings', []);
                return array_merge($old, [
                    'submission_enabled' => !empty($input['submission_enabled']) ? 1 : 0,
                    'submission_mode' => (($input['submission_mode'] ?? '') === 'publish') ? 'publish' : 'review',
                    'service_fee_type' => (($input['service_fee_type'] ?? 'percent') === 'fixed') ? 'fixed' : 'percent',
                    'service_fee_value' => max(0, min(100, (float) ($input['service_fee_value'] ?? 0))),
                ]);
            },
        ]);
    }

    /** Returns integer cents; the platform fee is added to, not deducted from, face value. */
    public static function calculate_amounts(int $face_value_cents): array {
        $settings = get_option('wpie_settings', []);
        $value = max(0, (float) ($settings['service_fee_value'] ?? 0));
        $fee = (($settings['service_fee_type'] ?? 'percent') === 'fixed')
            ? (int) round($value * 100)
            : (int) round($face_value_cents * $value / 100);
        return [
            'ticket_face_value_cents' => max(0, $face_value_cents),
            'service_fee_cents' => max(0, $fee),
            'customer_total_cents' => max(0, $face_value_cents) + max(0, $fee),
            'organizer_receivable_cents' => max(0, $face_value_cents),
            'platform_receivable_cents' => max(0, $fee),
        ];
    }

    /**
     * Issue only after the order is confirmed as paid (or for a zero-value ticket).
     * $order_id and $event_id are existing WordPress post IDs.
     */
    public static function issue_ticket(int $order_id, int $event_id, int $user_id, int $face_value_cents, string $status = 'valid') {
        if (!$order_id || !$event_id || !get_post($order_id) || !get_post($event_id)) {
            return new WP_Error('wpie_invalid_reference', __('Pedido ou evento inválido.', 'wp-ingresso-evento'));
        }
        $serial = 'WPIE-' . strtoupper(wp_generate_password(4, false, false)) . '-' . strtoupper(bin2hex(random_bytes(6)));
        $token = bin2hex(random_bytes(32));
        $amounts = self::calculate_amounts($face_value_cents);
        $ticket_id = wp_insert_post([
            'post_type' => 'wpie_ticket', 'post_status' => 'publish',
            'post_title' => $serial, 'post_author' => $user_id,
        ], true);
        if (is_wp_error($ticket_id)) { return $ticket_id; }
        update_post_meta($ticket_id, '_wpie_serial', $serial);
        update_post_meta($ticket_id, '_wpie_token_hash', hash('sha256', $token));
        update_post_meta($ticket_id, '_wpie_order_id', $order_id);
        update_post_meta($ticket_id, '_wpie_event_id', $event_id);
        update_post_meta($ticket_id, '_wpie_ticket_status', $status === 'valid' ? 'valid' : 'pending');
        update_post_meta($ticket_id, '_wpie_checkin_at', '');
        foreach ($amounts as $key => $amount) { update_post_meta($ticket_id, '_wpie_' . $key, $amount); }
        return [
            'ticket_id' => $ticket_id, 'serial' => $serial,
            // Put this URL in a QR encoder. The raw bearer token is never stored in the database.
            'qr_payload' => add_query_arg(['wpie_ticket' => rawurlencode($serial), 'wpie_key' => $token], home_url('/')),
            'amounts' => $amounts,
        ];
    }

    public function register_rest_routes(): void {
        register_rest_route('wpie/v1', '/check-in', [
            'methods' => WP_REST_Server::CREATABLE,
            'callback' => [$this, 'check_in'],
            'permission_callback' => function () {
                return is_user_logged_in() && (current_user_can('manage_options') || current_user_can('edit_others_posts'));
            },
            'args' => [
                'serial' => ['required' => true, 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field'],
                'key' => ['required' => true, 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field'],
            ],
        ]);
    }

    public function check_in(WP_REST_Request $request) {
        global $wpdb;
        $serial = $request->get_param('serial');
        $key = $request->get_param('key');
        $ids = get_posts([
            'post_type' => 'wpie_ticket', 'post_status' => 'publish', 'posts_per_page' => 1,
            'fields' => 'ids', 'meta_key' => '_wpie_serial', 'meta_value' => $serial,
        ]);
        if (!$ids) { return new WP_Error('wpie_ticket_not_found', __('Ingresso não encontrado.', 'wp-ingresso-evento'), ['status' => 404]); }
        $ticket_id = (int) $ids[0];
        $stored_hash = (string) get_post_meta($ticket_id, '_wpie_token_hash', true);
        if (!$stored_hash || !hash_equals($stored_hash, hash('sha256', $key))) {
            return new WP_Error('wpie_invalid_ticket_key', __('Código do ingresso inválido.', 'wp-ingresso-evento'), ['status' => 403]);
        }
        if (get_post_meta($ticket_id, '_wpie_ticket_status', true) !== 'valid') {
            return new WP_Error('wpie_ticket_unavailable', __('Ingresso cancelado, pendente ou já utilizado.', 'wp-ingresso-evento'), ['status' => 409]);
        }
        // Atomic compare-and-set: only one scanner can change valid -> used.
        $updated = $wpdb->update(
            $wpdb->postmeta,
            ['meta_value' => 'used'],
            ['post_id' => $ticket_id, 'meta_key' => '_wpie_ticket_status', 'meta_value' => 'valid'],
            ['%s'], ['%d', '%s', '%s']
        );
        if ($updated !== 1) {
            return new WP_Error('wpie_ticket_already_used', __('Ingresso já utilizado ou indisponível.', 'wp-ingresso-evento'), ['status' => 409]);
        }
        update_post_meta($ticket_id, '_wpie_checkin_at', current_time('mysql', true));
        update_post_meta($ticket_id, '_wpie_checkin_by', get_current_user_id());
        return rest_ensure_response([
            'valid' => true, 'status' => 'used', 'serial' => $serial,
            'event_id' => (int) get_post_meta($ticket_id, '_wpie_event_id', true),
            'checked_in_at' => get_post_meta($ticket_id, '_wpie_checkin_at', true),
        ]);
    }

    public function render_account_area(): string {
        if (!is_user_logged_in()) {
            return '<p>' . esc_html__('Entre na sua conta para acessar seus dados, eventos e ingressos.', 'wp-ingresso-evento') . ' <a href="' . esc_url(wp_login_url(get_permalink())) . '">' . esc_html__('Entrar', 'wp-ingresso-evento') . '</a></p>';
        }
        $user = wp_get_current_user();
        $tab = sanitize_key($_GET['wpie_tab'] ?? 'dados');
        $tabs = ['dados' => __('Meus dados', 'wp-ingresso-evento'), 'eventos' => __('Meus eventos', 'wp-ingresso-evento'), 'ingressos' => __('Meus ingressos', 'wp-ingresso-evento')];
        if (!isset($tabs[$tab])) { $tab = 'dados'; }
        $base = remove_query_arg('wpie_tab');
        ob_start();
        echo '<nav class="wpie-account-nav" aria-label="' . esc_attr__('Menu do usuário', 'wp-ingresso-evento') . '">';
        foreach ($tabs as $key => $label) {
            echo '<a ' . ($tab === $key ? 'aria-current="page" ' : '') . 'href="' . esc_url(add_query_arg('wpie_tab', $key, $base)) . '">' . esc_html($label) . '</a> ';
        }
        echo '</nav><section class="wpie-account-content">';
        if ($tab === 'dados') {
            echo '<h2>' . esc_html($tabs[$tab]) . '</h2><p>' . esc_html($user->display_name) . '</p><p>' . esc_html($user->user_email) . '</p>';
            echo '<p><a href="' . esc_url(get_edit_user_link($user->ID)) . '">' . esc_html__('Editar perfil', 'wp-ingresso-evento') . '</a></p>';
        } elseif ($tab === 'eventos') {
            $events = get_posts(['post_type' => 'wpie_event', 'post_status' => ['publish', 'pending', 'draft'], 'author' => $user->ID, 'numberposts' => -1]);
            echo '<h2>' . esc_html($tabs[$tab]) . '</h2>';
            if (!$events) { echo '<p>' . esc_html__('Você ainda não cadastrou eventos.', 'wp-ingresso-evento') . '</p>'; }
            foreach ($events as $event) { echo '<p><a href="' . esc_url(get_permalink($event)) . '">' . esc_html($event->post_title) . '</a> — ' . esc_html(get_post_status_object($event->post_status)->label) . '</p>'; }
        } else {
            $tickets = get_posts(['post_type' => 'wpie_ticket', 'post_status' => 'publish', 'author' => $user->ID, 'numberposts' => -1]);
            echo '<h2>' . esc_html($tabs[$tab]) . '</h2>';
            if (!$tickets) { echo '<p>' . esc_html__('Você ainda não possui ingressos.', 'wp-ingresso-evento') . '</p>'; }
            foreach ($tickets as $ticket) {
                $event_id = (int) get_post_meta($ticket->ID, '_wpie_event_id', true);
                $status = get_post_meta($ticket->ID, '_wpie_ticket_status', true);
                echo '<article class="wpie-ticket"><strong>' . esc_html(get_post_meta($ticket->ID, '_wpie_serial', true)) . '</strong> — ';
                echo esc_html(get_the_title($event_id)) . ' — ' . esc_html($status) . '</article>';
            }
        }
        echo '</section>';
        return (string) ob_get_clean();
    }

    public function render_user_profile_fields(WP_User $user): void {
        if (!current_user_can('edit_user', $user->ID)) { return; } ?>
        <h2><?php esc_html_e('Dados do participante', 'wp-ingresso-evento'); ?></h2>
        <table class="form-table"><tr><th><label for="wpie_phone"><?php esc_html_e('Telefone', 'wp-ingresso-evento'); ?></label></th>
        <td><input type="tel" name="wpie_phone" id="wpie_phone" value="<?php echo esc_attr(get_user_meta($user->ID, 'wpie_phone', true)); ?>" class="regular-text"></td></tr></table>
        <?php
    }

    public function save_user_profile_fields(int $user_id): void {
        if (!current_user_can('edit_user', $user_id)) { return; }
        if (isset($_POST['wpie_phone'])) {
            update_user_meta($user_id, 'wpie_phone', sanitize_text_field(wp_unslash($_POST['wpie_phone'])));
        }
    }
}
