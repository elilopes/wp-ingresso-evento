<?php
if (!defined('ABSPATH')) { exit; }

/**
 * Administrative gateway credentials and organizer receiver profiles.
 * Only providers with a completed checkout adapter can be enabled for sales.
 */
final class WPIE_Gateway_Admin {
    private const PROVIDERS = [
        'mercadopago' => 'Mercado Pago',
        'asaas' => 'Asaas',
        'pagbank' => 'PagBank',
        'pagarme' => 'Pagar.me',
        'picpay' => 'PicPay Empresas / Carteira PicPay',
        'infinitepay' => 'InfinitePay',
        'stone' => 'Stone / Pagar.me v5',
        'paypal' => 'PayPal Checkout',
        'ton' => 'Ton (sem API pública de checkout confirmada)',
        'celcoin_itp' => 'Celcoin Open Finance (ITP)',
        'efi_open_finance' => 'Efí Bank — Open Finance (ITP)',
        'efi' => 'Efí Bank — Pix imediato',
        'openpix' => 'OpenPix / Woovi — Pix imediato',
        'trio' => 'Trio — Pix com split multi-organizador',
        'wepayments' => 'WEpayments — Payin/Payout convencional',
    ];
    private const LIVE_ADAPTERS = ['mercadopago','picpay','infinitepay','stone','paypal','efi','openpix','wepayments'];

    public function __construct() {
        add_action('admin_menu', [$this, 'admin_menu'], 30);
        add_action('admin_post_wpie_save_gateway_admin', [$this, 'save_admin']);
        add_action('admin_post_wpie_reconcile_wepayments_payout', [$this, 'reconcile_wepayments_payout']);
        add_action('admin_post_wpie_save_receivers', [$this, 'save_receivers']);
        add_action('admin_post_wpie_save_open_finance', [$this, 'save_open_finance']);
        add_action('admin_post_wpie_save_open_finance_partners', [$this, 'save_open_finance_partners']);
        add_action('admin_post_wpie_admin_mp_connect', [$this, 'start_mp_oauth']);
        add_action('admin_post_wpie_admin_mp_callback', [$this, 'finish_mp_oauth']);
        add_filter('do_shortcode_tag', [$this, 'filter_account_shortcode'], 20, 4);
    }

