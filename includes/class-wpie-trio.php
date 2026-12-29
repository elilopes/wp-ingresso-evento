<?php
if (!defined('ABSPATH')) { exit; }

/** Trio API V2 Pix cash-in adapter with fixed-cent split to each organizer. */
final class WPIE_Trio {
    private const SANDBOX='https://api.sandbox.trio.com.br';
    private const PRODUCTION='https://api.trio.com.br';
    private const API_VERSION='2026-10-19.v2';
    private static function settings():array{$all=get_option('wpie_open_finance_partners',[]);return is_array($all['trio']??null)?$all['trio']:[];}
    private static function credential(string $field):string{return WPIE_Gateway_Admin::partner_credential('trio',$field);}
    private static function base():string{return (self::settings()['environment']??'sandbox')==='production'?self::PRODUCTION:self::SANDBOX;}
    public static function configured():bool{$s=self::settings();return !empty($s['contracted'])&&!empty($s['distribution_channel_approved'])&&!empty($s['technical_reviewed'])&&!empty($s['configuration_enabled'])&&self::credential('client_id')!==''&&self::credential('client_secret')!==''&&self::credential('account_id')!==''&&self::credential('webhook_secret')!==''&&self::credential('notification_key')!=='';}
    public static function webhook_key():string{return self::credential('notification_key');}
    public static function webhook_secret():string{return self::credential('webhook_secret');}
    private static function request(string $method,string $path,?array $body=null){
        if(!self::configured())return new WP_Error('wpie_trio_not_configured',__('Trio não está credenciada e configurada.','wp-ingresso-evento'));
        $headers=['Authorization'=>'Basic '.base64_encode(self::credential('client_id').':'.self::credential('client_secret')),'Accept'=>'application/json','Trio-Version'=>self::API_VERSION];
        if($body!==null)$headers['Content-Type']='application/json';$args=['method'=>$method,'timeout'=>25,'redirection'=>0,'headers'=>$headers];if($body!==null)$args['body']=wp_json_encode($body);
        $res=wp_remote_request(self::base().$path,$args);if(is_wp_error($res))return $res;$code=(int)wp_remote_retrieve_response_code($res);$json=json_decode(wp_remote_retrieve_body($res),true);
        if($code<200||$code>=300){$msg=is_array($json)?(string)($json['message']??$json['error']??$json['detail']??'') : '';return new WP_Error('wpie_trio_api_error',sprintf(__('Trio API HTTP %1$d: %2$s','wp-ingresso-evento'),$code,$msg?:__('erro não detalhado','wp-ingresso-evento')),['http_status'=>$code]);}
        return is_array($json)?$json:[];
    }
    private static function recipient(int $user,array $profile){
        $tax=preg_replace('/\D+/','',(string)($profile['trio_pix_document']??''));$name=sanitize_text_field((string)($profile['trio_pix_name']??''));$pix=sanitize_text_field((string)($profile['trio_pix_key']??''));
        if((strlen($tax)!==11&&strlen($tax)!==14)||!$name||!$pix)return new WP_Error('wpie_trio_recipient_data',__('Informe chave Pix, nome e CPF/CNPJ válido do organizador.','wp-ingresso-evento'));
        $fingerprint=hash('sha256',implode('|',[$tax,$name,$pix]));$cached=(string)get_user_meta($user,'_wpie_trio_recipient_id',true);
        if($cached&&hash_equals((string)get_user_meta($user,'_wpie_trio_recipient_fingerprint',true),$fingerprint))return $cached;
        $r=self::request('POST','/v2/counterparty_recipients',['tax_number'=>$tax,'name'=>$name,'ref_type'=>'pix_key','pix_key'=>$pix]);if(is_wp_error($r))return $r;$id=(string)($r['data']['id']??'');
        if(!$id)return new WP_Error('wpie_trio_recipient_invalid',__('Trio não retornou ID do recebedor split.','wp-ingresso-evento'));
        update_user_meta($user,'_wpie_trio_recipient_id',$id);update_user_meta($user,'_wpie_trio_recipient_fingerprint',$fingerprint);return $id;
    }
    public static function create_charge(int $order,array $profile,int $organizer_cents,int $total_cents){
        if(!self::configured())return new WP_Error('wpie_trio_not_ready',__('Trio não está habilitada para checkout.','wp-ingresso-evento'));
        $event_id=(int)get_post_meta($order,'_wpie_event_id',true);$event=get_post($event_id);if(!$event)return new WP_Error('wpie_trio_event_missing',__('Evento do pedido não encontrado.','wp-ingresso-evento'));
        if($organizer_cents<=0||$total_cents<$organizer_cents)return new WP_Error('wpie_trio_amount_invalid',__('Valor da cobrança Trio inválido.','wp-ingresso-evento'));
        $recipient=self::recipient((int)$event->post_author,$profile);if(is_wp_error($recipient))return $recipient;$external=wp_generate_uuid4();
        $payload=['bank_account_id'=>self::credential('account_id'),'amount'=>$total_cents,'external_id'=>$external,'description'=>substr(sanitize_text_field('Ingresso '.$event->post_title.' - pedido '.$order),0,120),'options'=>['allow_change_the_amount_on_payment'=>false,'show_qrcode_image'=>false],'splits'=>[['type'=>'fixed','value'=>$organizer_cents,'counterparty_recipient_id'=>$recipient]]];
        $r=self::request('POST','/v2/in/pix/qrcodes',$payload);if(is_wp_error($r))return $r;$d=is_array($r['data']??null)?$r['data']:[];
        $id=(string)($d['id']??'');$hash=(string)($d['hash']??'');
        if(!$id||!$hash||(string)($d['external_id']??'')!==$external||(string)($d['bank_account_id']??'')!==self::credential('account_id')||(int)($d['amount']['amount']??0)!==$total_cents)return new WP_Error('wpie_trio_charge_mismatch',__('Resposta Trio não corresponde ao valor, conta ou identificador solicitado.','wp-ingresso-evento'));
        update_post_meta($order,'_wpie_payment_provider','trio');update_post_meta($order,'_wpie_trio_external_id',$external);update_post_meta($order,'_wpie_trio_qrcode_id',$id);update_post_meta($order,'_wpie_trio_pix_hash',$hash);update_post_meta($order,'_wpie_trio_bank_account_id',self::credential('account_id'));update_post_meta($order,'_wpie_trio_recipient_id',$recipient);return $d;
    }
}
