<?php
if (!defined('ABSPATH')) { exit; }

/**
 * Efí Pix immediate-charge adapter. Credentials and the PEM certificate are
 * stored encrypted; the official Efí SDK performs OAuth and mTLS requests.
 */
final class WPIE_Efi_Pix {
    private static function profile(int $user_id, int $event_id = 0): array {
        $profiles = get_user_meta($user_id, '_wpie_receiver_profiles', true);
        $profile = is_array($profiles) ? (array)($profiles['efi'] ?? []) : [];
        if ($event_id) {
            $event_profiles = get_post_meta($event_id, '_wpie_receiver_profiles', true);
            if (is_array($event_profiles) && is_array($event_profiles['efi'] ?? null)) {
                $profile = array_merge($profile, array_filter($event_profiles['efi'], static fn($v) => $v !== '' && $v !== null));
            }
        }
        foreach (['efi_client_id','efi_client_secret','efi_pix_key','efi_certificate','efi_certificate_password'] as $field) {
            $profile[$field] = WPIE_Celcoin_ITP::decrypt((string)($profile[$field] ?? ''));
        }
        return $profile;
    }

    private static function options(array $profile): array {
        if (!class_exists('Efi\\EfiPay')) {
            return [];
        }
        $certificate = trim((string)($profile['efi_certificate'] ?? ''));
        if (strpos($certificate, '-----BEGIN') === false || strpos($certificate, 'PRIVATE KEY') === false) {
            return [];
        }
        return [
            'clientId' => (string)$profile['efi_client_id'],
            'clientSecret' => (string)$profile['efi_client_secret'],
            'certificate' => base64_encode($certificate),
            'pwdCertificate' => (string)($profile['efi_certificate_password'] ?? ''),
            'sandbox' => ((get_option('wpie_gateway_admin', [])['efi']['environment'] ?? 'sandbox') !== 'production'),
            'debug' => false,
            'cache' => true,
            'timeout' => 25,
            'responseHeaders' => false,
        ];
    }

    public static function configured(int $user_id, int $event_id = 0): bool {
        $profile = self::profile($user_id, $event_id);
        $admin = get_option('wpie_gateway_admin', []);
        $flags = is_array($admin) ? (array)($admin['efi'] ?? []) : [];
        return class_exists('Efi\\EfiPay')
            && !empty($flags['enabled']) && !empty($flags['commercial_approved']) && !empty($flags['technical_approved']) && !empty($flags['mtls_configured'])
            && wp_parse_url(rest_url('wpie/v1/efi-webhook'), PHP_URL_SCHEME) === 'https'
            && !empty($profile['efi_client_id']) && !empty($profile['efi_client_secret'])
            && !empty($profile['efi_pix_key']) && !empty($profile['efi_certificate'])
            && strpos((string)$profile['efi_certificate'], 'PRIVATE KEY') !== false;
    }

