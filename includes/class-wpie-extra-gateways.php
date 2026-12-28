<?php
if (!defined('ABSPATH')) { exit; }

/**
 * Additional real payment adapters.
 * These providers settle to the organizer's own merchant account; none of
 * these adapters claims automatic marketplace split unless the provider's
 * PSP/marketplace contract and split API are explicitly configured.
 */
final class WPIE_Extra_Gateways {
    private static function profile(int $user_id, string $provider, int $event_id = 0): array {
        $profiles = get_user_meta($user_id, '_wpie_receiver_profiles', true);
        $profile = is_array($profiles) && is_array($profiles[$provider] ?? null) ? $profiles[$provider] : [];
        if ($event_id > 0) {
            $event_profiles = get_post_meta($event_id, '_wpie_receiver_profiles', true);
            if (is_array($event_profiles) && is_array($event_profiles[$provider] ?? null)) {
                $profile = array_merge($profile, array_filter($event_profiles[$provider], static fn($value) => $value !== '' && $value !== null));
            }
        }
        return $profile;
    }

    private static function secret(string $value): string {
        return WPIE_Celcoin_ITP::decrypt($value);
    }

    private static function ready(string $provider): bool {
        $all = get_option('wpie_gateway_admin', []);
        $p = is_array($all) ? ($all[$provider] ?? []) : [];
        return !empty($p['enabled']) && !empty($p['commercial_approved']) && !empty($p['technical_approved']);
    }

    private static function request(string $method, string $url, array $headers = [], ?array $payload = null) {
        $args = ['method'=>$method, 'timeout'=>25, 'redirection'=>0, 'headers'=>array_merge(['Accept'=>'application/json'], $headers)];
        if ($payload !== null) {
            $args['headers']['Content-Type'] = 'application/json';
            $args['body'] = wp_json_encode($payload);
        }
        $response = wp_remote_request($url, $args);
        if (is_wp_error($response)) { return $response; }
        $status = (int)wp_remote_retrieve_response_code($response);
        $body = json_decode(wp_remote_retrieve_body($response), true);
        if ($status < 200 || $status >= 300 || !is_array($body)) {
            return new WP_Error('wpie_provider_api_error', 'O provedor recusou a operação ou retornou uma resposta inválida.', ['status'=>$status]);
        }
        return $body;
    }

    private static function picpay_token(array $profile) {
        $client_id = self::secret((string)($profile['picpay_client_id'] ?? ''));
        $client_secret = self::secret((string)($profile['picpay_client_secret'] ?? ''));
        if (!$client_id || !$client_secret) { return new WP_Error('wpie_picpay_credentials', 'O organizador precisa cadastrar as credenciais PicPay Empresas.'); }
        $cache_key = 'wpie_picpay_token_' . hash('sha256', $client_id);
        $cached = get_transient($cache_key);
        if (is_string($cached) && $cached !== '') { $cached_token = self::secret($cached); if ($cached_token !== '') { return $cached_token; } }
        $token = self::request('POST', 'https://api.picpay.com/oauth2/token', [], [
            'grant_type'=>'client_credentials', 'client_id'=>$client_id, 'client_secret'=>$client_secret,
        ]);
        if (is_wp_error($token) || empty($token['access_token'])) {
            return is_wp_error($token) ? $token : new WP_Error('wpie_picpay_auth', 'Não foi possível autenticar no PicPay.');
        }
        set_transient($cache_key, WPIE_Celcoin_ITP::encrypt((string)$token['access_token']), max(60, absint($token['expires_in'] ?? 300)-30));
        return (string)$token['access_token'];
    }

