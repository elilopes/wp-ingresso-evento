<?php
if (!defined('ABSPATH')) { exit; }

/** WEpayments conventional Payin/Payout adapter, separate from Open Finance/ITP. */
final class WPIE_WEPayments {
    private const SANDBOX='https://api.sandbox.wepayout.com.br';
    private const PRODUCTION='https://api.wepayout.com.br';
    private static function settings():array{$all=get_option('wpie_gateway_admin',[]);return is_array($all['wepayments']??null)?$all['wepayments']:[];}
    private static function credential(string $field):string{return WPIE_Gateway_Admin::platform_credential('wepayments',$field);}
    private static function base():string{return (self::settings()['environment']??'sandbox')==='production'?self::PRODUCTION:self::SANDBOX;}
    public static function register_webhooks() {
        $api_key = self::credential('api_key');
        $secret = self::credential('webhook_secret');
        $url = rest_url('wpie/v1/wepayments-webhook');
        if ($api_key === '' || $secret === '') return new WP_Error('wpie_wepayments_webhook_credentials',__('Configure API Key e segredo HMAC antes de registrar os webhooks.','wp-ingresso-evento'));
        if (wp_parse_url($url, PHP_URL_SCHEME) !== 'https') return new WP_Error('wpie_wepayments_webhook_https',__('A URL do WordPress precisa ser HTTPS público para registrar webhooks WEpayments. localhost/HTTP não é aceito pelo provedor.','wp-ingresso-evento'));
        $path='/v2/register/companies/webhooks';
        $registered=self::request('GET',$path);
        if (is_wp_error($registered)) return $registered;
        if (isset($registered['data']) && is_array($registered['data'])) $registered=$registered['data'];
        if (!is_array($registered)) return new WP_Error('wpie_wepayments_webhook_query',__('Resposta inválida ao consultar webhooks WEpayments.','wp-ingresso-evento'));
        $current=null;
        foreach ($registered as $item) { if (is_array($item) && (string)($item['url']??'')===$url) { $current=$item; break; } }
        $body=['events'=>['payin','payout'],'url'=>$url,'secret'=>$secret];
        if ($current) {
            if (isset($current['account_id'])) $body['account_id']=absint($current['account_id']);
            $events=is_array($current['events']??null)?$current['events']:[];
            $same=in_array('payin',$events,true)&&in_array('payout',$events,true)&&is_string($current['secret']??null)&&hash_equals($secret,$current['secret']);
            if (!$same) { $updated=self::request('PUT',$path,$body); if (is_wp_error($updated)) return $updated; }
        } else {
            $created=self::request('POST',$path,$body);
            if (is_wp_error($created)) return $created;
        }
        $verified=self::request('GET',$path);
        if (is_wp_error($verified)) return $verified;
        if (isset($verified['data']) && is_array($verified['data'])) $verified=$verified['data'];
        $ok=false;
        if (is_array($verified)) foreach ($verified as $item) {
            if (!is_array($item)||(string)($item['url']??'')!==$url) continue;
            $events=is_array($item['events']??null)?$item['events']:[];
            if (in_array('payin',$events,true)&&in_array('payout',$events,true)&&is_string($item['secret']??null)&&hash_equals($secret,$item['secret'])) { $ok=true; break; }
        }
        $all=get_option('wpie_gateway_admin',[]);
        if (!is_array($all)) $all=[];
        if (!is_array($all['wepayments']??null)) $all['wepayments']=[];
        $all['wepayments']['webhook_registered']=$ok?1:0;
        update_option('wpie_gateway_admin',$all,false);
        return $ok ? true : new WP_Error('wpie_wepayments_webhook_verify',__('A WEpayments não confirmou a URL, os eventos Payin/Payout e o segredo HMAC configurados.','wp-ingresso-evento'));
    }