    public static function create_charge(int $order_id, int $user_id, int $event_id, int $amount_cents) {
        if (!self::configured($user_id, $event_id)) {
            return new WP_Error('wpie_efi_not_ready', 'A conta Efí não está configurada, aprovada e habilitada para cobrança.');
        }
        $profile = self::profile($user_id, $event_id);
        $options = self::options($profile);
        if (!$options) { return new WP_Error('wpie_efi_sdk_missing', 'SDK Efí ou certificado PEM válido não disponível.'); }
        $txid = strtoupper('WPIE' . str_pad((string)$order_id, 31, '0', STR_PAD_LEFT));
        $txid = substr(preg_replace('/[^A-Z0-9]/', '', $txid), 0, 35);
        $expires = max(60, (int)get_post_meta($order_id, '_wpie_expires_at', true) - time());
        $body = [
            'calendario' => ['expiracao' => min(1800, $expires)],
            'valor' => ['original' => number_format($amount_cents / 100, 2, '.', '')],
            'chave' => (string)$profile['efi_pix_key'],
            'solicitacaoPagador' => 'Pedido de ingressos #' . $order_id,
            'infoAdicionais' => [['nome'=>'Pedido','valor'=>(string)$order_id]],
        ];
        try {
            $api = $efi_class = 'Efi\\EfiPay';
            $api = new $efi_class($options);
            $webhook_url = rest_url('wpie/v1/efi-webhook');
            if (wp_parse_url($webhook_url, PHP_URL_SCHEME) !== 'https') { return new WP_Error('wpie_efi_webhook_https', 'A URL do site precisa usar HTTPS para cadastrar o webhook Efí.'); }
            $api->pixConfigWebhook(['chave'=>(string)$profile['efi_pix_key']], ['webhookUrl'=>$webhook_url]);
            $charge = $api->pixCreateCharge(['txid'=>$txid], $body);
            if (empty($charge['loc']['id']) || empty($charge['txid'])) {
                return new WP_Error('wpie_efi_charge_invalid', 'A Efí não retornou uma cobrança Pix válida.');
            }
            $qr = $api->pixGenerateQRCode(['id'=>(int)$charge['loc']['id']]);
            if (empty($qr['qrcode'])) {
                return new WP_Error('wpie_efi_qr_missing', 'A Efí não retornou o código Pix Copia e Cola.');
            }
            update_post_meta($order_id, '_wpie_payment_provider', 'efi');
            update_post_meta($order_id, '_wpie_efi_txid', sanitize_text_field((string)$charge['txid']));
            update_post_meta($order_id, '_wpie_efi_loc_id', absint($charge['loc']['id']));
            update_post_meta($order_id, '_wpie_efi_pix_copy_paste', sanitize_text_field((string)$qr['qrcode']));
            update_post_meta($order_id, '_wpie_efi_user_id', $user_id);
            $admin_settings = get_option('wpie_gateway_admin', []);
            update_post_meta($order_id, '_wpie_efi_environment', (($admin_settings['efi']['environment'] ?? 'sandbox') === 'production') ? 'production' : 'sandbox');
            return ['txid'=>$txid, 'qrcode'=>(string)$qr['qrcode'], 'imagemQrcode'=>(string)($qr['imagemQrcode'] ?? '')];
        } catch (\Throwable $e) {
            error_log('WPIE Efí charge error: ' . $e->getMessage());
            return new WP_Error('wpie_efi_api_error', 'A Efí não conseguiu criar a cobrança. Verifique credenciais, certificado, escopos e ambiente.');
        }
    }

    public static function verify_payment(int $order_id): bool {
        if (get_post_meta($order_id, '_wpie_payment_provider', true) !== 'efi') { return false; }
        $user_id = absint(get_post_meta($order_id, '_wpie_efi_user_id', true));
        $event_id = absint(get_post_meta($order_id, '_wpie_event_id', true));
        $txid = (string)get_post_meta($order_id, '_wpie_efi_txid', true);
        if (!$user_id || !$txid) { return false; }
        $profile = self::profile($user_id, $event_id);
        $options = self::options($profile);
        if (!$options) { return false; }
        try {
            $api = $efi_class = 'Efi\\EfiPay';
            $api = new $efi_class($options);
            $charge = $api->pixDetailCharge(['txid'=>$txid]);
            $expected = (int)get_post_meta($order_id, '_wpie_total_cents', true);
            $charged = (int)round(((float)($charge['valor']['original'] ?? 0)) * 100);
            return ($charge['txid'] ?? '') === $txid
                && ($charge['status'] ?? '') === 'CONCLUIDA'
                && $charged === $expected;
        } catch (\Throwable $e) {
            error_log('WPIE Efí verification error: ' . $e->getMessage());
            return false;
        }
    }

    public static function mTLS_verified(): bool {
        return isset($_SERVER['SSL_CLIENT_VERIFY']) && strtoupper((string)$_SERVER['SSL_CLIENT_VERIFY']) === 'SUCCESS';
    }
}
