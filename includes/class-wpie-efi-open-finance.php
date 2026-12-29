<?php
if (!defined('ABSPATH')) { exit; }

/**
 * Efí Open Finance immediate Pix initiation.
 *
 * Uses the platform's Efí ITP application credentials (OAuth2 + mTLS) and the
 * organizer's Pix key as the payment beneficiary. The API redirects the payer
 * to their selected institution; settlement is verified against Efí's API.
 */
final class WPIE_Efi_Open_Finance {
    private const OPTION_KEY = 'wpie_open_finance_partners';
    private const PARTNER_KEY = 'efi_bank';
    private const TOKEN_PREFIX = 'wpie_efi_of_token_';

    private static function settings(): array {
        $all = get_option(self::OPTION_KEY, []);
        return is_array($all) && is_array($all[self::PARTNER_KEY] ?? null) ? $all[self::PARTNER_KEY] : [];
    }

    private static function credential(string $field): string {
        $settings = self::settings();
        return WPIE_Celcoin_ITP::decrypt((string)($settings[$field] ?? ''));
    }

    private static function base_url(): string {
        return (self::settings()['environment'] ?? 'sandbox') === 'production'
            ? 'https://openfinance.api.efipay.com.br'
            : 'https://openfinance-h.api.efipay.com.br';
    }

    public static function configured(): bool {
        $s = self::settings();
        return !empty($s['configuration_enabled']) && !empty($s['contracted']) &&
            !empty($s['technical_reviewed']) && !empty($s['client_id']) &&
            !empty($s['client_secret']) && !empty($s['certificate']) &&
            !empty($s['private_key']) && !empty($s['webhook_secret']) &&
            function_exists('openssl_decrypt') && function_exists('openssl_encrypt');
    }

    /**
     * WordPress HTTP API does not expose client-certificate/private-key options.
     * Use cURL with strict TLS verification, falling back to PHP HTTPS streams.
     */
    private static function mtls_transport(string $method, string $url, array $headers, ?string $body, string $cert_path, string $key_path, string $password) {
        $header_lines = [];
        foreach ($headers as $name => $value) { $header_lines[] = $name . ': ' . $value; }
        if (function_exists('curl_init')) {
            $handle = curl_init($url);
            $options = [
                CURLOPT_RETURNTRANSFER=>true,
                CURLOPT_HEADER=>false,
                CURLOPT_CUSTOMREQUEST=>strtoupper($method),
                CURLOPT_HTTPHEADER=>$header_lines,
                CURLOPT_CONNECTTIMEOUT=>10,
                CURLOPT_TIMEOUT=>25,
                CURLOPT_SSL_VERIFYPEER=>true,
                CURLOPT_SSL_VERIFYHOST=>2,
                CURLOPT_SSLCERT=>$cert_path,
                CURLOPT_SSLCERTTYPE=>'PEM',
                CURLOPT_SSLKEY=>$key_path,
                CURLOPT_SSLKEYTYPE=>'PEM',
            ];
            if ($password !== '') {\n                if (defined('CURLOPT_SSLCERTPASSWD')) { $options[CURLOPT_SSLCERTPASSWD] = $password; }\n                if (defined('CURLOPT_SSLKEYPASSWD')) { $options[CURLOPT_SSLKEYPASSWD] = $password; }\n            }
            if ($body !== null) { $options[CURLOPT_POSTFIELDS] = $body; }
            curl_setopt_array($handle, $options);
            $response_body = curl_exec($handle);
            $status = (int)curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
            $error = curl_error($handle);
            curl_close($handle);
            if ($response_body === false) {
                return new WP_Error('wpie_efi_of_transport', 'Falha na conexão mTLS com a Efí: ' . sanitize_text_field($error));
            }
            return ['status'=>$status, 'body'=>(string)$response_body];
        }

        $host = (string)wp_parse_url($url, PHP_URL_HOST);
        $ssl = [
            'verify_peer'=>true,
            'verify_peer_name'=>true,
            'allow_self_signed'=>false,
            'local_cert'=>$cert_path,
            'local_pk'=>$key_path,
            'SNI_enabled'=>true,
            'peer_name'=>$host,
        ];
        if ($password !== '') { $ssl['passphrase'] = $password; }
        $context = stream_context_create([
            'ssl'=>$ssl,
            'http'=>[
                'method'=>strtoupper($method),
                'header'=>implode("\r\n", $header_lines),
                'content'=>$body ?? '',
                'timeout'=>25,
                'ignore_errors'=>true,
            ],
        ]);
        $response_body = @file_get_contents($url, false, $context);
        $response_headers = $http_response_header ?? [];
        $status = 0;
        if (isset($response_headers[0]) && preg_match('/\\s(\\d{3})\\s/', $response_headers[0], $matches)) {
            $status = (int)$matches[1];
        }
        if ($response_body === false && $status === 0) {
            return new WP_Error('wpie_efi_of_transport', 'Falha na conexão HTTPS/mTLS com a Efí.');
        }
        return ['status'=>$status, 'body'=>(string)$response_body];
    }

