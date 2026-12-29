<?php
if (!defined('ABSPATH')) { exit; }

/**
 * Woovi/OpenPix Pix charge adapter. All settlement checks are performed by
 * querying the provider API; webhook delivery is only a notification trigger.
 */
final class WPIE_OpenPix {
    private static function profile(int $user_id, int $event_id = 0): array {
        $profiles = get_user_meta($user_id, '_wpie_receiver_profiles', true);
        $profile = is_array($profiles) && is_array($profiles['openpix'] ?? null) ? $profiles['openpix'] : [];
        if ($event_id) {
            $event_profiles = get_post_meta($event_id, '_wpie_receiver_profiles', true);
            if (is_array($event_profiles) && is_array($event_profiles['openpix'] ?? null)) {
                $profile = array_merge($profile, array_filter($event_profiles['openpix'], static fn($v) => $v !== '' && $v !== null));
            }
        }
        foreach (['openpix_app_id','openpix_webhook_secret'] as $field) {
            $profile[$field] = WPIE_Celcoin_ITP::decrypt((string)($profile[$field] ?? ''));
        }
        return $profile;
    }

    private static function base_url(): string {
        $settings = get_option('wpie_gateway_admin', []);
        $sandbox = (($settings['openpix']['environment'] ?? 'sandbox') !== 'production');
        return $sandbox ? 'https://api.woovi-sandbox.com' : 'https://api.openpix.com.br';
    }

    private static function request(string $method, string $path, string $app_id, ?array $payload = null) {
        $args = [
            'method' => $method, 'timeout' => 25, 'redirection' => 0,
            'headers' => ['Accept'=>'application/json','Authorization'=>$app_id],
        ];
        if ($payload !== null) {
            $args['headers']['Content-Type'] = 'application/json';
            $args['body'] = wp_json_encode($payload);
        }
        $response = wp_remote_request(self::base_url() . $path, $args);
        if (is_wp_error($response)) { return $response; }
        $status = (int)wp_remote_retrieve_response_code($response);
        $body = json_decode(wp_remote_retrieve_body($response), true);
        if ($status < 200 || $status >= 300 || !is_array($body)) {
            return new WP_Error('wpie_openpix_api_error', 'A API OpenPix/Woovi recusou a operação ou retornou resposta inválida.', ['status'=>$status]);
        }
        return $body;
    }

    public static function configured(int $user_id, int $event_id = 0): bool {
        $all = get_option('wpie_gateway_admin', []);
        $flags = is_array($all) ? (array)($all['openpix'] ?? []) : [];
        $p = self::profile($user_id, $event_id);
        return !empty($flags['enabled']) && !empty($flags['commercial_approved']) && !empty($flags['technical_approved'])
            && wp_parse_url(rest_url('wpie/v1/openpix-webhook'), PHP_URL_SCHEME) === 'https'
            && !empty($p['openpix_app_id']) && !empty($p['openpix_webhook_secret']);
    }

    public static function create_charge(int $order_id, int $user_id, int $event_id, int $amount_cents) {
        if (!self::configured($user_id, $event_id)) {
            return new WP_Error('wpie_openpix_not_ready', 'OpenPix/Woovi não está configurada, credenciada e homologada para este organizador.');
        }
        $p = self::profile($user_id, $event_id);
        $correlation = 'wpie-' . $order_id;
        $created = self::request('POST', '/api/v1/charge', $p['openpix_app_id'], [
            'correlationID'=>$correlation,
            'value'=>$amount_cents,
            'comment'=>'Pedido WP Ingresso Eventos #' . $order_id,
            'expiresIn'=>max(60, min(1800, (int)get_post_meta($order_id, '_wpie_expires_at', true) - time())),
        ]);
        if (is_wp_error($created)) { return $created; }
        $charge = is_array($created['charge'] ?? null) ? $created['charge'] : $created;
        $brcode = (string)($charge['brCode'] ?? $charge['brcode'] ?? $charge['copyPaste'] ?? '');
        if (($charge['correlationID'] ?? '') !== $correlation || $brcode === '') {
            return new WP_Error('wpie_openpix_invalid_charge', 'A OpenPix não retornou a cobrança e o código Pix Copia e Cola esperados.');
        }

        $webhook_url = rest_url('wpie/v1/openpix-webhook');
        $webhook_key = 'wpie_openpix_hook_' . $user_id . '_' . substr(hash('sha256', $p['openpix_app_id'] . '|' . $p['openpix_webhook_secret']), 0, 20);
        if (get_option($webhook_key) !== 'registered') {
            $webhook = self::request('POST', '/api/v1/webhook', $p['openpix_app_id'], [
                'name'=>'WP Ingresso Eventos - cobranças pagas',
                'event'=>'OPENPIX:CHARGE_COMPLETED',
                'url'=>$webhook_url,
                'authorization'=>$p['openpix_webhook_secret'],
            ]);
            if (is_wp_error($webhook)) {
                error_log('WPIE OpenPix webhook registration failed: ' . $webhook->get_error_message());
                return new WP_Error('wpie_openpix_webhook_setup', 'Não foi possível registrar o webhook autenticado da OpenPix. Verifique a URL pública e as permissões da chave API.');
            }
            update_option($webhook_key, 'registered', false);
        }

        update_post_meta($order_id, '_wpie_payment_provider', 'openpix');
        update_post_meta($order_id, '_wpie_openpix_correlation_id', $correlation);
        update_post_meta($order_id, '_wpie_openpix_brcode', sanitize_text_field($brcode));
        update_post_meta($order_id, '_wpie_openpix_qr_image', esc_url_raw((string)($charge['qrCodeImage'] ?? '')));
        update_post_meta($order_id, '_wpie_openpix_user_id', $user_id);
        update_post_meta($order_id, '_wpie_openpix_environment', ((get_option('wpie_gateway_admin', [])['openpix']['environment'] ?? 'sandbox') === 'production') ? 'production' : 'sandbox');
        return ['brcode'=>$brcode, 'qr_image'=>(string)($charge['qrCodeImage'] ?? '')];
    }

    public static function verify_payment(int $order_id): bool {
        if (get_post_meta($order_id, '_wpie_payment_provider', true) !== 'openpix') { return false; }
        $user_id = absint(get_post_meta($order_id, '_wpie_openpix_user_id', true));
        $event_id = absint(get_post_meta($order_id, '_wpie_event_id', true));
        $correlation = (string)get_post_meta($order_id, '_wpie_openpix_correlation_id', true);
        if (!$user_id || !$correlation) { return false; }
        $p = self::profile($user_id, $event_id);
        if (empty($p['openpix_app_id'])) { return false; }
        $result = self::request('GET', '/api/v1/charge/' . rawurlencode($correlation), $p['openpix_app_id']);
        if (is_wp_error($result)) { return false; }
        $charge = is_array($result['charge'] ?? null) ? $result['charge'] : $result;
        return ($charge['correlationID'] ?? '') === $correlation
            && ($charge['status'] ?? '') === 'COMPLETED'
            && (int)($charge['value'] ?? 0) === (int)get_post_meta($order_id, '_wpie_total_cents', true);
    }

    public static function verify_webhook(WP_REST_Request $request, int $order_id): bool {
        $user_id = absint(get_post_meta($order_id, '_wpie_openpix_user_id', true));
        $event_id = absint(get_post_meta($order_id, '_wpie_event_id', true));
        $p = self::profile($user_id, $event_id);
        $expected = (string)($p['openpix_webhook_secret'] ?? '');
        $provided = (string)$request->get_header('authorization');
        return $expected !== '' && $provided !== '' && hash_equals($expected, $provided);
    }
}