    public static function create(int $order_id, string $provider, WP_Post $event, int $amount_cents) {
        if (!in_array($provider, ['picpay','infinitepay','stone'], true) || !self::ready($provider)) {
            return new WP_Error('wpie_provider_disabled', 'Este provedor não está habilitado pelo administrador ou ainda não concluiu credenciamento e homologação.');
        }
        $user_id = (int)$event->post_author;
        $profile = self::profile($user_id, $provider, (int)$event->ID);
        $user = get_userdata((int)get_post_field('post_author', $order_id));
        $order_nsu = 'WPIE-' . $order_id;
        $return_url = add_query_arg(['wpie_payment_return'=>$provider,'wpie_order'=>$order_id], get_permalink($event));
        $callback_url = rest_url('wpie/v1/' . $provider . '-webhook');
        if (in_array($provider, ['picpay','infinitepay'], true) && wp_parse_url($callback_url, PHP_URL_SCHEME) !== 'https') {
            return new WP_Error('wpie_gateway_https_required', 'O site precisa estar configurado com HTTPS público para receber notificações seguras do provedor.');
        }

        if ($provider === 'picpay') {
            $cpf = preg_replace('/\D+/', '', (string)($_POST['buyer_cpf'] ?? ''));
            if (strlen($cpf) !== 11) { return new WP_Error('wpie_picpay_cpf', 'Informe o CPF do comprador para pagar com PicPay.'); }
            $token = self::picpay_token($profile);
            if (is_wp_error($token)) { return $token; }
            $name = trim((string)($user ? $user->display_name : 'Comprador'));
            $parts = preg_split('/\s+/', $name, 2);
            $payload = [
                'referenceId'=>$order_nsu,
                'callbackUrl'=>$callback_url,
                'returnUrl'=>$return_url,
                'leaveUrl'=>$return_url,
                'value'=>round($amount_cents/100, 2),
                'expiresAt'=>gmdate('Y-m-d\TH:i:sP', time()+30*MINUTE_IN_SECONDS),
                'purchaseMode'=>'online',
                'buyer'=>[
                    'firstName'=>sanitize_text_field($parts[0] ?? 'Comprador'),
                    'lastName'=>sanitize_text_field($parts[1] ?? ''),
                    'document'=>substr($cpf,0,3).'.'.substr($cpf,3,3).'.'.substr($cpf,6,3).'-'.substr($cpf,9,2),
                    'email'=>$user ? sanitize_email($user->user_email) : '',
                ],
                'autoCapture'=>true,
            ];
            $created = self::request('POST', 'https://api.picpay.com/ecommerce/v2/payments', ['Authorization'=>'Bearer '.$token], $payload);
            if (is_wp_error($created) || empty($created['paymentUrl'])) {
                return is_wp_error($created) ? $created : new WP_Error('wpie_picpay_checkout', 'O PicPay não retornou a URL de pagamento.');
            }
            update_post_meta($order_id, '_wpie_payment_provider', 'picpay');
            update_post_meta($order_id, '_wpie_picpay_reference', $order_nsu);
            update_post_meta($order_id, '_wpie_picpay_user_id', $user_id);
            update_post_meta($order_id, '_wpie_picpay_seller_token_hash', hash('sha256', self::secret((string)($profile['picpay_seller_token'] ?? ''))));
            return esc_url_raw((string)$created['paymentUrl']);
        }

        if ($provider === 'infinitepay') {
            $handle = sanitize_text_field(self::secret((string)($profile['infinitepay_handle'] ?? '')));
            $api_key = self::secret((string)($profile['infinitepay_api_key'] ?? ''));
            if (!$api_key) { return new WP_Error('wpie_infinitepay_credentials', 'Cadastre a API Key da InfinitePay. Ela é necessária para limitar o link a um único pagamento e configurar sua expiração.'); }
            if ($amount_cents < 100) { return new WP_Error('wpie_infinitepay_minimum', 'A InfinitePay exige pagamento mínimo de R$ 1,00.'); }
            $items = (array)get_post_meta($order_id, '_wpie_items', true);
            $line_items = [];
            foreach ($items as $item) {
                $regular_qty = max(0, (int)$item['quantity'] - (int)($item['discounted_quantity'] ?? 0));
                if ($regular_qty) { $line_items[] = ['quantity'=>$regular_qty,'price'=>(int)$item['unit_face_cents']+(int)$item['unit_fee_cents'],'description'=>sanitize_text_field($item['name'])]; }
                $discount_qty = (int)($item['discounted_quantity'] ?? 0);
                if ($discount_qty) { $line_items[] = ['quantity'=>$discount_qty,'price'=>(int)$item['discounted_unit_face_cents']+(int)$item['discounted_unit_fee_cents'],'description'=>sanitize_text_field($item['name'].' (desconto)')]; }
            }
            $payload = ['items'=>$line_items,'order_nsu'=>$order_nsu,'redirect_url'=>$return_url,'webhook_url'=>$callback_url,
                'options'=>['single_payment'=>true,'valid_until'=>gmdate('c',time()+30*MINUTE_IN_SECONDS),'payment_methods_enabled'=>['credit_card','pix']]];
            if ($handle) { $payload['handle'] = ltrim($handle, chr(36)); }
            $headers = ['X-Api-Key'=>$api_key];
            $created = self::request('POST', 'https://api.checkout.infinitepay.io/links', $headers, $payload);
            if (is_wp_error($created)) { return $created; }
            $checkout = (string)($created['url'] ?? $created['checkout_url'] ?? $created['link'] ?? '');
            if (!$checkout || wp_parse_url($checkout, PHP_URL_SCHEME) !== 'https') {
                return new WP_Error('wpie_infinitepay_checkout', 'A InfinitePay não retornou uma URL HTTPS de checkout reconhecida.');
            }
            update_post_meta($order_id, '_wpie_payment_provider', 'infinitepay');
            update_post_meta($order_id, '_wpie_infinitepay_order_nsu', $order_nsu);
            update_post_meta($order_id, '_wpie_infinitepay_user_id', $user_id);
            update_post_meta($order_id, '_wpie_infinitepay_handle_enc', (string)($profile['infinitepay_handle'] ?? ''));
            return esc_url_raw($checkout);
        }

        $secret_key = self::secret((string)($profile['stone_secret_key'] ?? ''));
        if (!$secret_key) { return new WP_Error('wpie_stone_credentials', 'Cadastre a Secret Key Stone/Pagar.me do organizador na aba Recebimentos.'); }
        $customer_name = trim((string)($user ? $user->display_name : 'Comprador'));
        $email = $user ? sanitize_email($user->user_email) : 'comprador@example.invalid';
        $items = (array)get_post_meta($order_id, '_wpie_items', true);
        $stone_items = [];
        foreach ($items as $item) {
            $qty = max(1, (int)$item['quantity']);
            $unit = (int)$item['unit_face_cents'] + (int)$item['unit_fee_cents'];
            $discount_qty = max(0, (int)($item['discounted_quantity'] ?? 0));
            $regular_qty = max(0, $qty - $discount_qty);
            if ($regular_qty) { $stone_items[] = ['amount'=>$unit,'description'=>sanitize_text_field($item['name']),'quantity'=>$regular_qty]; }
            if ($discount_qty) {
                $discount_unit = (int)($item['discounted_unit_face_cents'] ?? $item['unit_face_cents']) + (int)($item['discounted_unit_fee_cents'] ?? $item['unit_fee_cents']);
                $stone_items[] = ['amount'=>$discount_unit,'description'=>sanitize_text_field($item['name'].' (desconto)'),'quantity'=>$discount_qty];
            }
        }
        $basic = base64_encode($secret_key . ':');
        $stone_base = strpos($secret_key, 'sk_test_') === 0 ? 'https://sdx.api.stone.com.br/core/v5' : 'https://api.stone.com.br/core/v5';
        $created = self::request('POST', $stone_base . '/orders', [
            'Authorization'=>'Basic '.$basic,
            'Idempotency-Key'=>'wpie-order-'.$order_id,
            'User-Agent'=>'WP-Ingresso-Eventos/0.8.0',
        ], [
            'code'=>$order_nsu,
            'customer'=>['name'=>$customer_name,'email'=>$email],
            'items'=>$stone_items,
            'payments'=>[['payment_method'=>'pix','pix'=>['expires_in'=>1800]]],
        ]);
        if (is_wp_error($created) || empty($created['id'])) {
            return is_wp_error($created) ? $created : new WP_Error('wpie_stone_checkout', 'A Stone não retornou o identificador do pedido.');
        }
        $charge = is_array($created['charges'][0] ?? null) ? $created['charges'][0] : [];
        $transaction = is_array($charge['last_transaction'] ?? null) ? $charge['last_transaction'] : [];
        $qr = (string)($transaction['qr_code'] ?? '');
        if (!$qr) { return new WP_Error('wpie_stone_pix_missing', 'A Stone não retornou o QR Code Pix.'); }
        update_post_meta($order_id, '_wpie_payment_provider', 'stone');
        update_post_meta($order_id, '_wpie_stone_order_id', sanitize_text_field((string)$created['id']));
        if (!empty($charge['id'])) { update_post_meta($order_id, '_wpie_stone_charge_id', sanitize_text_field((string)$charge['id'])); }
        update_post_meta($order_id, '_wpie_stone_user_id', $user_id);
        update_post_meta($order_id, '_wpie_stone_qr_code', $qr);
        update_post_meta($order_id, '_wpie_stone_order_code', $order_nsu);
        wp_schedule_single_event(time()+10, 'wpie_stone_poll_order', [$order_id]);
        return add_query_arg(['wpie_stone_order'=>$order_id], get_permalink($event));
    }