    /**
     * Make an Efí mTLS request. Certificate and private key are decrypted only
     * for the duration of the request and written to private temporary files.
     */
    private static function request(string $method, string $path, ?array $payload = null, bool $authenticated = true, array $extra_headers = []) {
        if (!self::configured()) {
            return new WP_Error('wpie_efi_of_not_configured', 'A aplicação Efí Open Finance não está credenciada, configurada e revisada.');
        }
        $certificate = self::credential('certificate');
        $private_key = self::credential('private_key');
        $password = self::credential('certificate_password');
        if (strpos($certificate, 'BEGIN CERTIFICATE') === false || strpos($private_key, 'PRIVATE KEY') === false) {
            return new WP_Error('wpie_efi_of_certificate_invalid', 'Certificado e chave privada PEM da Efí não estão válidos.');
        }
        $cert_path = tempnam(sys_get_temp_dir(), 'wpie-efi-of-cert-');
        $key_path = tempnam(sys_get_temp_dir(), 'wpie-efi-of-key-');
        if (!$cert_path || !$key_path) {
            if ($cert_path) { @unlink($cert_path); }
            if ($key_path) { @unlink($key_path); }
            return new WP_Error('wpie_efi_of_tempfile', 'Não foi possível preparar o certificado mTLS da Efí.');
        }
        @chmod($cert_path, 0600);
        @chmod($key_path, 0600);
        $response = null;
        try {
            if (file_put_contents($cert_path, $certificate, LOCK_EX) === false ||
                file_put_contents($key_path, $private_key, LOCK_EX) === false) {
                return new WP_Error('wpie_efi_of_certificate_io', 'Não foi possível preparar os arquivos PEM para mTLS.');
            }
            $headers = ['Accept'=>'application/json', 'Content-Type'=>'application/json'];
            if ($authenticated) {
                $token = self::token();
                if (is_wp_error($token)) { return $token; }
                $headers['Authorization'] = 'Bearer ' . $token;
            }
            foreach ($extra_headers as $header_name => $header_value) {
                $headers[sanitize_text_field((string)$header_name)] = sanitize_text_field((string)$header_value);
            }
            $response = self::mtls_transport(strtoupper($method), self::base_url() . $path, $headers,
                $payload !== null ? wp_json_encode($payload) : null, $cert_path, $key_path, $password);
        } finally {
            @unlink($cert_path);
            @unlink($key_path);
            unset($certificate, $private_key, $password);
        }
        if (is_wp_error($response)) { return $response; }
        $status = (int)$response['status'];
        $body = json_decode((string)$response['body'], true);
        if ($status < 200 || $status >= 300 || !is_array($body)) {
            $message = is_array($body) ? (string)($body['mensagem'] ?? $body['message'] ?? $body['nome'] ?? 'A API Efí Open Finance recusou a requisição.') : 'Resposta inválida da API Efí Open Finance.';
            return new WP_Error('wpie_efi_of_api', $message, ['status'=>$status]);
        }
        return $body;
    }

