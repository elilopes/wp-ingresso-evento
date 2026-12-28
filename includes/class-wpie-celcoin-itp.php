<?php
if (!defined('ABSPATH')) { exit; }

/**
 * Celcoin Open Finance ITP adapter.
 * Implements the redirect journey, consent callback and payment-status lookup.
 * Settlement is only accepted after the provider reports payment.status=ACSC.
 */
final class WPIE_Celcoin_ITP {
    private const OPTION = 'wpie_open_finance';
    private const TOKEN_TRANSIENT = 'wpie_celcoin_access_token';

    public static function settings(): array {
        $s = get_option(self::OPTION, []);
        return is_array($s) ? $s : [];
    }

    public static function decrypt(string $encoded): string {
        if (!$encoded || !function_exists('openssl_decrypt')) { return ''; }
        $raw = base64_decode($encoded, true);
        if ($raw === false || strlen($raw) < 29) { return ''; }
        $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', hash('sha256', wp_salt('auth'), true), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
        return is_string($plain) ? $plain : '';
    }

    public static function encrypt(string $plain): string {
        if ($plain === '' || !function_exists('openssl_encrypt')) { return ''; }
        $iv = random_bytes(12); $tag = '';
        $cipher = openssl_encrypt($plain, 'aes-256-gcm', hash('sha256', wp_salt('auth'), true), OPENSSL_RAW_DATA, $iv, $tag);
        return $cipher === false ? '' : base64_encode($iv . $tag . $cipher);
    }

    public static function credential(string $field): string {
        $s = self::settings();
        return self::decrypt((string)($s[$field] ?? ''));
    }

    public static function configured(): bool {
        $s = self::settings();
        return !empty($s['enabled']) && !empty($s['contracted']) && !empty($s['client_id']) &&
            !empty($s['client_secret']) && !empty($s['brand_id']) && !empty($s['webhook_secret']) &&
            !empty($s['redirect_registered']);
    }

    private static function base_url(): string {
        $s = self::settings();
        if (($s['environment'] ?? 'sandbox') === 'production') {
            return 'https://api.openfinance.celcoin.com.br';
        }
        return 'https://sandbox.openfinance.celcoin.dev';
    }

    private static function token() {
        $cached = get_transient(self::TOKEN_TRANSIENT);
        if (is_string($cached) && $cached !== '') { return $cached; }
        $client_id = self::credential('client_id');
        $client_secret = self::credential('client_secret');
        if (!$client_id || !$client_secret) { return new WP_Error('wpie_celcoin_credentials', 'Credenciais Celcoin não configuradas.'); }

        $boundary = '----WPIECelcoin' . wp_generate_password(24, false, false);
        $fields = ['client_id'=>$client_id, 'client_secret'=>$client_secret, 'grant_type'=>'client_credentials'];
        $body = '';
        foreach ($fields as $name => $value) {
            $body .= '--' . $boundary . "\r\n";
            $body .= 'Content-Disposition: form-data; name="' . $name . '"' . "\r\n\r\n";
            $body .= $value . "\r\n";
        }
        $body .= '--' . $boundary . "--\r\n";
        $response = wp_remote_post(self::base_url() . '/v5/token', [
            'timeout'=>25,
            'headers'=>['Accept'=>'application/json', 'Content-Type'=>'multipart/form-data; boundary=' . $boundary],
            'body'=>$body,
        ]);
        if (is_wp_error($response)) { return $response; }
        $data = json_decode(wp_remote_retrieve_body($response), true);
        if (wp_remote_retrieve_response_code($response) < 200 || wp_remote_retrieve_response_code($response) >= 300 || empty($data['access_token'])) {
            return new WP_Error('wpie_celcoin_auth', 'A autenticação na Celcoin falhou. Verifique credenciais e ambiente.');
        }
        $ttl = max(60, absint($data['expires_in'] ?? 1800) - 90);
        set_transient(self::TOKEN_TRANSIENT, (string)$data['access_token'], $ttl);
        return (string)$data['access_token'];
    }