    public static function verify_infinitepay(int $order_id, array $notification) {
        $user_id = absint(get_post_meta($order_id, '_wpie_infinitepay_user_id', true));
        $profile = self::profile($user_id, 'infinitepay', (int)get_post_meta($order_id, '_wpie_event_id', true));
        $handle = ltrim(self::secret((string)($profile['infinitepay_handle'] ?? '')), '$');
        $api_key = self::secret((string)($profile['infinitepay_api_key'] ?? ''));
        $order_nsu = (string)get_post_meta($order_id, '_wpie_infinitepay_order_nsu', true);
        $transaction_nsu = sanitize_text_field((string)($notification['transaction_nsu'] ?? ''));
        $slug = sanitize_text_field((string)($notification['invoice_slug'] ?? $notification['slug'] ?? ''));
        if (!$order_nsu || (string)($notification['order_nsu'] ?? '') !== $order_nsu || !$transaction_nsu || !$slug || !$api_key) {
            return new WP_Error('wpie_infinitepay_notification_invalid', 'Notificação InfinitePay incompleta ou não vinculada ao pedido.');
        }
        $payload = ['order_nsu'=>$order_nsu,'transaction_nsu'=>$transaction_nsu,'slug'=>$slug];
        if ($handle) { $payload['handle'] = $handle; }
        $headers = ['X-Api-Key'=>$api_key];
        $checked = self::request('POST', 'https://api.checkout.infinitepay.io/payment_check', $headers, $payload);
        if (is_wp_error($checked)) { return $checked; }
        $expected = (int)get_post_meta($order_id, '_wpie_total_cents', true);
        if (empty($checked['success']) || empty($checked['paid']) || (int)($checked['amount'] ?? 0) !== $expected) {
            return new WP_Error('wpie_infinitepay_unconfirmed', 'A consulta oficial da InfinitePay não confirmou valor e pagamento deste pedido.');
        }
        update_post_meta($order_id, '_wpie_infinitepay_transaction_nsu', $transaction_nsu);
        update_post_meta($order_id, '_wpie_infinitepay_invoice_slug', $slug);
        return $checked;
    }

    public static function picpay_status(int $order_id) {
        $user_id = absint(get_post_meta($order_id, '_wpie_picpay_user_id', true));
        $profile = self::profile($user_id, 'picpay', (int)get_post_meta($order_id, '_wpie_event_id', true));
        $token = self::picpay_token($profile);
        if (is_wp_error($token)) { return $token; }
        $reference = (string)get_post_meta($order_id, '_wpie_picpay_reference', true);
        if (!$reference) { return new WP_Error('wpie_picpay_reference', 'Referência PicPay ausente.'); }
        return self::request('GET', 'https://api.picpay.com/ecommerce/v2/payments/'.rawurlencode($reference).'/status', ['Authorization'=>'Bearer '.$token]);
    }