    public static function configured():bool{$s=self::settings();return !empty($s['enabled'])&&!empty($s['commercial_approved'])&&!empty($s['technical_approved'])&&!empty($s['multi_organizer_authorized'])&&!empty($s['merchant_model_confirmed'])&&!empty($s['wallet_settlement_confirmed'])&&!empty($s['webhook_registered'])&&self::credential('api_key')!==''&&self::credential('webhook_secret')!=='';}
    private static function request(string $method,string $path,?array $body=null){
        if(self::credential('api_key')==='')return new WP_Error('wpie_wepayments_credentials',__('API Key WEpayments não configurada.','wp-ingresso-evento'));
        $args=['method'=>$method,'timeout'=>25,'redirection'=>0,'headers'=>['Authorization'=>'Bearer '.self::credential('api_key'),'Accept'=>'application/json']];
        if($body!==null){$args['headers']['Content-Type']='application/json';$args['body']=wp_json_encode($body);}
        $response=wp_remote_request(self::base().$path,$args);if(is_wp_error($response))return $response;
        $code=(int)wp_remote_retrieve_response_code($response);$json=json_decode(wp_remote_retrieve_body($response),true);
        if($code<200||$code>=300||!is_array($json)){$message=is_array($json)?(string)($json['message']??$json['error']??''):'';return new WP_Error('wpie_wepayments_api',sprintf(__('WEpayments API HTTP %1$d: %2$s','wp-ingresso-evento'),$code,$message?:__('resposta inválida','wp-ingresso-evento')),['http_status'=>$code]);}
        return $json;
    }
    public static function create_payin(int $order_id,int $merchant_id,string $buyer_name,string $buyer_email,string $buyer_document,int $amount_cents){
        if(!self::configured())return new WP_Error('wpie_wepayments_blocked',__('WEpayments não está autorizada/homologada para Payin multi-organizador.','wp-ingresso-evento'));
        if($merchant_id<2||$merchant_id>10000||$amount_cents<1||!in_array(strlen($buyer_document),[11,14],true))return new WP_Error('wpie_wepayments_buyer',__('Merchant ID, valor ou CPF/CNPJ do comprador inválido para WEpayments.','wp-ingresso-evento'));
        $invoice='WPIE-'.$order_id;
        $payload=['merchant_id'=>$merchant_id,'invoice'=>$invoice,'notification_url'=>rest_url('wpie/v1/wepayments-webhook'),'payment_method'=>'pix','amount'=>$amount_cents,'currency'=>'BRL','country'=>'BR',
            'buyer'=>['name'=>sanitize_text_field($buyer_name),'email'=>sanitize_email($buyer_email),'document'=>['type'=>strlen($buyer_document)===14?'CNPJ':'CPF','number'=>$buyer_document]],
            'pix'=>['expire_date'=>gmdate('Y-m-d\\TH:i:s',time()+30*MINUTE_IN_SECONDS)]];
        $charge=self::request('POST','/v2/payin/payments',$payload);if(is_wp_error($charge))return $charge;
        if(empty($charge['id'])||empty($charge['payment_page'])||(string)($charge['invoice']??'')!==$invoice||(int)($charge['amount']??0)!==$amount_cents||(int)($charge['merchant']['id']??0)!==$merchant_id)return new WP_Error('wpie_wepayments_mismatch',__('A resposta WEpayments não corresponde ao pedido, valor ou Merchant ID solicitado.','wp-ingresso-evento'));
        update_post_meta($order_id,'_wpie_payment_provider','wepayments');update_post_meta($order_id,'_wpie_wepayments_invoice',$invoice);update_post_meta($order_id,'_wpie_wepayments_charge_id',absint($charge['id']));update_post_meta($order_id,'_wpie_wepayments_merchant_id',$merchant_id);update_post_meta($order_id,'_wpie_wepayments_amount_cents',$amount_cents);update_post_meta($order_id,'_wpie_wepayments_status',sanitize_text_field((string)($charge['status']['name']??'Created')));
        return $charge;
    }
    public static function get_payin(int $charge_id){if($charge_id<1)return new WP_Error('wpie_wepayments_charge_id',__('ID de cobrança inválido.','wp-ingresso-evento'));return self::request('GET','/v2/payin/payments/'.$charge_id);}