    private static function token() {
        $settings = self::settings();
        $client_id = self::credential('client_id');
        $client_secret = self::credential('client_secret');
        if (!$client_id || !$client_secret) {
            return new WP_Error('wpie_efi_of_credentials', 'Informe Client ID e Client Secret da aplicação Efí Open Finance.');
        }
        $cache_key = self::TOKEN_PREFIX . md5(self::base_url() . $client_id);
        $cached = get_transient($cache_key);
        if (is_array($cached) && !empty($cached['token'])) { return (string)$cached['token']; }

        // OAuth token endpoint is also protected by the same client certificate.
        $certificate = self::credential('certificate');
        $private_key = self::credential('private_key');
        $password = self::credential('certificate_password');
        $cert_path = tempnam(sys_get_temp_dir(), 'wpie-efi-of-cert-');
        $key_path = tempnam(sys_get_temp_dir(), 'wpie-efi-of-key-');
        if (!$cert_path || !$key_path) {
            if ($cert_path) { @unlink($cert_path); }
            if ($key_path) { @unlink($key_path); }
            return new WP_Error('wpie_efi_of_tempfile', 'Não foi possível preparar o certificado mTLS da Efí.');
        }
        @chmod($cert_path, 0600); @chmod($key_path, 0600);
        try {
            if (file_put_contents($cert_path, $certificate, LOCK_EX) === false ||
                file_put_contents($key_path, $private_key, LOCK_EX) === false) {
                return new WP_Error('wpie_efi_of_certificate_io', 'Não foi possível preparar os arquivos PEM para mTLS.');
            }
            $response = self::mtls_transport('POST', self::base_url() . '/v1/oauth/token', [
                'Authorization'=>'Basic ' . base64_encode($client_id . ':' . $client_secret),
                'Accept'=>'application/json', 'Content-Type'=>'application/json',
            ], wp_json_encode(['grant_type'=>'client_credentials']), $cert_path, $key_path, $password);
        } finally {
            @unlink($cert_path); @unlink($key_path);
            unset($certificate, $private_key, $password, $client_secret);
        }
        if (is_wp_error($response)) { return $response; }
        $status = (int)$response['status'];
        $body = json_decode((string)$response['body'], true);
        if ($status < 200 || $status >= 300 || empty($body['access_token'])) {
            return new WP_Error('wpie_efi_of_auth', 'A autenticação OAuth2/mTLS na Efí falhou. Confira credenciais, certificado e escopos.');
        }
        $ttl = max(60, absint($body['expires_in'] ?? 3600) - 90);
        set_transient($cache_key, ['token'=>(string)$body['access_token']], $ttl);
        return (string)$body['access_token'];
    }

    private static function configure_urls() {
        $cache_key = 'wpie_efi_of_urls_' . md5(self::base_url() . rest_url('wpie/v1/efi-of-return') . rest_url('wpie/v1/efi-of-webhook'));
        if (get_transient($cache_key)) { return true; }
        $secret = self::credential('webhook_secret');
        $result = self::request('PUT', '/v1/config', [
            'redirectURL'=>rest_url('wpie/v1/efi-of-return'),
            'webhookURL'=>rest_url('wpie/v1/efi-of-webhook'),
            'webhookSecurity'=>['type'=>'hmac','hash'=>$secret],
            'processPayment'=>'async',
        ]);
        if (is_wp_error($result)) { return $result; }
        set_transient($cache_key, 1, 6 * HOUR_IN_SECONDS);
        return true;
    }

    public static function participants(): array {
        if (!self::configured()) { return []; }
        $cache_key = 'wpie_efi_of_participants_' . md5(self::base_url());
        $cached = get_transient($cache_key);
        if (is_array($cached)) { return $cached; }
        $result = self::request('GET', '/v1/participantes?organizacao=false&modalidade=pagamentos');
        if (is_wp_error($result) || !is_array($result['participantes'] ?? null)) { return []; }
        $items = [];
        foreach ($result['participantes'] as $participant) {
            $id = sanitize_text_field((string)($participant['identificador'] ?? ''));
            $name = sanitize_text_field((string)($participant['nome'] ?? ''));
            if ($id !== '' && $name !== '') { $items[] = ['id'=>$id, 'name'=>$name]; }
        }
        set_transient($cache_key, $items, 6 * HOUR_IN_SECONDS);
        return $items;
    }