    public static function stone_status(int $order_id) {
        $user_id = absint(get_post_meta($order_id, '_wpie_stone_user_id', true));
        $profile = self::profile($user_id, 'stone', (int)get_post_meta($order_id, '_wpie_event_id', true));
        $secret_key = self::secret((string)($profile['stone_secret_key'] ?? ''));
        $stone_id = (string)get_post_meta($order_id, '_wpie_stone_order_id', true);
        if (!$secret_key || !$stone_id) { return new WP_Error('wpie_stone_reference', 'Credenciais ou referência Stone ausentes.'); }
        $stone_base = strpos($secret_key, 'sk_test_') === 0 ? 'https://sdx.api.stone.com.br/core/v5' : 'https://api.stone.com.br/core/v5';
        return self::request('GET', $stone_base.'/orders/'.rawurlencode($stone_id), ['Authorization'=>'Basic '.base64_encode($secret_key.':')]);
    }
}
); }
            $headers = ['X-Api-Key'=>$api_key];
            $created = self::request('POST', 'https://api.checkout.infinitepay.io/links', $headers, $payload);
            if (is_wp_error($created)) { return $created; }
            $checkout = (string)($created['url'] ?? $created['checkout_url'] ?? $created['link'] ?? '');
            if (!$checkout || wp_parse_url($checkout, PHP_URL_SCHEME) !== 'https') {
                return new WP_Error('wpie_infinitepay_checkout', 'A InfinitePay não retornou uma URL HTTPS de checkout reconhecida.');
            }
            update_post_meta($order_id, '_wpie_payment_provider', 'infinitepay');
            update_post_meta($order_id, '_wpie_infinitepay_order_nsu', $order_nsu);
            update_post_meta($order_id, '_wpie_infinitepay_user_id', $user_id);
            update_post_meta($order_id, '_wpie_infinitepay_handle_enc', (string)($profile['infinitepay_handle'] ?? ''));
            return esc_url_raw($checkout);
        }

        $secret_key = self::secret((string)($profile['stone_secret_key'] ?? ''));
        if (!$secret_key) { return new WP_Error('wpie_stone_credentials', 'Cadastre a Secret Key Stone/Pagar.me do organizador na aba Recebimentos.'); }
        $customer_name = trim((string)($user ? $user->display_name : 'Comprador'));
        $email = $user ? sanitize_email($user->user_email) : 'comprador@example.invalid';
        $items = (array)get_post_meta($order_id, '_wpie_items', true);
        $stone_items = [];
        foreach ($items as $item) {
            $qty = max(1, (int)$item['quantity']);
            $unit = (int)$item['unit_face_cents'] + (int)$item['unit_fee_cents'];
            $discount_qty = max(0, (int)($item['discounted_quantity'] ?? 0));
            $regular_qty = max(0, $qty - $discount_qty);
            if ($regular_qty) { $stone_items[] = ['amount'=>$unit,'description'=>sanitize_text_field($item['name']),'quantity'=>$regular_qty]; }
            if ($discount_qty) {
                $discount_unit = (int)($item['discounted_unit_face_cents'] ?? $item['unit_face_cents']) + (int)($item['discounted_unit_fee_cents'] ?? $item['unit_fee_cents']);
                $stone_items[] = ['amount'=>$discount_unit,'description'=>sanitize_text_field($item['name'].' (desconto)'),'quantity'=>$discount_qty];
            }
        }
        $basic = base64_encode($secret_key . ':');
        $stone_base = strpos($secret_key, 'sk_test_') === 0 ? 'https://sdx.api.stone.com.br/core/v5' : 'https://api.stone.com.br/core/v5';
        $created = self::request('POST', $stone_base . '/orders', [
            'Authorization'=>'Basic '.$basic,
            'Idempotency-Key'=>'wpie-order-'.$order_id,
            'User-Agent'=>'WP-Ingresso-Eventos/0.8.0',
        ], [
            'code'=>$order_nsu,
            'customer'=>['name'=>$customer_name,'email'=>$email],
            'items'=>$stone_items,
            'payments'=>[['payment_method'=>'pix','pix'=>['expires_in'=>1800]]],
        ]);
        if (is_wp_error($created) || empty($created['id'])) {
            return is_wp_error($created) ? $created : new WP_Error('wpie_stone_checkout', 'A Stone não retornou o identificador do pedido.');
        }
        $charge = is_array($created['charges'][0] ?? null) ? $created['charges'][0] : [];
        $transaction = is_array($charge['last_transaction'] ?? null) ? $charge['last_transaction'] : [];
        $qr = (string)($transaction['qr_code'] ?? '');
        if (!$qr) { return new WP_Error('wpie_stone_pix_missing', 'A Stone não retornou o QR Code Pix.'); }
        update_post_meta($order_id, '_wpie_payment_provider', 'stone');
        update_post_meta($order_id, '_wpie_stone_order_id', sanitize_text_field((string)$created['id']));
        if (!empty($charge['id'])) { update_post_meta($order_id, '_wpie_stone_charge_id', sanitize_text_field((string)$charge['id'])); }
        update_post_meta($order_id, '_wpie_stone_user_id', $user_id);
        update_post_meta($order_id, '_wpie_stone_qr_code', $qr);
        update_post_meta($order_id, '_wpie_stone_order_code', $order_nsu);
        wp_schedule_single_event(time()+10, 'wpie_stone_poll_order', [$order_id]);
        return add_query_arg(['wpie_stone_order'=>$order_id], get_permalink($event));
    }

    public static function verify_infinitepay(int $order_id, array $notification) {
        $user_id = absint(get_post_meta($order_id, '_wpie_infinitepay_user_id', true));
        $profile = self::profile($user_id, 'infinitepay', (int)get_post_meta($order_id, '_wpie_event_id', true));
        $handle = ltrim(self::secret((string)($profile['infinitepay_handle'] ?? '')), '$');
        $api_key = self::secret((string)($profile['infinitepay_api_key'] ?? ''));
        $order_nsu = (string)get_post_meta($order_id, '_wpie_infinitepay_order_nsu', true);
        $transaction_nsu = sanitize_text_field((string)($notification['transaction_nsu'] ?? ''));
        $slug = sanitize_text_field((string)($notification['invoice_slug'] ?? $notification['slug'] ?? ''));
        if (!$order_nsu || (string)($notification['order_nsu'] ?? '') !== $order_nsu || !$transaction_nsu || !$slug || (!$handle && !$api_key)) {
            return new WP_Error('wpie_infinitepay_notification_invalid', 'Notificação InfinitePay incompleta ou não vinculada ao pedido.');
        }
        $payload = ['order_nsu'=>$order_nsu,'transaction_nsu'=>$transaction_nsu,'slug'=>$slug];
        if ($handle) { $payload['handle'] = $handle; }
        $headers = $api_key ? ['X-Api-Key'=>$api_key] : [];
        $checked = self::request('POST', 'https://api.checkout.infinitepay.io/payment_check', $headers, $payload);
        if (is_wp_error($checked)) { return $checked; }
        $expected = (int)get_post_meta($order_id, '_wpie_total_cents', true);
        if (empty($checked['success']) || empty($checked['paid']) || (int)($checked['amount'] ?? 0) !== $expected) {
            return new WP_Error('wpie_infinitepay_unconfirmed', 'A consulta oficial da InfinitePay não confirmou valor e pagamento deste pedido.');
        }
        update_post_meta($order_id, '_wpie_infinitepay_transaction_nsu', $transaction_nsu);
        update_post_meta($order_id, '_wpie_infinitepay_invoice_slug', $slug);
        return $checked;
    }

    public static function picpay_status(int $order_id) {
        $user_id = absint(get_post_meta($order_id, '_wpie_picpay_user_id', true));
        $profile = self::profile($user_id, 'picpay', (int)get_post_meta($order_id, '_wpie_event_id', true));
        $token = self::picpay_token($profile);
        if (is_wp_error($token)) { return $token; }
        $reference = (string)get_post_meta($order_id, '_wpie_picpay_reference', true);
        if (!$reference) { return new WP_Error('wpie_picpay_reference', 'Referência PicPay ausente.'); }
        return self::request('GET', 'https://api.picpay.com/ecommerce/v2/payments/'.rawurlencode($reference).'/status', ['Authorization'=>'Bearer '.$token]);
    }

    public static function stone_status(int $order_id) {
        $user_id = absint(get_post_meta($order_id, '_wpie_stone_user_id', true));
        $profile = self::profile($user_id, 'stone', (int)get_post_meta($order_id, '_wpie_event_id', true));
        $secret_key = self::secret((string)($profile['stone_secret_key'] ?? ''));
        $stone_id = (string)get_post_meta($order_id, '_wpie_stone_order_id', true);
        if (!$secret_key || !$stone_id) { return new WP_Error('wpie_stone_reference', 'Credenciais ou referência Stone ausentes.'); }
        $stone_base = strpos($secret_key, 'sk_test_') === 0 ? 'https://sdx.api.stone.com.br/core/v5' : 'https://api.stone.com.br/core/v5';
        return self::request('GET', $stone_base.'/orders/'.rawurlencode($stone_id), ['Authorization'=>'Basic '.base64_encode($secret_key.':')]);
    }
}
); }
            $headers = ['X-Api-Key'=>$api_key];
            $created = self::request('POST', 'https://api.checkout.infinitepay.io/links', $headers, $payload);
            if (is_wp_error($created)) { return $created; }
            $checkout = (string)($created['url'] ?? $created['checkout_url'] ?? $created['link'] ?? '');
            if (!$checkout || wp_parse_url($checkout, PHP_URL_SCHEME) !== 'https') {
                return new WP_Error('wpie_infinitepay_checkout', 'A InfinitePay não retornou uma URL HTTPS de checkout reconhecida.');
            }
            update_post_meta($order_id, '_wpie_payment_provider', 'infinitepay');
            update_post_meta($order_id, '_wpie_infinitepay_order_nsu', $order_nsu);
            update_post_meta($order_id, '_wpie_infinitepay_user_id', $user_id);
            update_post_meta($order_id, '_wpie_infinitepay_handle_enc', (string)($profile['infinitepay_handle'] ?? ''));
            return esc_url_raw($checkout);
        }

        $secret_key = self::secret((string)($profile['stone_secret_key'] ?? ''));
        if (!$secret_key) { return new WP_Error('wpie_stone_credentials', 'Cadastre a Secret Key Stone/Pagar.me do organizador na aba Recebimentos.'); }
        $customer_name = trim((string)($user ? $user->display_name : 'Comprador'));
        $email = $user ? sanitize_email($user->user_email) : 'comprador@example.invalid';
        $items = (array)get_post_meta($order_id, '_wpie_items', true);
        $stone_items = [];
        foreach ($items as $item) {
            $qty = max(1, (int)$item['quantity']);
            $unit = (int)$item['unit_face_cents'] + (int)$item['unit_fee_cents'];
            $discount_qty = max(0, (int)($item['discounted_quantity'] ?? 0));
            $regular_qty = max(0, $qty - $discount_qty);
            if ($regular_qty) { $stone_items[] = ['amount'=>$unit,'description'=>sanitize_text_field($item['name']),'quantity'=>$regular_qty]; }
            if ($discount_qty) {
                $discount_unit = (int)($item['discounted_unit_face_cents'] ?? $item['unit_face_cents']) + (int)($item['discounted_unit_fee_cents'] ?? $item['unit_fee_cents']);
                $stone_items[] = ['amount'=>$discount_unit,'description'=>sanitize_text_field($item['name'].' (desconto)'),'quantity'=>$discount_qty];
            }
        }
        $basic = base64_encode($secret_key . ':');
        $stone_base = strpos($secret_key, 'sk_test_') === 0 ? 'https://sdx.api.stone.com.br/core/v5' : 'https://api.stone.com.br/core/v5';
        $created = self::request('POST', $stone_base . '/orders', [
            'Authorization'=>'Basic '.$basic,
            'Idempotency-Key'=>'wpie-order-'.$order_id,
            'User-Agent'=>'WP-Ingresso-Eventos/0.8.0',
        ], [
            'code'=>$order_nsu,
            'customer'=>['name'=>$customer_name,'email'=>$email],
            'items'=>$stone_items,
            'payments'=>[['payment_method'=>'pix','pix'=>['expires_in'=>1800]]],
        ]);
        if (is_wp_error($created) || empty($created['id'])) {
            return is_wp_error($created) ? $created : new WP_Error('wpie_stone_checkout', 'A Stone não retornou o identificador do pedido.');
        }
        $charge = is_array($created['charges'][0] ?? null) ? $created['charges'][0] : [];
        $transaction = is_array($charge['last_transaction'] ?? null) ? $charge['last_transaction'] : [];
        $qr = (string)($transaction['qr_code'] ?? '');
        if (!$qr) { return new WP_Error('wpie_stone_pix_missing', 'A Stone não retornou o QR Code Pix.'); }
        update_post_meta($order_id, '_wpie_payment_provider', 'stone');
        update_post_meta($order_id, '_wpie_stone_order_id', sanitize_text_field((string)$created['id']));
        if (!empty($charge['id'])) { update_post_meta($order_id, '_wpie_stone_charge_id', sanitize_text_field((string)$charge['id'])); }
        update_post_meta($order_id, '_wpie_stone_user_id', $user_id);
        update_post_meta($order_id, '_wpie_stone_qr_code', $qr);
        update_post_meta($order_id, '_wpie_stone_order_code', $order_nsu);
        wp_schedule_single_event(time()+10, 'wpie_stone_poll_order', [$order_id]);
        return add_query_arg(['wpie_stone_order'=>$order_id], get_permalink($event));
    }

    public static function verify_infinitepay(int $order_id, array $notification) {
        $user_id = absint(get_post_meta($order_id, '_wpie_infinitepay_user_id', true));
        $profile = self::profile($user_id, 'infinitepay', (int)get_post_meta($order_id, '_wpie_event_id', true));
        $handle = ltrim(self::secret((string)($profile['infinitepay_handle'] ?? '')), '$');
        $api_key = self::secret((string)($profile['infinitepay_api_key'] ?? ''));
        $order_nsu = (string)get_post_meta($order_id, '_wpie_infinitepay_order_nsu', true);
        $transaction_nsu = sanitize_text_field((string)($notification['transaction_nsu'] ?? ''));
        $slug = sanitize_text_field((string)($notification['invoice_slug'] ?? $notification['slug'] ?? ''));
        if (!$order_nsu || (string)($notification['order_nsu'] ?? '') !== $order_nsu || !$transaction_nsu || !$slug || !$api_key) {
            return new WP_Error('wpie_infinitepay_notification_invalid', 'Notificação InfinitePay incompleta ou não vinculada ao pedido.');
        }
        $payload = ['order_nsu'=>$order_nsu,'transaction_nsu'=>$transaction_nsu,'slug'=>$slug];
        if ($handle) { $payload['handle'] = $handle; }
        $headers = ['X-Api-Key'=>$api_key];
        $checked = self::request('POST', 'https://api.checkout.infinitepay.io/payment_check', $headers, $payload);
        if (is_wp_error($checked)) { return $checked; }
        $expected = (int)get_post_meta($order_id, '_wpie_total_cents', true);
        if (empty($checked['success']) || empty($checked['paid']) || (int)($checked['amount'] ?? 0) !== $expected) {
            return new WP_Error('wpie_infinitepay_unconfirmed', 'A consulta oficial da InfinitePay não confirmou valor e pagamento deste pedido.');
        }
        update_post_meta($order_id, '_wpie_infinitepay_transaction_nsu', $transaction_nsu);
        update_post_meta($order_id, '_wpie_infinitepay_invoice_slug', $slug);
        return $checked;
    }

    public static function picpay_status(int $order_id) {
        $user_id = absint(get_post_meta($order_id, '_wpie_picpay_user_id', true));
        $profile = self::profile($user_id, 'picpay', (int)get_post_meta($order_id, '_wpie_event_id', true));
        $token = self::picpay_token($profile);
        if (is_wp_error($token)) { return $token; }
        $reference = (string)get_post_meta($order_id, '_wpie_picpay_reference', true);
        if (!$reference) { return new WP_Error('wpie_picpay_reference', 'Referência PicPay ausente.'); }
        return self::request('GET', 'https://api.picpay.com/ecommerce/v2/payments/'.rawurlencode($reference).'/status', ['Authorization'=>'Bearer '.$token]);
    }

    public static function stone_status(int $order_id) {
        $user_id = absint(get_post_meta($order_id, '_wpie_stone_user_id', true));
        $profile = self::profile($user_id, 'stone', (int)get_post_meta($order_id, '_wpie_event_id', true));
        $secret_key = self::secret((string)($profile['stone_secret_key'] ?? ''));
        $stone_id = (string)get_post_meta($order_id, '_wpie_stone_order_id', true);
        if (!$secret_key || !$stone_id) { return new WP_Error('wpie_stone_reference', 'Credenciais ou referência Stone ausentes.'); }
        $stone_base = strpos($secret_key, 'sk_test_') === 0 ? 'https://sdx.api.stone.com.br/core/v5' : 'https://api.stone.com.br/core/v5';
        return self::request('GET', $stone_base.'/orders/'.rawurlencode($stone_id), ['Authorization'=>'Basic '.base64_encode($secret_key.':')]);
    }
}
); }
            $headers = ['X-Api-Key'=>$api_key];
            $created = self::request('POST', 'https://api.checkout.infinitepay.io/links', $headers, $payload);
            if (is_wp_error($created)) { return $created; }
            $checkout = (string)($created['url'] ?? $created['checkout_url'] ?? $created['link'] ?? '');
            if (!$checkout || wp_parse_url($checkout, PHP_URL_SCHEME) !== 'https') {
                return new WP_Error('wpie_infinitepay_checkout', 'A InfinitePay não retornou uma URL HTTPS de checkout reconhecida.');
            }
            update_post_meta($order_id, '_wpie_payment_provider', 'infinitepay');
            update_post_meta($order_id, '_wpie_infinitepay_order_nsu', $order_nsu);
            update_post_meta($order_id, '_wpie_infinitepay_user_id', $user_id);
            update_post_meta($order_id, '_wpie_infinitepay_handle_enc', (string)($profile['infinitepay_handle'] ?? ''));
            return esc_url_raw($checkout);
        }

        $secret_key = self::secret((string)($profile['stone_secret_key'] ?? ''));
        if (!$secret_key) { return new WP_Error('wpie_stone_credentials', 'Cadastre a Secret Key Stone/Pagar.me do organizador na aba Recebimentos.'); }
        $customer_name = trim((string)($user ? $user->display_name : 'Comprador'));
        $email = $user ? sanitize_email($user->user_email) : 'comprador@example.invalid';
        $items = (array)get_post_meta($order_id, '_wpie_items', true);
        $stone_items = [];
        foreach ($items as $item) {
            $qty = max(1, (int)$item['quantity']);
            $unit = (int)$item['unit_face_cents'] + (int)$item['unit_fee_cents'];
            $discount_qty = max(0, (int)($item['discounted_quantity'] ?? 0));
            $regular_qty = max(0, $qty - $discount_qty);
            if ($regular_qty) { $stone_items[] = ['amount'=>$unit,'description'=>sanitize_text_field($item['name']),'quantity'=>$regular_qty]; }
            if ($discount_qty) {
                $discount_unit = (int)($item['discounted_unit_face_cents'] ?? $item['unit_face_cents']) + (int)($item['discounted_unit_fee_cents'] ?? $item['unit_fee_cents']);
                $stone_items[] = ['amount'=>$discount_unit,'description'=>sanitize_text_field($item['name'].' (desconto)'),'quantity'=>$discount_qty];
            }
        }
        $basic = base64_encode($secret_key . ':');
        $stone_base = strpos($secret_key, 'sk_test_') === 0 ? 'https://sdx.api.stone.com.br/core/v5' : 'https://api.stone.com.br/core/v5';
        $created = self::request('POST', $stone_base . '/orders', [
            'Authorization'=>'Basic '.$basic,
            'Idempotency-Key'=>'wpie-order-'.$order_id,
            'User-Agent'=>'WP-Ingresso-Eventos/0.8.0',
        ], [
            'code'=>$order_nsu,
            'customer'=>['name'=>$customer_name,'email'=>$email],
            'items'=>$stone_items,
            'payments'=>[['payment_method'=>'pix','pix'=>['expires_in'=>1800]]],
        ]);
        if (is_wp_error($created) || empty($created['id'])) {
            return is_wp_error($created) ? $created : new WP_Error('wpie_stone_checkout', 'A Stone não retornou o identificador do pedido.');
        }
        $charge = is_array($created['charges'][0] ?? null) ? $created['charges'][0] : [];
        $transaction = is_array($charge['last_transaction'] ?? null) ? $charge['last_transaction'] : [];
        $qr = (string)($transaction['qr_code'] ?? '');
        if (!$qr) { return new WP_Error('wpie_stone_pix_missing', 'A Stone não retornou o QR Code Pix.'); }
        update_post_meta($order_id, '_wpie_payment_provider', 'stone');
        update_post_meta($order_id, '_wpie_stone_order_id', sanitize_text_field((string)$created['id']));
        if (!empty($charge['id'])) { update_post_meta($order_id, '_wpie_stone_charge_id', sanitize_text_field((string)$charge['id'])); }
        update_post_meta($order_id, '_wpie_stone_user_id', $user_id);
        update_post_meta($order_id, '_wpie_stone_qr_code', $qr);
        update_post_meta($order_id, '_wpie_stone_order_code', $order_nsu);
        wp_schedule_single_event(time()+10, 'wpie_stone_poll_order', [$order_id]);
        return add_query_arg(['wpie_stone_order'=>$order_id], get_permalink($event));
    }

    public static function verify_infinitepay(int $order_id, array $notification) {
        $user_id = absint(get_post_meta($order_id, '_wpie_infinitepay_user_id', true));
        $profile = self::profile($user_id, 'infinitepay', (int)get_post_meta($order_id, '_wpie_event_id', true));
        $handle = ltrim(self::secret((string)($profile['infinitepay_handle'] ?? '')), '$');
        $api_key = self::secret((string)($profile['infinitepay_api_key'] ?? ''));
        $order_nsu = (string)get_post_meta($order_id, '_wpie_infinitepay_order_nsu', true);
        $transaction_nsu = sanitize_text_field((string)($notification['transaction_nsu'] ?? ''));
        $slug = sanitize_text_field((string)($notification['invoice_slug'] ?? $notification['slug'] ?? ''));
        if (!$order_nsu || (string)($notification['order_nsu'] ?? '') !== $order_nsu || !$transaction_nsu || !$slug || (!$handle && !$api_key)) {
            return new WP_Error('wpie_infinitepay_notification_invalid', 'Notificação InfinitePay incompleta ou não vinculada ao pedido.');
        }
        $payload = ['order_nsu'=>$order_nsu,'transaction_nsu'=>$transaction_nsu,'slug'=>$slug];
        if ($handle) { $payload['handle'] = $handle; }
        $headers = $api_key ? ['X-Api-Key'=>$api_key] : [];
        $checked = self::request('POST', 'https://api.checkout.infinitepay.io/payment_check', $headers, $payload);
        if (is_wp_error($checked)) { return $checked; }
        $expected = (int)get_post_meta($order_id, '_wpie_total_cents', true);
        if (empty($checked['success']) || empty($checked['paid']) || (int)($checked['amount'] ?? 0) !== $expected) {
            return new WP_Error('wpie_infinitepay_unconfirmed', 'A consulta oficial da InfinitePay não confirmou valor e pagamento deste pedido.');
        }
        update_post_meta($order_id, '_wpie_infinitepay_transaction_nsu', $transaction_nsu);
        update_post_meta($order_id, '_wpie_infinitepay_invoice_slug', $slug);
        return $checked;
    }

    public static function picpay_status(int $order_id) {
        $user_id = absint(get_post_meta($order_id, '_wpie_picpay_user_id', true));
        $profile = self::profile($user_id, 'picpay', (int)get_post_meta($order_id, '_wpie_event_id', true));
        $token = self::picpay_token($profile);
        if (is_wp_error($token)) { return $token; }
        $reference = (string)get_post_meta($order_id, '_wpie_picpay_reference', true);
        if (!$reference) { return new WP_Error('wpie_picpay_reference', 'Referência PicPay ausente.'); }
        return self::request('GET', 'https://api.picpay.com/ecommerce/v2/payments/'.rawurlencode($reference).'/status', ['Authorization'=>'Bearer '.$token]);
    }

    public static function stone_status(int $order_id) {
        $user_id = absint(get_post_meta($order_id, '_wpie_stone_user_id', true));
        $profile = self::profile($user_id, 'stone', (int)get_post_meta($order_id, '_wpie_event_id', true));
        $secret_key = self::secret((string)($profile['stone_secret_key'] ?? ''));
        $stone_id = (string)get_post_meta($order_id, '_wpie_stone_order_id', true);
        if (!$secret_key || !$stone_id) { return new WP_Error('wpie_stone_reference', 'Credenciais ou referência Stone ausentes.'); }
        $stone_base = strpos($secret_key, 'sk_test_') === 0 ? 'https://sdx.api.stone.com.br/core/v5' : 'https://api.stone.com.br/core/v5';
        return self::request('GET', $stone_base.'/orders/'.rawurlencode($stone_id), ['Authorization'=>'Basic '.base64_encode($secret_key.':')]);
    }
}