    /** Validate a queried Payin independently of the untrusted webhook body. */
    public static function is_confirmed_payin(array $charge, int $charge_id, string $invoice, int $amount_cents, int $merchant_id): bool {
        $currency = is_array($charge['currency'] ?? null) ? (string)($charge['currency']['code'] ?? '') : (string)($charge['currency'] ?? '');
        return $charge_id > 0
            && (int)($charge['id'] ?? 0) === $charge_id
            && (string)($charge['invoice'] ?? '') === $invoice
            && (int)($charge['amount'] ?? 0) === $amount_cents
            && (int)($charge['paid_amount'] ?? 0) >= $amount_cents
            && (int)($charge['status']['id'] ?? 0) === 4
            && $currency === 'BRL'
            && $merchant_id > 0
            && (int)($charge['merchant']['id'] ?? 0) === $merchant_id
            && strtolower((string)($charge['payment_method'] ?? '')) === 'pix';
    }

    /** Validate the final, independently queried Payout state in cents. */
    public static function is_paid_payout(array $payout, int $payout_id, string $invoice, int $amount_cents, int $merchant_id): bool {
        $provider_invoice = (string)($payout['invoice'] ?? $payout['external_id'] ?? '');
        return $payout_id > 0
            && (int)($payout['id'] ?? 0) === $payout_id
            && $provider_invoice === $invoice
            && (int)($payout['amount'] ?? 0) === $amount_cents
            && (int)($payout['merchant_id'] ?? 0) === $merchant_id
            && (int)($payout['status']['id'] ?? 0) === 3;
    }
    public static function verify_webhook(string $raw_body,string $timestamp,string $signature):bool{
        if($raw_body===''||!ctype_digit($timestamp)||$signature===''||self::credential('webhook_secret')==='')return false;
        if(abs(time()-(int)$timestamp)>300)return false;
        return hash_equals(hash_hmac('sha256',$raw_body.$timestamp,self::credential('webhook_secret')),strtolower($signature));
    }
    /** Explicit payout API; never triggered automatically by ticket sales. */
    public static function create_payout(int $order_id,int $merchant_id,int $amount_cents,string $beneficiary_name,string $document,string $pix_key) {
        $s=self::settings();
        if (!self::configured() || empty($s['payout_authorized'])) return new WP_Error('wpie_wepayments_payout_blocked',__('Payout WEpayments bloqueado: autorização contratual e homologação específicas são obrigatórias.','wp-ingresso-evento'));
        if (!$order_id || get_post_type($order_id)!=='wpie_order') return new WP_Error('wpie_wepayments_payout_order',__('Pedido associado ao repasse não encontrado.','wp-ingresso-evento'));
        $document=preg_replace('/\\D+/','',$document);
        if ($merchant_id<2 || $merchant_id>10000 || $amount_cents<1 || !in_array(strlen($document),[11,14],true) || trim($beneficiary_name)==='' || trim($pix_key)==='') return new WP_Error('wpie_wepayments_payout_data',__('Dados do merchant, valor ou beneficiário inválidos para Payout.','wp-ingresso-evento'));
        if (get_post_meta($order_id,'_wpie_wepayments_payout_invoice',true)!=='') return new WP_Error('wpie_wepayments_payout_duplicate',__('Já existe uma solicitação de Payout para este pedido. Consulte o status antes de tentar novamente.','wp-ingresso-evento'));
        $invoice='WPIE-PAYOUT-'.$order_id;
        update_post_meta($order_id,'_wpie_wepayments_payout_invoice',$invoice);
        update_post_meta($order_id,'_wpie_wepayments_payout_status','requesting');
        update_post_meta($order_id,'_wpie_wepayments_payout_merchant_id',$merchant_id);
        update_post_meta($order_id,'_wpie_wepayments_payout_amount_cents',$amount_cents);
        $payload=['merchant_id'=>$merchant_id,'amount'=>$amount_cents/100,'invoice'=>$invoice,
            'beneficiary'=>['name'=>sanitize_text_field($beneficiary_name),'document'=>['type'=>strlen($document)===14?'CNPJ':'CPF','number'=>$document]],
            'notification_url'=>rest_url('wpie/v1/wepayments-webhook'),'pix'=>['pix_key'=>sanitize_text_field($pix_key)]];
        $result=self::request('POST','/v2/payout/transfers',$payload);
        if (is_wp_error($result)) {
            update_post_meta($order_id,'_wpie_wepayments_payout_status','request_error_manual_reconciliation_required');
            return $result;
        }
        if (empty($result['id'])) {
            update_post_meta($order_id,'_wpie_wepayments_payout_status','response_invalid_manual_reconciliation_required');
            return new WP_Error('wpie_wepayments_payout_response',__('WEpayments não retornou o ID do Payout; não repita a operação sem conciliar a invoice.','wp-ingresso-evento'));
        }
        update_post_meta($order_id,'_wpie_wepayments_payout_id',absint($result['id']));
        update_post_meta($order_id,'_wpie_wepayments_payout_status',sanitize_text_field((string)($result['status']['name']??'Created')));
        return $result;
    }