    private function encrypt(string $value): string {
        if ($value === '' || !function_exists('openssl_encrypt')) { return ''; }
        $key = hash('sha256', wp_salt('auth'), true);
        $iv = random_bytes(12); $tag = '';
        $cipher = openssl_encrypt($value, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
        return $cipher === false ? '' : base64_encode($iv . $tag . $cipher);
    }

    private static function decrypt(string $value): string {
        if ($value === '' || !function_exists('openssl_decrypt')) { return ''; }
        $raw = base64_decode($value, true);
        if ($raw === false || strlen($raw) < 29) { return ''; }
        $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', hash('sha256', wp_salt('auth'), true), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
        return is_string($plain) ? $plain : '';
    }

    public static function partner_credential(string $partner, string $field): string {
        $all = get_option('wpie_open_finance_partners', []);
        $encoded = (string)($all[$partner][$field] ?? '');
        return self::decrypt($encoded);
    }

    public static function platform_credential(string $provider, string $field): string {
        $all = get_option('wpie_gateway_admin', []);
        $encoded = (string)($all[$provider][$field] ?? '');
        if ($encoded === '' || !function_exists('openssl_decrypt')) { return ''; }
        $raw = base64_decode($encoded, true);
        if ($raw === false || strlen($raw) < 29) { return ''; }
        $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', hash('sha256', wp_salt('auth'), true), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
        return is_string($plain) ? $plain : '';
    }

    private function settings(): array {
        $settings = get_option('wpie_gateway_admin', []);
        return is_array($settings) ? $settings : [];
    }

    public function admin_menu(): void {
        add_submenu_page('edit.php?post_type=wpie_event', __('Gateways e recebimentos', 'wp-ingresso-evento'), __('Gateways e recebimentos', 'wp-ingresso-evento'), 'manage_options', 'wpie-gateways', [$this, 'render_admin']);
    }

    public function render_admin(): void {
        if (!current_user_can('manage_options')) { return; }
        $s = $this->settings();
        $fee = get_option('wpie_settings', []);
        echo '<div class="wrap"><h1>' . esc_html__('Gateways, credenciamento e taxa de serviço', 'wp-ingresso-evento') . '</h1>';
        if (isset($_GET['wpie_gateway_saved'])) { echo '<div class="notice notice-success"><p>' . esc_html__('Configurações salvas.', 'wp-ingresso-evento') . '</p></div>'; }
        if (($_GET['wpie_wepayments_webhook'] ?? '') === 'success') { echo '<div class="notice notice-success"><p>' . esc_html__('Webhook WEpayments registrado e conferido pela consulta da API.', 'wp-ingresso-evento') . '</p></div>'; }
        elseif (($_GET['wpie_wepayments_webhook'] ?? '') === 'error') { echo '<div class="notice notice-error"><p>' . esc_html__('Não foi possível registrar/conferir o webhook WEpayments. Verifique HTTPS público, credenciais, segredo e eventos já registrados na conta.', 'wp-ingresso-evento') . '</p></div>'; }
        if (($_GET['wpie_wepayments_reconcile'] ?? '') === 'paid') { echo '<div class="notice notice-success"><p>' . esc_html__('Payout consultado e confirmado como pago pela API WEpayments.', 'wp-ingresso-evento') . '</p></div>'; }
        elseif (($_GET['wpie_wepayments_reconcile'] ?? '') === 'pending') { echo '<div class="notice notice-warning"><p>' . esc_html__('Transferência consultada. O provedor ainda não informa status final pago; o pedido permanece pendente de conciliação.', 'wp-ingresso-evento') . '</p></div>'; }
        elseif (($_GET['wpie_wepayments_reconcile'] ?? '') === 'error') { echo '<div class="notice notice-error"><p>' . esc_html__('Não foi possível conciliar o Payout. Confira o pedido, o ID da transferência e os dados no painel WEpayments; nenhum novo repasse foi criado.', 'wp-ingresso-evento') . '</p></div>'; }
        echo '<p>' . esc_html__('Cadastre as credenciais comerciais e técnicas da plataforma. Segredos são armazenados criptografados no servidor e nunca são exibidos novamente.', 'wp-ingresso-evento') . '</p>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="wpie_save_gateway_admin">';
        wp_nonce_field('wpie_save_gateway_admin');
        echo '<h2>' . esc_html__('Taxa da plataforma', 'wp-ingresso-evento') . '</h2><p><input type="number" min="0" max="100" step="0.01" name="service_fee_value" value="' . esc_attr($fee['service_fee_value'] ?? 0) . '"> ';
        echo '<select name="service_fee_type"><option value="percent" ' . selected($fee['service_fee_type'] ?? 'percent', 'percent', false) . '>% sobre o valor do ingresso/mesa</option><option value="fixed" ' . selected($fee['service_fee_type'] ?? 'percent', 'fixed', false) . '>Valor fixo em reais por unidade</option></select></p>';
        foreach (self::PROVIDERS as $key => $name) {
            if ($key === 'efi_open_finance') { continue; }
            $p = $s[$key] ?? [];
            echo '<details class="wpie-gateway-partner" style="margin:12px 0;border:1px solid #c3c4c7;background:#fff;padding:0 14px;">';
            echo '<summary style="cursor:pointer;padding:14px 0;font-weight:600;">' . esc_html($name) . ' <span style="font-weight:400;color:#646970;">— Exibir/Ocultar</span></summary><div class="wpie-gateway-partner-fields">';
            echo '<p><label><input type="checkbox" name="providers[' . esc_attr($key) . '][commercial_approved]" value="1" ' . checked(!empty($p['commercial_approved']), true, false) . '> Credenciamento comercial aprovado pelo provedor</label></p>';
            echo '<p><label>Ambiente <select name="providers[' . esc_attr($key) . '][environment]"><option value="sandbox" ' . selected($p['environment'] ?? 'sandbox', 'sandbox', false) . '>Sandbox / testes</option><option value="production" ' . selected($p['environment'] ?? 'sandbox', 'production', false) . '>Produção</option></select></label></p>';
            if (in_array($key, ['picpay','infinitepay','stone','paypal','efi'], true)) {
                echo '<p class="description">' . esc_html__('As credenciais de comerciante são cadastradas pelo próprio organizador na aba Recebimentos; aqui o administrador controla somente aprovação comercial, homologação técnica e habilitação global.', 'wp-ingresso-evento') . '</p>';
            } else {
                foreach (['client_id' => 'Client ID / OAuth Client ID', 'client_secret' => 'Client Secret / OAuth Secret', 'api_key' => 'Chave API privada / Access Token', 'webhook_secret' => 'Segredo de assinatura do webhook', 'platform_account_id' => 'ID da conta principal / marketplace'] as $field => $label) {
                    $exists = !empty($p[$field]);
                    echo '<p><label>' . esc_html($label) . '<br><input type="password" autocomplete="new-password" name="providers[' . esc_attr($key) . '][' . esc_attr($field) . ']" value="" class="regular-text" placeholder="' . esc_attr($exists ? 'Credencial salva — deixe vazio para manter' : 'Informe somente se já foi emitida pelo provedor') . '"></label></p>';
                }
            }
            echo '<p><label><input type="checkbox" name="providers[' . esc_attr($key) . '][technical_approved]" value="1" ' . checked(!empty($p['technical_approved']), true, false) . '> Homologação técnica concluída (credenciais, webhook e validação testados)</label></p>';
            if ($key === 'efi') { echo '<p><label><input type="checkbox" name="providers[efi][mtls_configured]" value="1" ' . checked(!empty($p['mtls_configured']), true, false) . '> mTLS do webhook Efí configurado e validado no servidor web/proxy (SSL_CLIENT_VERIFY=SUCCESS)</label></p>'; }
            $adapter = in_array($key, self::LIVE_ADAPTERS, true);
            echo '<p><label><input type="checkbox" name="providers[' . esc_attr($key) . '][enabled]" value="1" ' . checked(!empty($p['enabled']), true, false) . ' ' . disabled(!$adapter, true, false) . '> Habilitar este gateway para novas vendas</label></p>';
            $ready = $adapter && !empty($p['enabled']) && !empty($p['commercial_approved']) && !empty($p['technical_approved']);
            if ($key === 'wepayments') { $ready = $ready && !empty($p['multi_organizer_authorized']) && !empty($p['merchant_model_confirmed']) && !empty($p['wallet_settlement_confirmed']) && !empty($p['webhook_registered']) && !empty($p['api_key']) && !empty($p['webhook_secret']); }
            echo '<p><strong>' . ($adapter ? esc_html__('Adaptador de checkout presente no código', 'wp-ingresso-evento') : esc_html__('Adaptador de checkout ainda não implementado', 'wp-ingresso-evento')) . '</strong> — ';
            echo ($ready ? '<span style="color:green">Gateway habilitado no painel. Execute a homologação ponta a ponta antes de operar em produção.</span>' : '<span style="color:#996800">Não habilitado para vendas até cumprir os requisitos.</span>') . '</p>';
            echo '<p><label><input type="checkbox" disabled ' . checked($ready && $adapter, true, false) . '> Disponível no checkout (controle automático; não pode ser forçado manualmente)</label></p>';
            if ($key === 'wepayments') {
                echo '<p class="description">' . esc_html__('API convencional separada de Open Finance: Payin Pix via POST /v2/payin/payments e Payout Pix via POST /v2/payout/transfers. merchant_id seleciona a conta da transação; não representa split.', 'wp-ingresso-evento') . '</p>';
                foreach (['multi_organizer_authorized'=>'WEpayments autorizou formalmente operação multi-organizador/submerchants','merchant_model_confirmed'=>'Modelo de merchants/submerchants e titularidade das contas recebedoras confirmados','wallet_settlement_confirmed'=>'Titularidade das wallets e regras de liquidação/saque confirmadas','payout_authorized'=>'Payout autorizado contratualmente para repasses'] as $gate => $label) {
                    echo '<p><label><input type="checkbox" name="providers[wepayments][' . esc_attr($gate) . ']" value="1" ' . checked(!empty($p[$gate]), true, false) . '> ' . esc_html($label) . '</label></p>';
                }
                echo '<p class="description">' . esc_html__('Checkout bloqueado até confirmar autorização multi-organizador, modelo de merchants, liquidação das wallets e registro de webhooks HMAC Payin/Payout no parceiro, além de credenciais e homologação. Payout exige autorização específica. Sem split presumido.', 'wp-ingresso-evento') . '</p>';
                echo '<p><strong>Webhook:</strong> <code>' . esc_html(rest_url('wpie/v1/wepayments-webhook')) . '</code><br><span class="description">O plugin registra os eventos Payin e Payout e consulta a API para conferir URL, eventos e segredo HMAC. Exige URL HTTPS pública e API Key com permissão de gerenciamento de webhooks. Salve primeiro as credenciais.</span></p>';
                echo '<p><strong>' . (!empty($p['webhook_registered']) ? esc_html__('Webhook HMAC confirmado pela API', 'wp-ingresso-evento') : esc_html__('Webhook HMAC ainda não confirmado', 'wp-ingresso-evento')) . '</strong></p>';
                echo '<p><button type="submit" class="button button-secondary" name="register_wepayments_webhooks" value="1">' . esc_html__('Registrar / verificar webhooks WEpayments', 'wp-ingresso-evento') . '</button></p>';
            }
            echo '</div></details>';
        }
        echo '<p class="description">' . esc_html__('A aprovação comercial não substitui a homologação técnica. Asaas, PagBank e Pagar.me legado continuam indisponíveis. PicPay, InfinitePay, Stone e PayPal exigem credenciais próprias do organizador e confirmação real por API; a habilitação administrativa não substitui homologação do contrato. Ton permanece indisponível por falta de API pública de checkout documentada.', 'wp-ingresso-evento') . '</p>';
        echo '<hr><h2>' . esc_html__('URLs de notificação dos gateways', 'wp-ingresso-evento') . '</h2>';
        echo '<p>PicPay: o plugin envia o callbackUrl em cada criação de pagamento; o organizador precisa cadastrar o x-seller-token fornecido pelo PicPay na aba Recebimentos.</p>';
        echo '<p>InfinitePay: a webhook_url é enviada automaticamente em cada link de checkout; não é necessário cadastrar uma URL fixa no painel da InfinitePay.</p>';
        echo '<p>Stone/Pagar.me v5: cadastre no painel/API da conta recebedora o webhook HTTPS abaixo. A notificação só agenda uma consulta autenticada à API, nunca confirma o pagamento diretamente.</p>';
        echo '<p><strong>Webhook Stone:</strong> <code>' . esc_html(rest_url('wpie/v1/stone-webhook')) . '</code></p>';
        echo '<p>PayPal: cadastre a URL abaixo no painel de desenvolvedor de cada aplicação do organizador e copie o Webhook ID para Recebimentos. Assine os eventos CHECKOUT.ORDER.APPROVED e PAYMENT.CAPTURE.COMPLETED.</p>';
        echo '<p><strong>Webhook PayPal:</strong> <code>' . esc_html(rest_url('wpie/v1/paypal-webhook')) . '</code></p>';
        echo '<p>Efí Pix: cadastre a URL abaixo como webhook Pix na conta Efí. O servidor precisa validar mTLS do certificado cliente da Efí (SSL_CLIENT_VERIFY=SUCCESS) antes de encaminhar a requisição ao WordPress.</p>';
        echo '<p><strong>Webhook Efí:</strong> <code>' . esc_html(rest_url('wpie/v1/efi-webhook')) . '</code></p>';
        submit_button(__('Salvar configurações de gateways', 'wp-ingresso-evento'));
        echo '</form><hr><h2>Conciliação manual de Payout WEpayments</h2>';
        echo '<p>Use esta ferramenta quando a criação do repasse tiver resultado incerto. Consulte a invoice <code>WPIE-PAYOUT-{ID do pedido}</code> no painel/API WEpayments, obtenha o ID da transferência e informe-o abaixo. A rotina apenas consulta a transferência existente; nunca cria ou repete um Payout.</p>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="wpie_reconcile_wepayments_payout">';
        wp_nonce_field('wpie_reconcile_wepayments_payout');
        echo '<p><label>ID do pedido<br><input type="number" min="1" step="1" name="order_id" required></label></p>';
        echo '<p><label>ID da transferência WEpayments<br><input type="number" min="1" step="1" name="payout_id" required></label></p>';
        submit_button('Consultar e conciliar Payout', 'secondary');
        echo '</form>';
        $pending_payouts = get_posts(['post_type'=>'wpie_order','post_status'=>'publish','numberposts'=>200,'orderby'=>'date','order'=>'DESC','meta_query'=>[['key'=>'_wpie_wepayments_payout_invoice','compare'=>'EXISTS']]]);
        $pending_payout_count = 0;
        echo '<h3>Payouts pendentes ou incertos</h3><p>Pedidos com solicitação de Payout ainda não confirmada como paga. Para solicitações sem ID retornado, localize a invoice no painel WEpayments e informe o ID da transferência. Nenhuma ação nesta lista cria um novo repasse.</p>';
        if ($pending_payouts) {
            echo '<table class="widefat striped"><thead><tr><th>Pedido</th><th>Invoice</th><th>Valor</th><th>Merchant</th><th>Status local</th><th>ID WEpayments</th><th>Conciliação</th></tr></thead><tbody>';
            foreach ($pending_payouts as $payout_order) {
                $oid = (int)$payout_order->ID;
                $payout_status = (string)get_post_meta($oid, '_wpie_wepayments_payout_status', true);
                if ($payout_status === 'paid') { continue; }
                $pending_payout_count++;
                $invoice = (string)get_post_meta($oid, '_wpie_wepayments_payout_invoice', true);
                $amount = (int)get_post_meta($oid, '_wpie_wepayments_payout_amount_cents', true);
                $merchant = (int)get_post_meta($oid, '_wpie_wepayments_payout_merchant_id', true);
                $provider_id = (int)get_post_meta($oid, '_wpie_wepayments_payout_id', true);
                echo '<tr><td>#' . esc_html((string)$oid) . '</td><td><code>' . esc_html($invoice) . '</code></td><td>R$ ' . esc_html(number_format($amount/100, 2, ',', '.')) . '</td><td>' . esc_html((string)$merchant) . '</td><td>' . esc_html($payout_status !== '' ? $payout_status : 'revisão necessária') . '</td><td>' . esc_html($provider_id > 0 ? (string)$provider_id : 'Não informado') . '</td><td>';
                echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="display:flex;gap:6px;align-items:center;flex-wrap:wrap;"><input type="hidden" name="action" value="wpie_reconcile_wepayments_payout">';
                wp_nonce_field('wpie_reconcile_wepayments_payout');
                echo '<input type="hidden" name="order_id" value="' . esc_attr((string)$oid) . '"><input type="number" min="1" step="1" name="payout_id" value="' . esc_attr($provider_id > 0 ? (string)$provider_id : '') . '" placeholder="ID WEpayments" required><button type="submit" class="button button-secondary">Consultar</button></form>';
                echo '</td></tr>';
            }
            echo '</tbody></table>';
        }
        if ($pending_payout_count === 0) echo '<p>Nenhum Payout pendente ou incerto encontrado.</p>';
        echo '<hr><h2>' . esc_html__('Open Finance — iniciação de pagamentos', 'wp-ingresso-evento') . '</h2>';
        echo '<p>' . esc_html__('Parceiro implementado: Celcoin — Open Finance as a Service / Pagamento Instantâneo ITP com redirecionamento. O checkout só é liberado após credenciais, contrato, brandId, URL de retorno registrada e segredo de webhook.', 'wp-ingresso-evento') . '</p>';
        $of = get_option('wpie_open_finance', []); if (!is_array($of)) { $of = []; }
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="wpie_save_open_finance">'; wp_nonce_field('wpie_save_open_finance');
        echo '<details class="wpie-open-finance-partner"><summary><strong>Celcoin — Open Finance ITP</strong><span class="wpie-disclosure-label"></span></summary><div class="wpie-open-finance-fields">';
        echo '<p><label>Ambiente <select name="environment"><option value="sandbox" ' . selected($of['environment'] ?? 'sandbox','sandbox',false) . '>Sandbox</option><option value="production" ' . selected($of['environment'] ?? 'sandbox','production',false) . '>Produção</option></select></label></p>';
        echo '<p><label>Client ID<br><input class="regular-text" type="password" autocomplete="new-password" name="client_id" value="" placeholder="' . esc_attr(!empty($of['client_id']) ? 'Credencial salva — deixe vazio para manter' : 'Client ID Celcoin') . '"></label></p>';
        echo '<p><label>Client Secret<br><input class="regular-text" type="password" autocomplete="new-password" name="client_secret" value="" placeholder="' . esc_attr(!empty($of['client_secret']) ? 'Credencial salva — deixe vazio para manter' : 'Client Secret Celcoin') . '"></label></p>';
        echo '<p><label>Brand ID da instituição detentora<br><input class="regular-text" name="brand_id" value="' . esc_attr($of['brand_id'] ?? '') . '"></label></p>';
        echo '<p><label>Segredo HMAC do webhook<br><input class="regular-text" type="password" autocomplete="new-password" name="webhook_secret" value="" placeholder="' . esc_attr(!empty($of['webhook_secret']) ? 'Segredo salvo — deixe vazio para manter' : 'Segredo emitido/configurado pela Celcoin') . '"></label></p>';
        echo '<p>URL do webhook para cadastrar na Celcoin: <code>' . esc_html(rest_url('wpie/v1/celcoin-itp-webhook')) . '</code></p>';
        echo '<p>URL de retorno OAuth/Open Finance para registrar na Celcoin: <code>' . esc_html(rest_url('wpie/v1/celcoin-itp-callback')) . '</code></p>';
        echo '<p><label><input type="checkbox" name="contracted" value="1" ' . checked(!empty($of['contracted']), true, false) . '> Contrato comercial ITP aprovado</label></p>';
        echo '<p><label><input type="checkbox" name="redirect_registered" value="1" ' . checked(!empty($of['redirect_registered']), true, false) . '> URL de callback registrada e aprovada pela Celcoin</label></p>';
        echo '<p><label><input type="checkbox" name="production_certified" value="1" ' . checked(!empty($of['production_certified']), true, false) . '> Homologação/certificação de produção concluída</label></p>';
        echo '<p><label><input type="checkbox" name="enabled" value="1" ' . checked(!empty($of['enabled']), true, false) . '> Habilitar iniciação Celcoin no checkout</label></p>';
        echo '<p><strong>Distribuição financeira:</strong> a API ITP documentada inicia pagamento para um único recebedor. O plugin registra a taxa da plataforma como valor a receber, mas não executa split automático por esta API. Para reter e distribuir a taxa automaticamente, será necessário contratar e integrar um produto de split/liquidação compatível, com aprovação comercial e técnica do parceiro. Não marque a integração como homologada para split sem esse produto.</p>';
        submit_button(__('Salvar configuração Celcoin Open Finance', 'wp-ingresso-evento')); echo '</form></div></details>';
        $this->render_open_finance_partner_settings();
        $settled_orders = get_posts(['post_type'=>'wpie_order','post_status'=>'publish','numberposts'=>500,'meta_query'=>['relation'=>'AND',['key'=>'_wpie_payment_provider','value'=>'celcoin_itp'],['key'=>'_wpie_order_status','value'=>'paid']]]);
        $fee_due_total = 0;
        echo '<hr><h2>Conciliação de taxa da plataforma — Celcoin ITP</h2>';
        echo '<p>Valores abaixo foram liquidados pelo ITP e estão registrados como taxa da plataforma a receber. O adaptador ITP não executa split; a conciliação/repasse precisa seguir o contrato financeiro da plataforma.</p>';
        if ($settled_orders) {
            echo '<table class="widefat striped"><thead><tr><th>Pedido</th><th>Evento</th><th>Valor do evento</th><th>Taxa da plataforma</th><th>Liquidação</th></tr></thead><tbody>';
            foreach ($settled_orders as $settled_order) {
                $fee_cents = (int)get_post_meta($settled_order->ID, '_wpie_platform_fee_due_cents', true);
                $face_cents = (int)get_post_meta($settled_order->ID, '_wpie_organizer_face_value_cents', true);
                $fee_due_total += $fee_cents;
                echo '<tr><td>#' . esc_html((string)$settled_order->ID) . '</td><td>' . esc_html(get_the_title((int)get_post_meta($settled_order->ID, '_wpie_event_id', true))) . '</td><td>R$ ' . esc_html(number_format($face_cents/100,2,',','.')) . '</td><td>R$ ' . esc_html(number_format($fee_cents/100,2,',','.')) . '</td><td>' . esc_html((string)get_post_meta($settled_order->ID, '_wpie_celcoin_settled_at', true)) . '</td></tr>';
            }
            echo '</tbody><tfoot><tr><th colspan="3">Total de taxa a receber</th><th>R$ ' . esc_html(number_format($fee_due_total/100,2,',','.')) . '</th><th></th></tr></tfoot></table>';
        } else { echo '<p>Nenhum pedido Celcoin liquidado ainda.</p>'; }
        echo '</div>';
    }

    /** Render configurable Open Finance partner credentials. These records do not activate checkout adapters. */
    private function render_open_finance_partner_settings(): void {
        $partners = [
            'efi_bank' => [
                'name' => 'Efí Bank',
                'note' => 'A Efí publica API Open Finance para iniciação Pix, OAuth2 e mTLS. Na aplicação Efí, habilite os escopos gn.opb.participants.read, gn.opb.payment.pix.send, gn.opb.payment.pix.read e gn.opb.config.write para listar bancos, iniciar pagamentos, consultar liquidações e configurar retorno/webhook. O adaptador de iniciação está integrado ao checkout; a liberação depende de credenciais válidas e homologação ponta a ponta.',
                'url' => 'https://dev.efipay.com.br/docs/api-open-finance/credenciais/',
                'base' => 'https://openfinance-h.api.efipay.com.br',
            ],
            'klavi' => [
                'name' => 'Klavi',
                'note' => 'A Klavi publica API específica de iniciação Pix instantânea (distinta da API Conecte de agregação de dados), com autenticação JWT, seleção da instituição, criação da iniciação e consulta de status. Os Termos, itens 4.2 e 8, restringem os serviços comuns ao usuário pagador e vedam intermediação/subiniciação, revenda ou white-label sem autorização expressa. A API permite informar chave Pix do recebedor, mas não documenta split. Exija autorização formal para checkout de terceiro e marketplace multi-organizador, além de confirmação do recebedor, liquidação e eventos antes do adaptador.',
                'url' => 'https://www.klavi.ai/pagamentos-via-open-finance',
                'base' => '',
            ],
            'iniciador' => [
                'name' => 'Iniciador',
                'note' => 'O Iniciador oferece infraestrutura ITP gerenciada e licenciamento sob sua licença, com possibilidade de white-label e migração posterior para licença própria. A página pública descreve o modelo comercial e capacidades, mas não publica os endpoints de integração. Antes do adaptador, exigir contrato para marketplace multi-organizador, autorização white-label, especificação API/SDK, sandbox, fluxo de consentimento e iniciação, callback/webhook com estado final, regras de recebedores/liquidação e política de split. Não há integração de checkout neste plugin.',
                'url' => 'https://iniciador.com.br/infraestrutura/iniciadora-de-pagamentos',
                'base' => '',
            ],
            'wepayout' => [
                'name' => 'WePayOut',
                'note' => 'A documentação pública atual da WEpayments descreve Payin Pix/ boleto/Automático, Payout Pix/TED, onboarding empresarial e hierarquia de merchants. O Payin aceita merchant_id quando há múltiplas contas sob a mesma estrutura; o valor é creditado na wallet do merchant. A documentação consultada não apresenta endpoint específico de iniciação Open Finance ITP nem comprova split automático. Confirmar com o parceiro o produto contratado, subcontas, destino/liquidação, taxas, limites e API ITP antes de implementar.',
                'url' => 'https://docs.wepayout.co/',
                'base' => '',
            ],
            'trio' => [
                'name' => 'Trio',
                'note' => 'Adaptador Pix cash-in V2 implementado. Configure Basic Auth, bank_account_id operacional da plataforma, notification_secret e notification_key. Contrato e autorização para split multi-organizador continuam obrigatórios. O organizador cadastra chave Pix, nome e CPF/CNPJ em Meus dados → Recebimentos; o plugin registra o recebedor e direciona a parcela do ingresso via split fixo. A taxa da plataforma permanece na conta operacional. Homologue no sandbox antes de liberar produção.',
                'url' => 'https://docs.trio.com.br/v2/guides/receivables/cash-in',
                'base' => 'https://api.sandbox.trio.com.br',
            ],
        ];
        $saved = get_option('wpie_open_finance_partners', []);
        if (!is_array($saved)) { $saved = []; }
        echo '<style>
            .wpie-open-finance-partner{margin:14px 0;border:1px solid #c3c4c7;background:#fff}
            .wpie-open-finance-partner>summary{display:flex;align-items:center;justify-content:space-between;gap:12px;padding:13px 16px;cursor:pointer;list-style:none}
            .wpie-open-finance-partner>summary::-webkit-details-marker{display:none}
            .wpie-open-finance-partner>summary:after{content:"";border:solid currentColor;border-width:0 2px 2px 0;padding:4px;transform:rotate(45deg);margin-left:8px}
            .wpie-open-finance-partner[open]>summary:after{transform:rotate(225deg)}
            .wpie-open-finance-partner .wpie-disclosure-label:before{content:"Exibir"}
            .wpie-open-finance-partner[open] .wpie-disclosure-label:before{content:"Ocultar"}
            .wpie-open-finance-fields{padding:0 16px 16px;border-top:1px solid #dcdcde}
            .wpie-open-finance-fields .description{max-width:900px}
        </style>';
        echo '<hr><h2>Outros parceiros de Open Finance (ITP)</h2>';
        echo '<p>Cadastre os dados recebidos de cada parceiro. Efí Bank possui adaptador de iniciação integrado ao checkout, mas só será oferecido ao organizador quando credenciamento, dados do recebedor e homologação estiverem concluídos. Os demais parceiros continuam bloqueados até seus adaptadores serem implementados e homologados.</p>';
        foreach ($partners as $key => $partner) {
            $p = is_array($saved[$key] ?? null) ? $saved[$key] : [];
            echo '<details class="wpie-open-finance-partner"><summary><strong>' . esc_html($partner['name']) . '</strong><span class="wpie-disclosure-label"></span></summary><div class="wpie-open-finance-fields">';
            echo '<p>' . esc_html($partner['note']) . ' <a href="' . esc_url($partner['url']) . '" target="_blank" rel="noopener noreferrer">Documentação / informações do parceiro</a></p>';
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="wpie_save_open_finance_partners"><input type="hidden" name="partner" value="' . esc_attr($key) . '">';
            wp_nonce_field('wpie_save_open_finance_partners_' . $key);
            echo '<p><label>Ambiente <select name="environment"><option value="sandbox" ' . selected($p['environment'] ?? 'sandbox', 'sandbox', false) . '>Sandbox / homologação</option><option value="production" ' . selected($p['environment'] ?? 'sandbox', 'production', false) . '>Produção</option></select></label></p>';
            if ($key === 'efi_bank') {
                echo '<p class="description">Endpoints oficiais fixos por ambiente: homologação <code>https://openfinance-h.api.efipay.com.br</code>; produção <code>https://openfinance.api.efipay.com.br</code>. O plugin seleciona automaticamente a URL conforme o ambiente, sem permitir hosts personalizados.</p>';
                echo '<p><label>Client ID<br><input class="regular-text" type="password" autocomplete="new-password" name="client_id" value="" placeholder="' . esc_attr(!empty($p['client_id']) ? 'Credencial salva — deixe vazio para manter' : 'Client ID da aplicação Efí') . '"></label></p>';
                echo '<p><label>Client Secret<br><input class="regular-text" type="password" autocomplete="new-password" name="client_secret" value="" placeholder="' . esc_attr(!empty($p['client_secret']) ? 'Credencial salva — deixe vazio para manter' : 'Client Secret da aplicação Efí') . '"></label></p>';
                echo '<p><label>Certificado público mTLS (PEM)<br><textarea class="large-text code" rows="5" name="certificate" placeholder="' . esc_attr(!empty($p['certificate']) ? 'Certificado salvo — deixe vazio para manter' : 'Cole o certificado PEM da aplicação Efí') . '"></textarea></label></p>';
                echo '<p><label>Chave privada correspondente (PEM)<br><textarea class="large-text code" rows="5" name="private_key" placeholder="' . esc_attr(!empty($p['private_key']) ? 'Chave privada salva — deixe vazio para manter' : 'Cole a chave privada PEM correspondente ao certificado') . '"></textarea></label></p>';
                echo '<p class="description">Certificado e chave privada são obrigatórios em todas as requisições OAuth/API por mTLS. A chave privada nunca é exibida novamente.</p>';
                echo '<p><label>Senha do certificado (se houver)<br><input class="regular-text" type="password" autocomplete="new-password" name="certificate_password" value="" placeholder="' . esc_attr(!empty($p['certificate_password']) ? 'Senha salva — deixe vazio para manter' : '') . '"></label></p>';
                echo '<p class="description">O plugin registra automaticamente as URLs de retorno e webhook via PUT /v1/config (escopo gn.opb.config.write) antes da primeira iniciação. O webhook usa HMAC conforme a documentação Efí.</p>';
            } else {
                if ($key === 'iniciador') {
                    echo '<p class="description">A URL base não deve ser preenchida por inferência. Será cadastrada somente após o Iniciador entregar a especificação B2B oficial e confirmar os ambientes. Nenhum endpoint público genérico do Open Finance será tratado como endpoint privado do parceiro.</p>';
                } elseif ($key === 'klavi') {
                    echo '<p class="description">Hosts oficiais da API de iniciação: sandbox <code>https://api-sandbox.klavi.ai</code>, testing <code>https://api-testing.klavi.ai</code> e produção <code>https://api.klavi.ai</code>. O plugin não permite host personalizado.</p>';
                    echo '<p><label>Access Key da Klavi<br><input class="regular-text" type="password" autocomplete="new-password" name="client_id" value="" placeholder="' . esc_attr(!empty($p['client_id']) ? 'Access Key salva — deixe vazio para manter' : 'Access Key') . '"></label></p>';
                    echo '<p><label>Secret Key da Klavi<br><input class="regular-text" type="password" autocomplete="new-password" name="client_secret" value="" placeholder="' . esc_attr(!empty($p['client_secret']) ? 'Secret Key salva — deixe vazio para manter' : 'Secret Key') . '"></label></p>';
                } elseif ($key === 'wepayout') {
                    echo '<p class="description">A WEpayments documenta hosts diferentes por produto/versão. Os hosts e rotas definitivos devem ser fixados no adaptador após confirmação formal do parceiro; não informe uma URL arbitrária aqui.</p>';
                } else {
                    echo '<p><label>URL base da API fornecida pelo parceiro (opcional)<br><input class="regular-text" type="url" name="api_base_url" value="' . esc_attr($p['api_base_url'] ?? '') . '" placeholder="https://..."></label></p>';
                    echo '<p><label>Client ID / identificador OAuth<br><input class="regular-text" type="password" autocomplete="new-password" name="client_id" value="" placeholder="' . esc_attr(!empty($p['client_id']) ? 'Credencial salva — deixe vazio para manter' : 'Informado pelo parceiro') . '"></label></p>';
                    echo '<p><label>Client Secret / segredo OAuth<br><input class="regular-text" type="password" autocomplete="new-password" name="client_secret" value="" placeholder="' . esc_attr(!empty($p['client_secret']) ? 'Credencial salva — deixe vazio para manter' : 'Informado pelo parceiro') . '"></label></p>';
                }
            }
            foreach (['api_key'=>'API Key / Access Token','webhook_secret'=>'Segredo do webhook (notification_secret)','notification_key'=>'Chave HMAC do webhook (notification_key)','account_id'=>($key === 'trio' ? 'Trio bank_account_id da conta operacional' : 'ID da conta / recebedor / merchant'),'tenant_id'=>'ID do tenant / aplicação'] as $field=>$label) {
                echo '<p><label>' . esc_html($label) . '<br><input class="regular-text" type="password" autocomplete="new-password" name="' . esc_attr($field) . '" value="" placeholder="' . esc_attr(!empty($p[$field]) ? 'Dado salvo — deixe vazio para manter' : 'Informado pelo parceiro, se aplicável') . '"></label></p>';
            }
            echo '<p><label><input type="checkbox" name="contracted" value="1" ' . checked(!empty($p['contracted']), true, false) . '> Contrato comercial / onboarding aprovado</label></p>';
            if ($key === 'klavi') {
                echo '<fieldset style="border:1px solid #c3c4c7;padding:10px 14px;margin:14px 0"><legend><strong>Checklist Klavi — iniciação Pix em marketplace</strong></legend>';
                echo '<p class="description">A API instantânea pública está documentada; os itens abaixo registram a validação específica do contrato e do fluxo multi-organizador. Marque somente com evidência do parceiro.</p>';
                $klavi_requirements = [
                    'sub_initiation_authorized' => 'Autorização expressa para intermediação/subiniciação ou white-label neste marketplace',
                    'klavi_api_scope_confirmed' => 'Escopo da API instantânea e jornada híbrida/JSR confirmados para checkout de terceiro',
                    'klavi_sandbox_confirmed' => 'Credenciais e homologação sandbox/testes recebidas',
                    'klavi_recipient_model_confirmed' => 'Uso da chave Pix e identificação de cada organizador como recebedor aprovado',
                    'klavi_settlement_confirmed' => 'Destino do crédito, conciliação, taxas e ausência/presença de split formalmente definidos',
                    'klavi_status_events_confirmed' => 'Consulta de status, callbacks/eventos, assinatura e estados finais documentados',
                    'klavi_limits_liability_confirmed' => 'Limites por jornada, devoluções, responsabilidades e política de risco revisados',
                ];
                foreach ($klavi_requirements as $field => $label) {
                    echo '<p><label><input type="checkbox" name="' . esc_attr($field) . '" value="1" ' . checked(!empty($p[$field]), true, false) . '> ' . esc_html($label) . '</label></p>';
                }
                echo '</fieldset>';
            }
            if ($key === 'wepayout') {
                $wepayout_requirements = [
                    'wepayout_contract_marketplace' => 'Contrato autoriza marketplace, cobrança de terceiros e subcontas de organizadores',
                    'wepayout_openfinance_api_confirmed' => 'API B2B específica de iniciação Open Finance (não apenas Pix QR Payin) recebida e validada',
                    'wepayout_merchant_hierarchy_confirmed' => 'Hierarquia merchant/submerchant, parent_id e merchant_id confirmada para cada organizador',
                    'wepayout_payin_settlement_confirmed' => 'Destino do Payin, wallet, titularidade e prazo de liquidação por organizador confirmados',
                    'wepayout_split_fee_confirmed' => 'Split/markup, taxa da plataforma, retenção e repasse autorizados e documentados',
                    'wepayout_payout_rules_confirmed' => 'Payout, devoluções, estornos e reconciliação financeira documentados',
                    'wepayout_webhook_hmac_confirmed' => 'Webhooks de Payin/Payout e assinatura HMAC-SHA256 validados',
                    'wepayout_sandbox_confirmed' => 'Credenciais, contas de teste e homologação ponta a ponta recebidas',
                ];
                echo '<fieldset style="border:1px solid #c3c4c7;padding:10px 14px;margin:14px 0"><legend><strong>Checklist WEpayments — marketplace e Open Finance</strong></legend>';
                echo '<p class="description">A documentação pública já cobre Payin/Payout e onboarding; isso não prova que a API de iniciação Open Finance esteja incluída no contrato. Marque apenas após confirmação documental.</p>';
                foreach ($wepayout_requirements as $field => $label) {
                    echo '<p><label><input type="checkbox" name="' . esc_attr($field) . '" value="1" ' . checked(!empty($p[$field]), true, false) . '> ' . esc_html($label) . '</label></p>';
                }
                echo '</fieldset>';
            }
            if ($key === 'iniciador') {
                echo '<p><label><input type="checkbox" name="white_label_authorized" value="1" ' . checked(!empty($p['white_label_authorized']), true, false) . '> Contrato e autorização white-label para marketplace multi-organizador confirmados pelo Iniciador</label></p>';
                $iniciador_requirements = [
                    'b2b_spec_received' => 'Especificação API/SDK B2B oficial recebida (OpenAPI/Postman e versão)',
                    'license_model_confirmed' => 'Modelo de licença confirmado (licença Iniciador ou licença própria)',
                    'sandbox_access_confirmed' => 'Sandbox, credenciais e procedimento de homologação recebidos',
                    'consent_flow_confirmed' => 'Jornada de consentimento, autorização e retorno do pagador documentada',
                    'recipient_model_confirmed' => 'Cadastro/KYC e identificação de cada organizador recebedor documentados',
                    'settlement_split_confirmed' => 'Liquidação, split, tarifas, devoluções e responsabilidade financeira confirmados',
                    'webhook_contract_confirmed' => 'Callbacks/webhooks, assinatura, consulta e estados finais documentados',
                ];
                echo '<fieldset style="border:1px solid #c3c4c7;padding:10px 14px;margin:14px 0"><legend><strong>Checklist de entrada B2B — Iniciador</strong></legend>';
                echo '<p class="description">Marque somente após receber evidência documental do parceiro. Estes registros não habilitam checkout nem substituem a revisão técnica.</p>';
                foreach ($iniciador_requirements as $field => $label) {
                    echo '<p><label><input type="checkbox" name="' . esc_attr($field) . '" value="1" ' . checked(!empty($p[$field]), true, false) . '> ' . esc_html($label) . '</label></p>';
                }
                echo '</fieldset>';
            }
            if ($key === 'trio') { echo '<p><label><input type="checkbox" name="distribution_channel_approved" value="1" ' . checked(!empty($p['distribution_channel_approved']), true, false) . '> Contrato e autorização da Trio para split multi-organizador aprovados</label></p><p class="description">Não marque sem autorização comercial expressa para este marketplace.</p>'; }
            echo '<p><label><input type="checkbox" name="technical_reviewed" value="1" ' . checked(!empty($p['technical_reviewed']), true, false) . '> Credenciais e documentação recebidas e revisadas</label></p>';
            echo '<p><label><input type="checkbox" name="configuration_enabled" value="1" ' . checked(!empty($p['configuration_enabled']), true, false) . '> Permitir uso deste parceiro no checkout após cumprir todos os requisitos</label></p>';
            $adapter_ready = ($key === 'efi_bank' && class_exists('WPIE_Efi_Open_Finance')) || ($key === 'trio' && class_exists('WPIE_Trio'));
            echo '<p><strong>Estado da integração:</strong> ' . ($adapter_ready ? '<span style="color:#996800">Adaptador implementado; aguardando credenciais válidas, contrato, configuração e homologação real.</span>' : '<span style="color:#996800">Configuração administrativa disponível; adaptador de checkout ainda não implementado/homologado.</span>') . '</p>';
            if ($key === 'klavi') {
                $required_flags = ['sub_initiation_authorized','klavi_api_scope_confirmed','klavi_sandbox_confirmed','klavi_recipient_model_confirmed','klavi_settlement_confirmed','klavi_status_events_confirmed','klavi_limits_liability_confirmed'];
                $completed_flags = count(array_filter($required_flags, static function($field) use ($p) { return !empty($p[$field]); }));
                echo '<p><strong>Checklist Klavi:</strong> ' . esc_html($completed_flags . '/' . count($required_flags) . ' requisitos registrados.') . '</p>';
                echo '<p><strong>Bloqueio de checkout:</strong> não existe adaptador Klavi neste plugin. A API pública de iniciação não autoriza automaticamente subiniciação/white-label; o checkout permanece bloqueado até autorização, implementação e homologação.</p>';
            }
            if ($key === 'wepayout') {
                $required_flags = ['wepayout_contract_marketplace','wepayout_openfinance_api_confirmed','wepayout_merchant_hierarchy_confirmed','wepayout_payin_settlement_confirmed','wepayout_split_fee_confirmed','wepayout_payout_rules_confirmed','wepayout_webhook_hmac_confirmed','wepayout_sandbox_confirmed'];
                $completed_flags = count(array_filter($required_flags, static function($field) use ($p) { return !empty($p[$field]); }));
                echo '<p><strong>Checklist WEpayments:</strong> ' . esc_html($completed_flags . '/' . count($required_flags) . ' requisitos registrados.') . '</p>';
                echo '<p><strong>Bloqueio de checkout Open Finance:</strong> a documentação pública consultada cobre Payin/Payout, mas não apresenta endpoint específico de iniciação ITP. Não existe adaptador WEpayments neste plugin; não confundir Pix QR tradicional com iniciação Open Finance.</p>';
            }
            if ($key === 'iniciador') {
                $required_flags = ['white_label_authorized','b2b_spec_received','license_model_confirmed','sandbox_access_confirmed','consent_flow_confirmed','recipient_model_confirmed','settlement_split_confirmed','webhook_contract_confirmed'];
                $completed_flags = count(array_filter($required_flags, static function($field) use ($p) { return !empty($p[$field]); }));
                echo '<p><strong>Checklist B2B Iniciador:</strong> ' . esc_html($completed_flags . '/' . count($required_flags) . ' requisitos registrados.') . '</p>';
                echo '<p><strong>Bloqueio de checkout:</strong> API B2B privada não fornecida publicamente; não existe adaptador Iniciador nesta versão. Mesmo com o checklist completo, o checkout permanece desabilitado até implementação, revisão de segurança e homologação ponta a ponta.</p>';
            }
            if ($key === 'trio') { echo '<p><strong>Requisito específico Trio:</strong> ' . esc_html(!empty($p['distribution_channel_approved']) ? 'Autorização registrada; ainda exige credenciais, webhook, conta operacional e homologação.' : 'Checkout bloqueado até registrar contrato e autorização do split multi-organizador.') . '</p><p>Webhook: <code>' . esc_html(rest_url('wpie/v1/trio-webhook')) . '</code></p>'; }
            if ($key === 'efi_bank') { echo '<p>URL de retorno: <code>' . esc_html(rest_url('wpie/v1/efi-of-return')) . '</code><br>Webhook HMAC: <code>' . esc_html(rest_url('wpie/v1/efi-of-webhook')) . '</code></p>'; }
            submit_button('Salvar configuração ' . $partner['name']);
            echo '</form></div></details>';
        }
    }

    public function save_open_finance_partners(): void {
        $partner = sanitize_key(wp_unslash($_POST['partner'] ?? ''));
        $allowed = ['efi_bank','klavi','iniciador','wepayout','trio'];
        if (!current_user_can('manage_options') || !in_array($partner, $allowed, true) || !check_admin_referer('wpie_save_open_finance_partners_' . $partner)) {
            wp_die(esc_html__('Acesso não autorizado.', 'wp-ingresso-evento'), 403);
        }
        $all = get_option('wpie_open_finance_partners', []);
        if (!is_array($all)) { $all = []; }
        $old = is_array($all[$partner] ?? null) ? $all[$partner] : [];
        $data = [
            'environment' => (($_POST['environment'] ?? '') === 'production') ? 'production' : 'sandbox',
            'api_base_url' => esc_url_raw(wp_unslash($_POST['api_base_url'] ?? '')),
            'contracted' => !empty($_POST['contracted']) ? 1 : 0,
            'sub_initiation_authorized' => ($partner === 'klavi' && !empty($_POST['sub_initiation_authorized'])) ? 1 : 0,
            'klavi_api_scope_confirmed' => ($partner === 'klavi' && !empty($_POST['klavi_api_scope_confirmed'])) ? 1 : 0,
            'klavi_sandbox_confirmed' => ($partner === 'klavi' && !empty($_POST['klavi_sandbox_confirmed'])) ? 1 : 0,
            'klavi_recipient_model_confirmed' => ($partner === 'klavi' && !empty($_POST['klavi_recipient_model_confirmed'])) ? 1 : 0,
            'klavi_settlement_confirmed' => ($partner === 'klavi' && !empty($_POST['klavi_settlement_confirmed'])) ? 1 : 0,
            'klavi_status_events_confirmed' => ($partner === 'klavi' && !empty($_POST['klavi_status_events_confirmed'])) ? 1 : 0,
            'klavi_limits_liability_confirmed' => ($partner === 'klavi' && !empty($_POST['klavi_limits_liability_confirmed'])) ? 1 : 0,
            'wepayout_contract_marketplace' => ($partner === 'wepayout' && !empty($_POST['wepayout_contract_marketplace'])) ? 1 : 0,
            'wepayout_openfinance_api_confirmed' => ($partner === 'wepayout' && !empty($_POST['wepayout_openfinance_api_confirmed'])) ? 1 : 0,
            'wepayout_merchant_hierarchy_confirmed' => ($partner === 'wepayout' && !empty($_POST['wepayout_merchant_hierarchy_confirmed'])) ? 1 : 0,
            'wepayout_payin_settlement_confirmed' => ($partner === 'wepayout' && !empty($_POST['wepayout_payin_settlement_confirmed'])) ? 1 : 0,
            'wepayout_split_fee_confirmed' => ($partner === 'wepayout' && !empty($_POST['wepayout_split_fee_confirmed'])) ? 1 : 0,
            'wepayout_payout_rules_confirmed' => ($partner === 'wepayout' && !empty($_POST['wepayout_payout_rules_confirmed'])) ? 1 : 0,
            'wepayout_webhook_hmac_confirmed' => ($partner === 'wepayout' && !empty($_POST['wepayout_webhook_hmac_confirmed'])) ? 1 : 0,
            'wepayout_sandbox_confirmed' => ($partner === 'wepayout' && !empty($_POST['wepayout_sandbox_confirmed'])) ? 1 : 0,
            'white_label_authorized' => ($partner === 'iniciador' && !empty($_POST['white_label_authorized'])) ? 1 : 0,
            'b2b_spec_received' => ($partner === 'iniciador' && !empty($_POST['b2b_spec_received'])) ? 1 : 0,
            'license_model_confirmed' => ($partner === 'iniciador' && !empty($_POST['license_model_confirmed'])) ? 1 : 0,
            'sandbox_access_confirmed' => ($partner === 'iniciador' && !empty($_POST['sandbox_access_confirmed'])) ? 1 : 0,
            'consent_flow_confirmed' => ($partner === 'iniciador' && !empty($_POST['consent_flow_confirmed'])) ? 1 : 0,
            'recipient_model_confirmed' => ($partner === 'iniciador' && !empty($_POST['recipient_model_confirmed'])) ? 1 : 0,
            'settlement_split_confirmed' => ($partner === 'iniciador' && !empty($_POST['settlement_split_confirmed'])) ? 1 : 0,
            'webhook_contract_confirmed' => ($partner === 'iniciador' && !empty($_POST['webhook_contract_confirmed'])) ? 1 : 0,
            'distribution_channel_approved' => ($partner === 'trio' && !empty($_POST['distribution_channel_approved'])) ? 1 : 0,
            'technical_reviewed' => !empty($_POST['technical_reviewed']) ? 1 : 0,
            'configuration_enabled' => !empty($_POST['configuration_enabled']) ? 1 : 0,
        ];
        $secret_fields = ['client_id','client_secret','api_key','webhook_secret','notification_key','account_id','tenant_id','certificate','private_key','certificate_password'];
        foreach ($secret_fields as $field) {
            $raw = (string)wp_unslash($_POST[$field] ?? '');
            $value = trim(in_array($field, ['certificate','private_key'], true) ? sanitize_textarea_field($raw) : sanitize_text_field($raw));
            $data[$field] = $value !== '' ? $this->encrypt($value) : (string)($old[$field] ?? '');
        }
        $all[$partner] = $data;
        update_option('wpie_open_finance_partners', $all, false);
        wp_safe_redirect(add_query_arg('wpie_gateway_saved', '1', admin_url('edit.php?post_type=wpie_event&page=wpie-gateways')));
        exit;
    }

    public function save_admin(): void {
        if (!current_user_can('manage_options') || !check_admin_referer('wpie_save_gateway_admin')) { wp_die(esc_html__('Acesso não autorizado.', 'wp-ingresso-evento'), 403); }
        $old = $this->settings(); $incoming = is_array($_POST['providers'] ?? null) ? wp_unslash($_POST['providers']) : [];
        $saved = [];
        foreach (self::PROVIDERS as $key => $label) {
            $prior = is_array($old[$key] ?? null) ? $old[$key] : [];
            $raw = is_array($incoming[$key] ?? null) ? $incoming[$key] : [];
            $saved[$key] = [
                'commercial_approved' => !empty($raw['commercial_approved']) ? 1 : 0,
                'technical_approved' => !empty($raw['technical_approved']) ? 1 : 0,
                'enabled' => !empty($raw['enabled']) ? 1 : 0,
                'mtls_configured' => ($key === 'efi' && !empty($raw['mtls_configured'])) ? 1 : 0,
                'multi_organizer_authorized' => ($key === 'wepayments' && !empty($raw['multi_organizer_authorized'])) ? 1 : 0,
                'merchant_model_confirmed' => ($key === 'wepayments' && !empty($raw['merchant_model_confirmed'])) ? 1 : 0,
                'wallet_settlement_confirmed' => ($key === 'wepayments' && !empty($raw['wallet_settlement_confirmed'])) ? 1 : 0,
                'webhook_registered' => 0,
                'payout_authorized' => ($key === 'wepayments' && !empty($raw['payout_authorized'])) ? 1 : 0,
                'environment' => (($raw['environment'] ?? '') === 'production') ? 'production' : 'sandbox',
            ];
            foreach (['client_id','client_secret','api_key','webhook_secret','platform_account_id'] as $field) {
                $value = trim(sanitize_text_field((string)($raw[$field] ?? '')));
                $saved[$key][$field] = $value !== '' ? $this->encrypt($value) : (string)($prior[$field] ?? '');
            }
        }
        update_option('wpie_gateway_admin', $saved, false);
        $webhook_result = null;
        if (!empty($_POST['register_wepayments_webhooks'])) { $webhook_result = WPIE_WEPayments::register_webhooks(); }
        $fee_type = (($_POST['service_fee_type'] ?? '') === 'fixed') ? 'fixed' : 'percent';
        $fee_value = max(0, min(100, (float)($_POST['service_fee_value'] ?? 0)));
        $general = get_option('wpie_settings', []);
        $general['service_fee_type'] = $fee_type; $general['service_fee_value'] = $fee_value;
        update_option('wpie_settings', $general, false);
        $redirect_args = ['wpie_gateway_saved' => '1'];
        if (!empty($_POST['register_wepayments_webhooks'])) { $redirect_args['wpie_wepayments_webhook'] = is_wp_error($webhook_result) ? 'error' : 'success'; }
        wp_safe_redirect(add_query_arg($redirect_args, admin_url('edit.php?post_type=wpie_event&page=wpie-gateways'))); exit;
    }

    public function reconcile_wepayments_payout(): void {
        if (!current_user_can('manage_options') || !check_admin_referer('wpie_reconcile_wepayments_payout')) wp_die(esc_html__('Acesso não autorizado.', 'wp-ingresso-evento'), 403);
        $order_id = absint(wp_unslash($_POST['order_id'] ?? 0));
        $payout_id = absint(wp_unslash($_POST['payout_id'] ?? 0));
        $result = WPIE_WEPayments::reconcile_payout($order_id, $payout_id);
        $status = is_wp_error($result) ? 'error' : (($result['status'] ?? '') === 'paid' ? 'paid' : 'pending');
        wp_safe_redirect(add_query_arg('wpie_wepayments_reconcile', $status, admin_url('edit.php?post_type=wpie_event&page=wpie-gateways')));
        exit;
    }

    public function save_open_finance(): void {
        if (!current_user_can('manage_options') || !check_admin_referer('wpie_save_open_finance')) { wp_die(esc_html__('Acesso não autorizado.', 'wp-ingresso-evento'), 403); }
        $old = get_option('wpie_open_finance', []); if (!is_array($old)) { $old = []; }
        $data = [
            'partner_name'=>'Celcoin',
            'environment'=>(($_POST['environment'] ?? '') === 'production') ? 'production' : 'sandbox',
            'brand_id'=>sanitize_text_field(wp_unslash($_POST['brand_id'] ?? '')),
            'contracted'=>!empty($_POST['contracted'])?1:0,
            'redirect_registered'=>!empty($_POST['redirect_registered'])?1:0,
            'production_certified'=>!empty($_POST['production_certified'])?1:0,
            'enabled'=>!empty($_POST['enabled'])?1:0,
        ];
        foreach (['client_id','client_secret','webhook_secret'] as $field) {
            $value = trim(sanitize_text_field(wp_unslash($_POST[$field] ?? '')));
            $data[$field] = $value !== '' ? WPIE_Celcoin_ITP::encrypt($value) : (string)($old[$field] ?? '');
        }
        if ($data['environment'] === 'production' && !$data['production_certified']) { $data['enabled'] = 0; }
        update_option('wpie_open_finance', $data, false);
        delete_transient('wpie_celcoin_access_token');
        wp_safe_redirect(add_query_arg('wpie_gateway_saved','1',admin_url('edit.php?post_type=wpie_event&page=wpie-gateways'))); exit;
    }

    public function filter_account_shortcode(string $output, string $tag, array $attr, array $m): string {
        if ($tag !== 'wpie_area_usuario' || !is_user_logged_in()) { return $output; }
        $url = remove_query_arg('wpie_tab');
        $nav = '<a ' . (($_GET['wpie_tab'] ?? '') === 'recebimentos' ? 'aria-current="page" ' : '') . 'href="' . esc_url(add_query_arg('wpie_tab', 'recebimentos', $url)) . '">' . esc_html__('Recebimentos', 'wp-ingresso-evento') . '</a>';
        $output = preg_replace('/(<nav class="wpie-account-nav"[^>]*>)/', '$1' . $nav, $output, 1) ?? $output;
        if (sanitize_key($_GET['wpie_tab'] ?? '') !== 'recebimentos') { return $output; }
        $user_id = get_current_user_id(); $scope = get_user_meta($user_id, '_wpie_payment_scope', true) ?: 'all_events';
        $provider = get_user_meta($user_id, '_wpie_receiver_provider', true) ?: 'mercadopago';
        $profiles = get_user_meta($user_id, '_wpie_receiver_profiles', true); if (!is_array($profiles)) { $profiles = []; }
        $html = '<section class="wpie-account-content"><h2>' . esc_html__('Contas recebedoras', 'wp-ingresso-evento') . '</h2>';
        if (isset($_GET['wpie_receivers_saved'])) { $html .= '<p class="wpie-notice">' . esc_html__('Dados de recebimento salvos.', 'wp-ingresso-evento') . '</p>'; }
        $html .= '<p>' . esc_html__('Conecte ou cadastre sua conta recebedora. Os dados de acesso da plataforma nunca são solicitados aqui. A conexão OAuth do Mercado Pago é feita no ambiente do provedor.', 'wp-ingresso-evento') . '</p>';
        $html .= '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="wpie_save_receivers">';
        ob_start(); wp_nonce_field('wpie_save_receivers_' . $user_id); $html .= ob_get_clean();
        $html .= '<p><label>' . esc_html__('Onde usar a conta?', 'wp-ingresso-evento') . ' <select name="scope"><option value="all_events" ' . selected($scope, 'all_events', false) . '>Usar uma conta para todos os meus eventos</option><option value="per_event" ' . selected($scope, 'per_event', false) . '>Escolher a conta em cada evento</option></select></label></p>';
        $html .= '<p><label>' . esc_html__('Provedor padrão', 'wp-ingresso-evento') . ' <select name="default_provider">';
        foreach (self::PROVIDERS as $key => $name) { $disabled = $key === 'ton' ? ' disabled' : ''; $html .= '<option value="' . esc_attr($key) . '" ' . selected($provider, $key, false) . $disabled . '>' . esc_html($name) . '</option>'; }
        $html .= '</select></label></p>';
        foreach (self::PROVIDERS as $key => $name) {
            $profile = is_array($profiles[$key] ?? null) ? $profiles[$key] : [];
            $html .= '<fieldset><legend>' . esc_html($name) . '</legend>';
            $fields = ['account_id' => 'ID da conta recebedora', 'recipient_id' => 'ID do recebedor / wallet ID / recipient ID', 'account_email' => 'E-mail da conta (identificação)', 'pix_key' => 'Chave Pix para recebimento manual', 'pix_name' => 'Nome do titular da chave Pix', 'pix_city' => 'Cidade do recebedor'];
            if ($key === 'wepayments') { $fields = ['account_id'=>'WEpayments Merchant ID (conta do organizador/submerchant)']; }
            if ($key === 'picpay') { $fields = ['picpay_client_id'=>'PicPay Client ID', 'picpay_client_secret'=>'PicPay Client Secret', 'picpay_seller_token'=>'PicPay x-seller-token (webhook)']; }
            if ($key === 'infinitepay') { $fields = ['infinitepay_handle'=>'InfiniteTag (sem $)', 'infinitepay_api_key'=>'InfinitePay API Key (obrigatória para link de uso único e expiração)']; }
            if ($key === 'stone') { $fields = ['stone_secret_key'=>'Stone/Pagar.me Secret Key']; }
            if ($key === 'paypal') { $fields = ['paypal_client_id'=>'PayPal REST Client ID','paypal_client_secret'=>'PayPal REST Secret','paypal_webhook_id'=>'PayPal Webhook ID (configurado no painel PayPal)']; }
            if ($key === 'efi') { $fields = ['efi_client_id'=>'Efí Client ID','efi_client_secret'=>'Efí Client Secret','efi_pix_key'=>'Chave Pix cadastrada na conta Efí','efi_certificate'=>'Certificado PEM completo (incluindo chave privada)','efi_certificate_password'=>'Senha do certificado PEM (se houver)']; }
            if ($key === 'openpix') { $fields = ['openpix_app_id'=>'OpenPix App ID / API Key','openpix_webhook_secret'=>'Segredo de autorização do webhook OpenPix']; }
            if ($key === 'celcoin_itp') { $fields = ['itp_cpf_cnpj'=>'CPF/CNPJ do recebedor', 'itp_name'=>'Nome do titular da conta', 'itp_pix_key'=>'Chave Pix do recebedor', 'itp_account_type'=>'Tipo de conta (CACC/SVGS/TRAN)', 'itp_ispb'=>'ISPB (8 dígitos)', 'itp_issuer'=>'Agência', 'itp_account_number'=>'Número da conta com dígito']; }
            if ($key === 'efi_open_finance') { $fields = ['efi_of_pix_key'=>'Chave Pix do organizador (favorecido)', 'efi_of_name'=>'Nome do titular da chave Pix', 'efi_of_document'=>'CPF/CNPJ do titular'];
            if ($key === 'trio') { $fields = ['trio_pix_key'=>'Chave Pix do organizador para split Trio','trio_pix_name'=>'Nome do titular da chave Pix','trio_pix_document'=>'CPF/CNPJ do titular']; } }
            foreach ($fields as $field => $label) {
                $field_value = (string)($profile[$field] ?? '');
                $is_secret = in_array($field, ['picpay_client_id','picpay_client_secret','picpay_seller_token','infinitepay_handle','infinitepay_api_key','stone_secret_key','paypal_client_id','paypal_client_secret','paypal_webhook_id','efi_client_id','efi_client_secret','efi_pix_key','efi_certificate','efi_certificate_password','efi_of_pix_key','efi_of_name','efi_of_document','trio_pix_key','trio_pix_name','trio_pix_document','openpix_app_id','openpix_webhook_secret'], true);
                if (($key === 'celcoin_itp' && strpos($field, 'itp_') === 0) || $is_secret || in_array($field, ['picpay_client_id','infinitepay_handle'], true)) {
                    if ($field_value !== '') { $field_value = WPIE_Celcoin_ITP::decrypt($field_value); }
                }
                $input_type = $is_secret || in_array($field, ['picpay_client_id','picpay_client_secret','picpay_seller_token','infinitepay_api_key','stone_secret_key'], true) ? 'password' : 'text';
                $placeholder = $is_secret && !empty($profile[$field]) ? 'Credencial salva — deixe vazio para manter' : '';
                $display_value = $is_secret ? '' : $field_value;
                $control = $field === 'efi_certificate' ? '<textarea class="large-text code" rows="6" name="profiles[' . esc_attr($key) . '][' . esc_attr($field) . ']" placeholder="' . esc_attr($placeholder ?: 'Cole o conteúdo PEM; nunca envie o arquivo por e-mail ou chat.') . '"></textarea>' : '<input class="regular-text" type="' . esc_attr($input_type) . '" autocomplete="new-password" name="profiles[' . esc_attr($key) . '][' . esc_attr($field) . ']" value="' . esc_attr($display_value) . '" placeholder="' . esc_attr($placeholder) . '">';
                $html .= '<p><label>' . esc_html($label) . '<br>' . $control . '</label></p>';
            }
            $html .= '</fieldset>';
        }
        $html .= '<p class="description">' . esc_html__('IDs e e-mail identificam o recebedor, mas não substituem onboarding ou KYC. A chave Pix é usada somente para recebimento manual. As credenciais próprias de PicPay, InfinitePay e Stone devem ser inseridas somente nos campos específicos de cada provedor; elas são criptografadas no servidor. Nunca informe senha de acesso ao aplicativo bancário, códigos temporários ou credenciais da plataforma. Para Mercado Pago, use o botão OAuth abaixo.', 'wp-ingresso-evento') . '</p>';
        $html .= '<button class="wpie-button" type="submit">' . esc_html__('Salvar contas recebedoras', 'wp-ingresso-evento') . '</button></form>';
        $connect = wp_nonce_url(admin_url('admin-post.php?action=wpie_admin_mp_connect'), 'wpie_organizer_mp_connect_' . $user_id);
        $html .= '<p><a class="wpie-button" href="' . esc_url($connect) . '">' . esc_html__('Conectar Mercado Pago com autorização OAuth', 'wp-ingresso-evento') . '</a></p>';
        $html .= '<h3>' . esc_html__('Conta por evento', 'wp-ingresso-evento') . '</h3>';
        $events = get_posts(['post_type'=>'wpie_event','post_status'=>['publish','pending','draft'],'author'=>$user_id,'numberposts'=>-1]);
        foreach ($events as $event) {
            $selected_provider = get_post_meta($event->ID, '_wpie_receiver_provider', true) ?: 'inherit';
            $html .= '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="wpie_save_receivers"><input type="hidden" name="event_id" value="' . esc_attr($event->ID) . '">';
            ob_start(); wp_nonce_field('wpie_save_receivers_' . $user_id); $html .= ob_get_clean();
            $event_account = (string)get_post_meta($event->ID, '_wpie_receiver_account_ref', true);
            $html .= '<p><strong>' . esc_html($event->post_title) . '</strong> <select name="event_provider"><option value="inherit" ' . selected($selected_provider, 'inherit', false) . '>Herdar conta padrão</option>';
            foreach (self::PROVIDERS as $key => $name) { $disabled = $key === 'ton' ? ' disabled' : ''; $html .= '<option value="' . esc_attr($key) . '" ' . selected($selected_provider, $key, false) . $disabled . '>' . esc_html($name) . '</option>'; }
            $event_connect = wp_nonce_url(add_query_arg('event_id', $event->ID, admin_url('admin-post.php?action=wpie_admin_mp_connect')), 'wpie_organizer_mp_connect_' . $user_id . '_' . $event->ID);
            $html .= '</select> <input type="text" name="event_account_ref" value="' . esc_attr($event_account) . '" placeholder="ID da conta específica (opcional)"> <button type="submit">' . esc_html__('Salvar conta do evento', 'wp-ingresso-evento') . '</button> <a href="' . esc_url($event_connect) . '">' . esc_html__('Conectar conta deste evento via OAuth', 'wp-ingresso-evento') . '</a></p>';
            $html .= '<details><summary>' . esc_html__('Credenciais específicas deste evento (opcional; sobrescrevem as gerais)', 'wp-ingresso-evento') . '</summary>';
            $event_profiles = get_post_meta($event->ID, '_wpie_receiver_profiles', true);
            if (!is_array($event_profiles)) { $event_profiles = []; }
            foreach ([
                'picpay'=>['picpay_client_id'=>'PicPay Client ID','picpay_client_secret'=>'PicPay Client Secret','picpay_seller_token'=>'PicPay x-seller-token'],
                'infinitepay'=>['infinitepay_handle'=>'InfiniteTag','infinitepay_api_key'=>'InfinitePay API Key'],
                'stone'=>['stone_secret_key'=>'Stone/Pagar.me Secret Key'],
                'paypal'=>['paypal_client_id'=>'PayPal REST Client ID','paypal_client_secret'=>'PayPal REST Secret','paypal_webhook_id'=>'PayPal Webhook ID'],
                'efi'=>['efi_client_id'=>'Efí Client ID','efi_client_secret'=>'Efí Client Secret','efi_pix_key'=>'Chave Pix Efí','efi_certificate'=>'Certificado PEM completo','efi_certificate_password'=>'Senha do certificado'],
                'efi_open_finance'=>['efi_of_pix_key'=>'Chave Pix do organizador','efi_of_name'=>'Nome do titular','efi_of_document'=>'CPF/CNPJ do titular'],
                'trio'=>['trio_pix_key'=>'Chave Pix do organizador (Trio split)','trio_pix_name'=>'Nome do titular','trio_pix_document'=>'CPF/CNPJ do titular'],
                'openpix'=>['openpix_app_id'=>'OpenPix App ID / API Key','openpix_webhook_secret'=>'Segredo do webhook OpenPix'],
            ] as $event_provider_key=>$event_fields) {
                $html .= '<fieldset><legend>' . esc_html(self::PROVIDERS[$event_provider_key]) . '</legend>';
                foreach ($event_fields as $event_field=>$event_label) {
                    $stored = (string)($event_profiles[$event_provider_key][$event_field] ?? '');
                    $control = $event_field === 'efi_certificate' ? '<textarea class="large-text code" rows="5" name="event_profiles[' . esc_attr($event_provider_key) . '][' . esc_attr($event_field) . ']" placeholder="' . esc_attr($stored !== '' ? 'Certificado salvo — deixe vazio para manter' : 'Deixe vazio para herdar a conta geral') . '"></textarea>' : '<input class="regular-text" type="password" autocomplete="new-password" name="event_profiles[' . esc_attr($event_provider_key) . '][' . esc_attr($event_field) . ']" value="" placeholder="' . esc_attr($stored !== '' ? 'Credencial específica salva — deixe vazio para manter' : 'Deixe vazio para herdar a conta geral') . '">';
                    $html .= '<p><label>' . esc_html($event_label) . '<br>' . $control . '</label></p>';
                }
                $html .= '</fieldset>';
            }
            $html .= '</details></form>';
        }
        $pending_orders = get_posts(['post_type'=>'wpie_order','post_status'=>'publish','numberposts'=>100,'meta_key'=>'_wpie_order_status','meta_value'=>'pending_manual']);
        $html .= '<h3>' . esc_html__('Pagamentos Pix aguardando conferência', 'wp-ingresso-evento') . '</h3>';
        $has_pending = false;
        foreach ($pending_orders as $order) {
            $event_id=(int)get_post_meta($order->ID,'_wpie_event_id',true); $event=get_post($event_id);
            if (!$event || (int)$event->post_author!==$user_id || get_post_meta($order->ID,'_wpie_payment_provider',true)!=='pix_manual') { continue; }
            $has_pending = true; $amount=(int)get_post_meta($order->ID,'_wpie_total_cents',true);
            $html .= '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="wpie_confirm_manual_payment"><input type="hidden" name="order_id" value="' . esc_attr($order->ID) . '">';
            ob_start(); wp_nonce_field('wpie_confirm_manual_' . $order->ID); $html .= ob_get_clean();
            $html .= '<p><strong>' . esc_html($event->post_title) . '</strong> — Pedido #' . esc_html($order->ID) . ' — ' . esc_html('R$ ' . number_format($amount/100,2,',','.')) . ' <button type="submit">' . esc_html__('Confirmar crédito recebido e emitir ingressos', 'wp-ingresso-evento') . '</button></p></form>';
        }
        if (!$has_pending) { $html .= '<p>' . esc_html__('Nenhum pagamento Pix aguardando conferência.', 'wp-ingresso-evento') . '</p>'; }
        return preg_replace('/<section class="wpie-account-content">.*?<\/section>/s', $html . '</section>', $output, 1) ?? $output;
    }

    public function save_receivers(): void {
        if (!is_user_logged_in()) { auth_redirect(); exit; }
        $user_id = get_current_user_id();
        if (!wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['_wpnonce'] ?? '')), 'wpie_save_receivers_' . $user_id)) { wp_die(esc_html__('Sessão expirada.', 'wp-ingresso-evento'), 403); }
        $event_id = absint($_POST['event_id'] ?? 0);
        if ($event_id) {
            $event = get_post($event_id);
            if (!$event || $event->post_type !== 'wpie_event' || (int)$event->post_author !== $user_id || !current_user_can('edit_post', $event_id)) { wp_die(esc_html__('Evento inválido.', 'wp-ingresso-evento'), 403); }
            $provider = sanitize_key(wp_unslash($_POST['event_provider'] ?? 'inherit'));
            if ($provider !== 'inherit' && !isset(self::PROVIDERS[$provider])) { $provider = 'inherit'; }
            update_user_meta($user_id, '_wpie_payment_scope', 'per_event');
            update_post_meta($event_id, '_wpie_receiver_provider', $provider);
            $account_ref = sanitize_text_field(wp_unslash($_POST['event_account_ref'] ?? ''));
            if ($account_ref !== '') { update_post_meta($event_id, '_wpie_receiver_account_ref', $account_ref); }
            else { delete_post_meta($event_id, '_wpie_receiver_account_ref'); }
            if ($provider === 'mercadopago') {
                update_post_meta($event_id, '_wpie_payment_provider', 'mercadopago');
                if ($account_ref !== '') { update_post_meta($event_id, '_wpie_mp_user_id', $account_ref); }
            }
            $event_profiles_input = is_array($_POST['event_profiles'] ?? null) ? wp_unslash($_POST['event_profiles']) : [];
            $old_event_profiles = get_post_meta($event_id, '_wpie_receiver_profiles', true);
            if (!is_array($old_event_profiles)) { $old_event_profiles = []; }
            $event_profiles_clean = [];
            foreach ([
                'picpay'=>['picpay_client_id','picpay_client_secret','picpay_seller_token'],
                'infinitepay'=>['infinitepay_handle','infinitepay_api_key'],
                'stone'=>['stone_secret_key'],
                'paypal'=>['paypal_client_id','paypal_client_secret','paypal_webhook_id'],
                'efi'=>['efi_client_id','efi_client_secret','efi_pix_key','efi_certificate','efi_certificate_password'],
                'efi_open_finance'=>['efi_of_pix_key','efi_of_name','efi_of_document'],
                'trio'=>['trio_pix_key','trio_pix_name','trio_pix_document'],
                'openpix'=>['openpix_app_id','openpix_webhook_secret'],
            ] as $event_provider_key=>$event_fields) {
                foreach ($event_fields as $event_field) {
                    $raw_input = (string)($event_profiles_input[$event_provider_key][$event_field] ?? '');
                    $raw = trim($event_field === 'efi_certificate' ? sanitize_textarea_field($raw_input) : sanitize_text_field($raw_input));
                    $event_profiles_clean[$event_provider_key][$event_field] = $raw !== ''
                        ? WPIE_Celcoin_ITP::encrypt($raw)
                        : (string)($old_event_profiles[$event_provider_key][$event_field] ?? '');
                }
            }
            update_post_meta($event_id, '_wpie_receiver_profiles', $event_profiles_clean);
        } else {
            $scope = sanitize_key(wp_unslash($_POST['scope'] ?? 'all_events'));
            update_user_meta($user_id, '_wpie_payment_scope', in_array($scope, ['all_events','per_event'], true) ? $scope : 'all_events');
            $provider = sanitize_key(wp_unslash($_POST['default_provider'] ?? 'mercadopago'));
            if (!isset(self::PROVIDERS[$provider])) { $provider = 'mercadopago'; }
            update_user_meta($user_id, '_wpie_receiver_provider', $provider);
            $profiles = is_array($_POST['profiles'] ?? null) ? wp_unslash($_POST['profiles']) : [];
            $old_profiles = get_user_meta($user_id, '_wpie_receiver_profiles', true);
            if (!is_array($old_profiles)) { $old_profiles = []; }
            $clean = [];
            foreach (self::PROVIDERS as $key => $name) {
                $row = is_array($profiles[$key] ?? null) ? $profiles[$key] : [];
                $clean[$key] = [
                    'account_id' => sanitize_text_field($row['account_id'] ?? ''),
                    'recipient_id' => sanitize_text_field($row['recipient_id'] ?? ''),
                    'account_email' => sanitize_email($row['account_email'] ?? ''),
                    'pix_key' => sanitize_text_field($row['pix_key'] ?? ''),
                    'pix_name' => sanitize_text_field($row['pix_name'] ?? ''),
                    'pix_city' => sanitize_text_field($row['pix_city'] ?? ''),
                    'itp_cpf_cnpj' => WPIE_Celcoin_ITP::encrypt(preg_replace('/\\D+/', '', (string)($row['itp_cpf_cnpj'] ?? ''))),
                    'itp_name' => WPIE_Celcoin_ITP::encrypt(sanitize_text_field($row['itp_name'] ?? '')),
                    'itp_pix_key' => WPIE_Celcoin_ITP::encrypt(sanitize_text_field($row['itp_pix_key'] ?? '')),
                    'itp_account_type' => WPIE_Celcoin_ITP::encrypt(in_array(($row['itp_account_type'] ?? ''), ['CACC','SVGS','TRAN'], true) ? $row['itp_account_type'] : ''),
                    'itp_ispb' => WPIE_Celcoin_ITP::encrypt(preg_replace('/\\D+/', '', (string)($row['itp_ispb'] ?? ''))),
                    'itp_issuer' => WPIE_Celcoin_ITP::encrypt(preg_replace('/\\D+/', '', (string)($row['itp_issuer'] ?? ''))),
                    'itp_account_number' => WPIE_Celcoin_ITP::encrypt(sanitize_text_field($row['itp_account_number'] ?? '')),
                ];
                foreach (['picpay_client_id','picpay_client_secret','picpay_seller_token','infinitepay_handle','infinitepay_api_key','stone_secret_key','paypal_client_id','paypal_client_secret','paypal_webhook_id','efi_client_id','efi_client_secret','efi_pix_key','efi_certificate','efi_certificate_password','efi_of_pix_key','efi_of_name','efi_of_document','trio_pix_key','trio_pix_name','trio_pix_document','openpix_app_id','openpix_webhook_secret'] as $secret_field) {
                    $raw_value = (string)($row[$secret_field] ?? '');
                    $raw_secret = trim($secret_field === 'efi_certificate' ? sanitize_textarea_field($raw_value) : sanitize_text_field($raw_value));
                    $clean[$key][$secret_field] = $raw_secret !== ''
                        ? WPIE_Celcoin_ITP::encrypt($raw_secret)
                        : (string)($old_profiles[$key][$secret_field] ?? '');
                }
            }
            update_user_meta($user_id, '_wpie_receiver_profiles', $clean);
            // Keep the legacy Mercado Pago seller identifier in sync with its receiver profile.
            if (!empty($clean['mercadopago']['account_id'])) { update_user_meta($user_id, '_wpie_mp_user_id', $clean['mercadopago']['account_id']); }
        }
        wp_safe_redirect(add_query_arg(['wpie_tab'=>'recebimentos','wpie_receivers_saved'=>'1'], wp_get_referer() ?: home_url('/'))); exit;
    }