    private static function request(string $method, string $path, ?array $payload = null) {
        $token = self::token();
        if (is_wp_error($token)) { return $token; }
        $args = [
            'method'=>$method, 'timeout'=>25,
            'headers'=>['Authorization'=>'Bearer ' . $token, 'Accept'=>'application/json', 'Content-Type'=>'application/json'],
        ];
        if ($payload !== null) { $args['body'] = wp_json_encode($payload); }
        $response = wp_remote_request(self::base_url() . $path, $args);
        if (is_wp_error($response)) { return $response; }
        $status = wp_remote_retrieve_response_code($response);
        $data = json_decode(wp_remote_retrieve_body($response), true);
        if ($status < 200 || $status >= 300 || !is_array($data)) {
            $message = is_array($data) ? (string)($data['message'] ?? $data['error'] ?? 'Resposta inválida da Celcoin.') : 'Resposta inválida da Celcoin.';
            return new WP_Error('wpie_celcoin_api', $message, ['status'=>$status]);
        }
        return $data;
    }

    public static function create_payment(int $order_id, string $buyer_cpf, array $receiver, int $amount_cents) {
        if (!self::configured()) { return new WP_Error('wpie_celcoin_not_ready', 'A integração Celcoin ainda não está credenciada e habilitada.'); }
        $s = self::settings();
        $buyer_cpf = preg_replace('/\D+/', '', $buyer_cpf);
        $tax_id = preg_replace('/\D+/', '', (string)($receiver['itp_cpf_cnpj'] ?? ''));
        $pix_key = trim((string)($receiver['itp_pix_key'] ?? ''));
        $name = trim((string)($receiver['itp_name'] ?? ''));
        $account_type = (string)($receiver['itp_account_type'] ?? '');
        $ispb = preg_replace('/\D+/', '', (string)($receiver['itp_ispb'] ?? ''));
        $issuer = preg_replace('/\D+/', '', (string)($receiver['itp_issuer'] ?? ''));
        $number = trim((string)($receiver['itp_account_number'] ?? ''));
        if (strlen($buyer_cpf) !== 11 || !in_array(strlen($tax_id), [11,14], true) || !$pix_key || !$name ||
            !in_array($account_type, ['CACC','SVGS','TRAN'], true) || strlen($ispb) !== 8 || !$issuer || !$number) {
            return new WP_Error('wpie_celcoin_receiver_data', 'Complete CPF do comprador e os dados bancários/PIX e CPF/CNPJ do recebedor exigidos pela Celcoin.');
        }
        $redirect = rest_url('wpie/v1/celcoin-itp-callback');
        if (($s['environment'] ?? 'sandbox') === 'production' && strpos($redirect, 'https://') !== 0) {
            return new WP_Error('wpie_celcoin_https', 'O callback Open Finance de produção precisa usar HTTPS.');
        }
        $payload = [
            'brandId'=>(string)$s['brand_id'],
            'redirectUrl'=>$redirect,
            'data'=>[
                'loggedUser'=>['document'=>['identification'=>$buyer_cpf,'rel'=>'CPF']],
                'creditor'=>[
                    'cpfCnpj'=>$tax_id,
                    'personType'=>strlen($tax_id) === 14 ? 'PESSOA_JURIDICA' : 'PESSOA_NATURAL',
                    'name'=>$name,
                ],
                'payment'=>[
                    'type'=>'PIX',
                    'amount'=>number_format($amount_cents / 100, 2, '.', ''),
                    'currency'=>'BRL',
                    'date'=>wp_date('Y-m-d', time(), new DateTimeZone('America/Sao_Paulo')),
                    'details'=>[
                        'localInstrument'=>'DICT',
                        'proxy'=>$pix_key,
                        'creditorAccount'=>[
                            'accountType'=>$account_type,'ispb'=>$ispb,'issuer'=>$issuer,'number'=>$number,
                        ],
                    ],
                ],
            ],
        ];
        $created = self::request('POST', '/baas/v1/open/itp/payment-initiation', $payload);
        if (is_wp_error($created)) { return $created; }
        $id = sanitize_text_field((string)($created['id'] ?? ''));
        $url = esc_url_raw((string)($created['authorizationUrl'] ?? ''));
        if (!$id || !$url || wp_parse_url($url, PHP_URL_SCHEME) !== 'https') {
            return new WP_Error('wpie_celcoin_bad_initiation', 'A Celcoin não retornou uma URL de autorização válida.');
        }
        $query = [];
        parse_str((string)wp_parse_url($url, PHP_URL_QUERY), $query);
        $state = sanitize_text_field((string)($query['state'] ?? ''));
        if (!$state) { return new WP_Error('wpie_celcoin_missing_state', 'A URL da Celcoin não contém o state de correlação esperado.'); }
        update_post_meta($order_id, '_wpie_payment_provider', 'celcoin_itp');
        update_post_meta($order_id, '_wpie_celcoin_itp_id', $id);
        update_post_meta($order_id, '_wpie_celcoin_state_hash', hash('sha256', $state));
        update_post_meta($order_id, '_wpie_celcoin_amount_cents', $amount_cents);
        update_post_meta($order_id, '_wpie_celcoin_creditor_document_hash', hash('sha256', $tax_id));
        set_transient('wpie_celcoin_state_' . hash('sha256', $state), ['order_id'=>$order_id,'itp_id'=>$id], 10 * MINUTE_IN_SECONDS);
        return $url;
    }