    public static function create_payment(int $order_id, string $buyer_cpf, string $participant_id, array $receiver, int $amount_cents) {
        if (!self::configured()) { return new WP_Error('wpie_efi_of_not_ready', 'Efí Open Finance ainda não está habilitada pelo administrador.'); }
        $buyer_cpf = preg_replace('/\D+/', '', $buyer_cpf);
        $participant_id = sanitize_text_field($participant_id);
        $pix_key = trim((string)($receiver['efi_of_pix_key'] ?? ''));
        $recipient_name = trim((string)($receiver['efi_of_name'] ?? ''));
        $recipient_document = preg_replace('/\D+/', '', (string)($receiver['efi_of_document'] ?? ''));
        if (strlen($buyer_cpf) !== 11 || !$participant_id || !$pix_key || !$recipient_name || !in_array(strlen($recipient_document), [11,14], true) || $amount_cents < 1) {
            return new WP_Error('wpie_efi_of_receiver_data', 'Informe CPF do comprador, banco do pagador e dados válidos da chave Pix e titular recebedor.');
        }
        $known = array_column(self::participants(), 'id');
        if (!$known || !in_array($participant_id, $known, true)) {
            return new WP_Error('wpie_efi_of_participant', 'Instituição pagadora inválida ou lista de participantes indisponível. Atualize a página e tente novamente.');
        }
        $urls = self::configure_urls();
        if (is_wp_error($urls)) { return $urls; }
        $id_proprio = 'wpie-order-' . $order_id;
        $payload = [
            'pagador'=>[
                'idParticipante'=>$participant_id,
                'cpf'=>$buyer_cpf,
            ],
            'favorecido'=>['chave'=>$pix_key],
            'pagamento'=>[
                'valor'=>number_format($amount_cents / 100, 2, '.', ''),
                'infoPagador'=>'Ingressos evento - pedido ' . $order_id,
                'idProprio'=>$id_proprio,
            ],
        ];
        $idempotency = substr(hash('sha256', 'wpie-efi-open-finance-order-' . $order_id), 0, 36);
        $created = self::request('POST', '/v1/pagamentos/pix', $payload, true, ['x-idempotency-key'=>$idempotency]);
        if (is_wp_error($created)) { return $created; }
        $payment_id = sanitize_text_field((string)($created['identificadorPagamento'] ?? ''));
        $redirect = esc_url_raw((string)($created['redirectURI'] ?? ''));
        if (!$payment_id || !$redirect || wp_parse_url($redirect, PHP_URL_SCHEME) !== 'https') {
            return new WP_Error('wpie_efi_of_bad_initiation', 'A Efí não retornou identificador e URL HTTPS de autorização válidos.');
        }
        update_post_meta($order_id, '_wpie_payment_provider', 'efi_open_finance');
        update_post_meta($order_id, '_wpie_efi_of_payment_id', $payment_id);
        update_post_meta($order_id, '_wpie_efi_of_id_proprio', $id_proprio);
        update_post_meta($order_id, '_wpie_efi_of_amount_cents', $amount_cents);
        update_post_meta($order_id, '_wpie_efi_of_created_at', current_time('mysql', true));
        update_post_meta($order_id, '_wpie_efi_of_environment', self::settings()['environment'] ?? 'sandbox');
        return $redirect;
    }

    public static function find_order_by_payment_id(string $payment_id): int {
        $ids = get_posts([
            'post_type'=>'wpie_order', 'post_status'=>'publish', 'numberposts'=>1, 'fields'=>'ids',
            'meta_key'=>'_wpie_efi_of_payment_id', 'meta_value'=>$payment_id,
        ]);
        return $ids ? (int)$ids[0] : 0;
    }

    public static function find_order_by_own_id(string $own_id): int {
        $ids = get_posts([
            'post_type'=>'wpie_order', 'post_status'=>'publish', 'numberposts'=>1, 'fields'=>'ids',
            'meta_key'=>'_wpie_efi_of_id_proprio', 'meta_value'=>$own_id,
        ]);
        return $ids ? (int)$ids[0] : 0;
    }