    public static function get_payout(int $payout_id) {
        if ($payout_id<1) return new WP_Error('wpie_wepayments_payout_id',__('ID de Payout inválido.','wp-ingresso-evento'));
        return self::request('GET','/v2/payout/payments/'.$payout_id);
    }

    /** Query and reconcile an existing transfer; this method never creates a Payout. */
    public static function reconcile_payout(int $order_id, int $payout_id) {
        if ($order_id < 1 || get_post_type($order_id) !== 'wpie_order') return new WP_Error('wpie_wepayments_reconcile_order', __('Pedido inválido para conciliação.','wp-ingresso-evento'));
        $invoice = (string)get_post_meta($order_id, '_wpie_wepayments_payout_invoice', true);
        $amount_cents = (int)get_post_meta($order_id, '_wpie_wepayments_payout_amount_cents', true);
        $merchant_id = (int)get_post_meta($order_id, '_wpie_wepayments_payout_merchant_id', true);
        if ($invoice === '' || $amount_cents < 1 || $merchant_id < 2 || $merchant_id > 10000 || $payout_id < 1) return new WP_Error('wpie_wepayments_reconcile_data', __('O pedido não possui invoice, valor, merchant ou ID de Payout válido para conciliação.','wp-ingresso-evento'));
        $existing_id = (int)get_post_meta($order_id, '_wpie_wepayments_payout_id', true);
        if ($existing_id > 0 && $existing_id !== $payout_id) return new WP_Error('wpie_wepayments_reconcile_id_conflict', __('O ID informado diverge do ID de Payout já vinculado ao pedido.','wp-ingresso-evento'));
        $payout = self::get_payout($payout_id);
        if (is_wp_error($payout)) return $payout;
        $provider_invoice = (string)($payout['invoice'] ?? $payout['external_id'] ?? '');
        if ((int)($payout['id'] ?? 0) !== $payout_id || $provider_invoice !== $invoice || (int)($payout['amount'] ?? 0) !== $amount_cents || (int)($payout['merchant_id'] ?? 0) !== $merchant_id) {
            return new WP_Error('wpie_wepayments_reconcile_mismatch', __('A consulta retornou uma transferência que não corresponde ao pedido, invoice, valor ou merchant. Nenhum estado foi alterado.','wp-ingresso-evento'));
        }
        update_post_meta($order_id, '_wpie_wepayments_payout_id', $payout_id);
        if (self::is_paid_payout($payout, $payout_id, $invoice, $amount_cents, $merchant_id)) {
            update_post_meta($order_id, '_wpie_wepayments_payout_status', 'paid');
            if (!get_post_meta($order_id, '_wpie_wepayments_payout_paid_at', true)) update_post_meta($order_id, '_wpie_wepayments_payout_paid_at', current_time('mysql', true));
            return ['status' => 'paid', 'payout' => $payout];
        }
        $status_name = sanitize_text_field((string)($payout['status']['name'] ?? 'pending_reconciliation'));
        update_post_meta($order_id, '_wpie_wepayments_payout_status', $status_name !== '' ? $status_name : 'pending_reconciliation');
        return ['status' => 'pending', 'provider_status' => $status_name, 'payout' => $payout];
    }
}