    public static function process_callback(WP_REST_Request $request) {
        $code = sanitize_text_field((string)$request->get_param('code'));
        $id_token = sanitize_text_field((string)$request->get_param('id_token'));
        $state = sanitize_text_field((string)$request->get_param('state'));
        $error = sanitize_key((string)$request->get_param('error'));
        if ($error) { return new WP_Error('wpie_celcoin_consent_denied', 'O comprador recusou ou não concluiu a autorização bancária.', ['status'=>409]); }
        if (!$code || !$id_token || !$state) { return new WP_Error('wpie_celcoin_callback_invalid', 'Callback Open Finance incompleto.', ['status'=>400]); }
        $key = 'wpie_celcoin_state_' . hash('sha256', $state);
        $correlation = get_transient($key);
        if (!is_array($correlation) || empty($correlation['order_id']) || empty($correlation['itp_id'])) {
            return new WP_Error('wpie_celcoin_state_expired', 'A autorização expirou ou não corresponde a um pedido ativo.', ['status'=>410]);
        }
        $order_id = absint($correlation['order_id']);
        if (!hash_equals((string)get_post_meta($order_id, '_wpie_celcoin_state_hash', true), hash('sha256', $state)) ||
            get_post_meta($order_id, '_wpie_order_status', true) !== 'pending') {
            return new WP_Error('wpie_celcoin_order_invalid', 'Pedido não está mais pendente ou o state não corresponde.', ['status'=>409]);
        }
        $result = self::request('POST', '/baas/v1/open/itp/payment-initiation/callback', ['code'=>$code,'id_token'=>$id_token,'state'=>$state]);
        if (is_wp_error($result)) { return $result; }
        if (empty($result['id']) || !hash_equals((string)$correlation['itp_id'], (string)$result['id'])) { return new WP_Error('wpie_celcoin_callback_mismatch', 'A Celcoin retornou uma iniciação diferente da associada ao pedido.', ['status'=>409]); }
        $callback_url = (string)($result['url'] ?? '');
        if ($callback_url === '') { return new WP_Error('wpie_celcoin_callback_empty', 'A Celcoin não retornou a URL de confirmação esperada.', ['status'=>502]); }
        $callback_query = [];
        parse_str((string)wp_parse_url($callback_url, PHP_URL_QUERY), $callback_query);
        if (!empty($callback_query['error'])) {
            return new WP_Error('wpie_celcoin_consent_denied', 'A instituição financeira recusou a autorização.', ['status'=>409]);
        }
        update_post_meta($order_id, '_wpie_celcoin_consent_processed', 1);
        update_post_meta($order_id, '_wpie_celcoin_callback_at', time());
        delete_transient($key);
        wp_schedule_single_event(time() + 5, 'wpie_celcoin_poll_order', [$order_id]);
        return rest_ensure_response(['received'=>true,'status'=>'processing','message'=>'Autorização recebida. Aguardando liquidação Pix.']);
    }

    public static function get_payment(string $itp_id) {
        return self::request('GET', '/baas/v1/open/itp/payment-initiation/' . rawurlencode($itp_id));
    }

    public static function valid_webhook(WP_REST_Request $request): bool {
        $secret = self::credential('webhook_secret');
        $signature = (string)$request->get_header('x-celcoin-signature');
        if (!$secret || !$signature) { return false; }
        $expected = 'sha256=' . hash_hmac('sha256', $request->get_body(), $secret);
        return hash_equals($expected, $signature);
    }
}