    public static function callback(WP_REST_Request $request) {
        $payment_id = sanitize_text_field((string)$request->get_param('identificadorPagamento'));
        $error = sanitize_text_field((string)$request->get_param('erro'));
        if (!$payment_id) {
            return new WP_Error('wpie_efi_of_callback_invalid', 'Retorno Efí Open Finance sem identificador de pagamento.', ['status'=>400]);
        }
        $order_id = self::find_order_by_payment_id($payment_id);
        if (!$order_id) { return new WP_Error('wpie_efi_of_order_missing', 'Pedido relacionado ao retorno Efí não encontrado.', ['status'=>404]); }
        if ($error !== '') { update_post_meta($order_id, '_wpie_efi_of_return_error', $error); }
        wp_schedule_single_event(time() + 2, 'wpie_efi_of_poll_order', [$order_id]);
        $event_id = absint(get_post_meta($order_id, '_wpie_event_id', true));
        $url = $event_id ? get_permalink($event_id) : home_url('/');
        return wp_safe_redirect(add_query_arg('wpie_efi_of_order', $order_id, $url));
    }

    public static function webhook(WP_REST_Request $request) {
        $secret = self::credential('webhook_secret');
        $received = (string)$request->get_param('hmac');
        if (!$secret || !$received || !hash_equals($secret, $received)) {
            return new WP_Error('wpie_efi_of_webhook_auth', 'Assinatura HMAC do webhook Efí Open Finance inválida.', ['status'=>401]);
        }
        $body = $request->get_json_params();
        $payment_id = sanitize_text_field((string)($body['identificadorPagamento'] ?? ''));
        $own_id = sanitize_text_field((string)($body['idProprio'] ?? ''));
        if (!$payment_id || !$own_id) {
            return new WP_Error('wpie_efi_of_webhook_invalid', 'Webhook Efí Open Finance sem identificadores obrigatórios.', ['status'=>400]);
        }
        $order_id = self::find_order_by_own_id($own_id);
        if (!$order_id || !hash_equals((string)get_post_meta($order_id, '_wpie_efi_of_payment_id', true), $payment_id)) {
            return new WP_Error('wpie_efi_of_order_mismatch', 'Webhook não corresponde ao pedido iniciado.', ['status'=>409]);
        }
        wp_schedule_single_event(time() + 1, 'wpie_efi_of_poll_order', [$order_id]);
        return rest_ensure_response(['received'=>true, 'queued'=>true]);
    }

    public static function payments_for_order(int $order_id) {
        $payment_id = (string)get_post_meta($order_id, '_wpie_efi_of_payment_id', true);
        $own_id = (string)get_post_meta($order_id, '_wpie_efi_of_id_proprio', true);
        $created = (string)get_post_meta($order_id, '_wpie_efi_of_created_at', true);
        if (!$payment_id || !$own_id || !$created) { return new WP_Error('wpie_efi_of_order_data', 'Pedido sem dados de conciliação Efí.'); }
        $date = gmdate('Y-m-d', strtotime($created));
        for ($page = 1; $page <= 10; $page++) {
            $result = self::request('GET', '/v1/pagamentos/pix?inicio=' . rawurlencode($date) . '&fim=' . rawurlencode($date) . '&quantidade=100&pagina=' . $page);
            if (is_wp_error($result)) { return $result; }
            foreach ((array)($result['pagamentos'] ?? []) as $payment) {
                if ((string)($payment['identificadorPagamento'] ?? '') === $payment_id &&
                    (string)($payment['idProprio'] ?? '') === $own_id) {
                    return $payment;
                }
            }
            $total = absint($result['total'] ?? 0);
            $per_page = max(1, absint($result['porPagina'] ?? 100));
            if (!$total || $page * $per_page >= $total || empty($result['pagamentos'])) { break; }
        }
        return new WP_Error('wpie_efi_of_payment_pending', 'Pagamento ainda não consta na consulta de conciliação da Efí.');
    }
}