    public function start_mp_oauth(): void {
        if (!is_user_logged_in() || !current_user_can('edit_posts')) { wp_die(esc_html__('Acesso não autorizado.', 'wp-ingresso-evento'), 403); }
        $user_id = get_current_user_id();
        $event_id = absint($_GET['event_id'] ?? 0);
        $nonce_action = 'wpie_organizer_mp_connect_' . $user_id . ($event_id ? '_' . $event_id : '');
        if (!wp_verify_nonce(sanitize_text_field(wp_unslash($_GET['_wpnonce'] ?? '')), $nonce_action)) { wp_die(esc_html__('Solicitação inválida.', 'wp-ingresso-evento'), 403); }
        if ($event_id) { $event = get_post($event_id); if (!$event || $event->post_type !== 'wpie_event' || (int)$event->post_author !== $user_id) { wp_die(esc_html__('Evento inválido.', 'wp-ingresso-evento'), 403); } update_user_meta($user_id, '_wpie_payment_scope', 'per_event'); }
        $s = $this->settings()['mercadopago'] ?? [];
        $client_id = $this->decrypt((string)($s['client_id'] ?? ''));
        if (!$client_id) { wp_die(esc_html__('O administrador ainda não cadastrou o Client ID do Mercado Pago.', 'wp-ingresso-evento'), 409); }
        $state = wp_generate_password(40, false, false);
        set_transient('wpie_admin_mp_oauth_' . hash('sha256', $state), ['user_id'=>$user_id,'event_id'=>$event_id], 10 * MINUTE_IN_SECONDS);
        $redirect = admin_url('admin-post.php?action=wpie_admin_mp_callback');
        $url = add_query_arg(['client_id'=>$client_id,'response_type'=>'code','platform_id'=>'mp','state'=>$state,'redirect_uri'=>$redirect], 'https://auth.mercadopago.com/authorization');
        wp_redirect(esc_url_raw($url)); exit;
    }

    public function finish_mp_oauth(): void {
        $state = sanitize_text_field(wp_unslash($_GET['state'] ?? ''));
        $code = sanitize_text_field(wp_unslash($_GET['code'] ?? ''));
        $data = get_transient('wpie_admin_mp_oauth_' . hash('sha256', $state));
        delete_transient('wpie_admin_mp_oauth_' . hash('sha256', $state));
        if (!$state || !$code || !is_array($data) || empty($data['user_id']) || (int)$data['user_id'] !== get_current_user_id()) { wp_die(esc_html__('Autorização OAuth inválida ou expirada.', 'wp-ingresso-evento'), 403); }
        $s = $this->settings()['mercadopago'] ?? [];
        $client_id = $this->decrypt((string)($s['client_id'] ?? ''));
        $secret = $this->decrypt((string)($s['client_secret'] ?? ''));
        if (!$client_id || !$secret) { wp_die(esc_html__('Credenciais OAuth do Mercado Pago não configuradas.', 'wp-ingresso-evento'), 409); }
        $response = wp_remote_post('https://api.mercadopago.com/oauth/token', ['timeout'=>25,'headers'=>['Content-Type'=>'application/json'],'body'=>wp_json_encode(['client_id'=>$client_id,'client_secret'=>$secret,'grant_type'=>'authorization_code','code'=>$code,'redirect_uri'=>admin_url('admin-post.php?action=wpie_admin_mp_callback')])]);
        if (is_wp_error($response) || wp_remote_retrieve_response_code($response) < 200 || wp_remote_retrieve_response_code($response) >= 300) { wp_die(esc_html__('O Mercado Pago não concluiu a autorização OAuth.', 'wp-ingresso-evento'), 502); }
        $token = json_decode(wp_remote_retrieve_body($response), true);
        if (!is_array($token) || empty($token['access_token']) || empty($token['user_id'])) { wp_die(esc_html__('Resposta OAuth inválida do Mercado Pago.', 'wp-ingresso-evento'), 502); }
        $event_id = absint($data['event_id'] ?? 0);
        if ($event_id) {
            $event = get_post($event_id);
            if (!$event || $event->post_type !== 'wpie_event' || (int)$event->post_author !== (int)$data['user_id']) { wp_die(esc_html__('Evento inválido para concluir a autorização.', 'wp-ingresso-evento'), 403); }
            update_post_meta($event_id, '_wpie_mp_access_token', $this->encrypt((string)$token['access_token']));
            if (!empty($token['refresh_token'])) { update_post_meta($event_id, '_wpie_mp_refresh_token', $this->encrypt((string)$token['refresh_token'])); }
            update_post_meta($event_id, '_wpie_mp_token_expires', time() + absint($token['expires_in'] ?? 0));
            update_post_meta($event_id, '_wpie_mp_user_id', sanitize_text_field((string)$token['user_id']));
            update_post_meta($event_id, '_wpie_payment_provider', 'mercadopago');
        } else {
            update_user_meta((int)$data['user_id'], '_wpie_mp_access_token', $this->encrypt((string)$token['access_token']));
            if (!empty($token['refresh_token'])) { update_user_meta((int)$data['user_id'], '_wpie_mp_refresh_token', $this->encrypt((string)$token['refresh_token'])); }
            update_user_meta((int)$data['user_id'], '_wpie_mp_token_expires', time() + absint($token['expires_in'] ?? 0));
            update_user_meta((int)$data['user_id'], '_wpie_mp_user_id', sanitize_text_field((string)$token['user_id']));
            update_user_meta((int)$data['user_id'], '_wpie_mp_auth_method', 'oauth');
        }
        wp_safe_redirect(add_query_arg(['wpie_tab'=>'recebimentos','wpie_oauth_connected'=>'1'], home_url('/'))); exit;
    }
}
