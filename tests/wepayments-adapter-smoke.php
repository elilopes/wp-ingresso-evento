<?php
/**
 * Deterministic WEpayments adapter smoke tests.
 * These tests stub WordPress HTTP and NEVER contact a payment provider.
 */
define('ABSPATH', __DIR__);
define('MINUTE_IN_SECONDS', 60);
function __($s, $domain = null) { return $s; }
function absint($v) { return abs((int)$v); }
function sanitize_text_field($v) { return trim(strip_tags((string)$v)); }
function sanitize_email($v) { return filter_var((string)$v, FILTER_SANITIZE_EMAIL); }
function wp_json_encode($v) { return json_encode($v); }
function rest_url($path = '') { return 'https://sandbox.example.test/wp-json/' . ltrim($path, '/'); }
function get_option($key, $default = false) { return $GLOBALS['wp_options'][$key] ?? $default; }
function update_option($key, $value, $autoload = null) { $GLOBALS['wp_options'][$key] = $value; return true; }
function get_post_meta($id, $key, $single = false) { return $GLOBALS['post_meta'][$id][$key] ?? ''; }
function update_post_meta($id, $key, $value) { $GLOBALS['post_meta'][$id][$key] = $value; return true; }
function get_post_type($id) { return in_array($id, [77, 78, 79, 80], true) ? 'wpie_order' : false; }
function current_time($type, $gmt = false) { return '2026-12-29 12:00:00'; }
function wp_parse_url($url, $component = -1) { return parse_url($url, $component); }
function wp_remote_request($url, $args = []) {
    $GLOBALS['http_calls'][] = ['url' => $url, 'args' => $args];
    $next = array_shift($GLOBALS['http_responses']);
    return $next ?? ['response' => ['code' => 200], 'body' => '{}'];
}
function wp_remote_retrieve_response_code($response) { return $response['response']['code'] ?? 0; }
function wp_remote_retrieve_body($response) { return $response['body'] ?? ''; }
function is_wp_error($value) { return $value instanceof WP_Error; }
class WP_Error {
    private $code; private $message;
    public function __construct($code, $message = '') { $this->code = $code; $this->message = $message; }
    public function get_error_code() { return $this->code; }
    public function get_error_message() { return $this->message; }
}
class WPIE_Gateway_Admin {
    public static function platform_credential($provider, $field) { return $GLOBALS['credentials'][$field] ?? ''; }
}
require dirname(__DIR__) . '/includes/class-wpie-wepayments.php';

function check($condition, $message) {
    if (!$condition) { fwrite(STDERR, "FAIL: {$message}\n"); exit(1); }
    echo "PASS: {$message}\n";
}
function response($payload, $code = 200) {
    return ['response' => ['code' => $code], 'body' => json_encode($payload)];
}

$GLOBALS['credentials'] = ['api_key' => 'sandbox-key', 'webhook_secret' => 'sandbox-secret'];
$GLOBALS['wp_options'] = ['wpie_gateway_admin' => ['wepayments' => [
    'enabled' => 1, 'commercial_approved' => 1, 'technical_approved' => 1,
    'multi_organizer_authorized' => 1, 'merchant_model_confirmed' => 1,
    'wallet_settlement_confirmed' => 1, 'webhook_registered' => 1,
    'payout_authorized' => 1, 'environment' => 'sandbox'
]]];
$GLOBALS['post_meta'] = [];
$GLOBALS['http_calls'] = [];
$GLOBALS['http_responses'] = [];

$GLOBALS['http_responses'][] = response([]);
$GLOBALS['http_responses'][] = response(['id' => 31]);
$GLOBALS['http_responses'][] = response([[
    'id' => 31,
    'url' => 'https://sandbox.example.test/wp-json/wpie/v1/wepayments-webhook',
    'events' => ['payin', 'payout'],
    'secret' => 'sandbox-secret'
]]);
$registered = WPIE_WEPayments::register_webhooks();
check($registered === true, 'Webhook registration creates and independently verifies Payin/Payout HMAC subscription');
check(!empty($GLOBALS['wp_options']['wpie_gateway_admin']['wepayments']['webhook_registered']), 'Webhook gate is persisted only after provider verification');
$webhook_call = end($GLOBALS['http_calls']);
check($webhook_call['args']['method'] === 'GET', 'Webhook registration performs a final verification query');

$valid_payin = ['id'=>501,'invoice'=>'WPIE-77','amount'=>2500,'paid_amount'=>2500,'status'=>['id'=>4],'currency'=>['code'=>'BRL'],'merchant'=>['id'=>12],'payment_method'=>'pix'];
check(WPIE_WEPayments::is_confirmed_payin($valid_payin,501,'WPIE-77',2500,12), 'Payin reconciliation accepts exact credited transaction');
$wrong_payin = $valid_payin; $wrong_payin['amount'] = 2499;
check(!WPIE_WEPayments::is_confirmed_payin($wrong_payin,501,'WPIE-77',2500,12), 'Payin reconciliation rejects amount mismatch');
$wrong_payin = $valid_payin; $wrong_payin['merchant']['id'] = 99;
check(!WPIE_WEPayments::is_confirmed_payin($wrong_payin,501,'WPIE-77',2500,12), 'Payin reconciliation rejects merchant mismatch');
$wrong_payin = $valid_payin; $wrong_payin['status']['id'] = 1;
check(!WPIE_WEPayments::is_confirmed_payin($wrong_payin,501,'WPIE-77',2500,12), 'Payin reconciliation rejects non-final status');
$wrong_payin = $valid_payin; $wrong_payin['id'] = 502;
check(!WPIE_WEPayments::is_confirmed_payin($wrong_payin,501,'WPIE-77',2500,12), 'Payin reconciliation rejects provider ID mismatch');
$wrong_payin = $valid_payin; $wrong_payin['invoice'] = 'WPIE-78';
check(!WPIE_WEPayments::is_confirmed_payin($wrong_payin,501,'WPIE-77',2500,12), 'Payin reconciliation rejects invoice mismatch');
$wrong_payin = $valid_payin; $wrong_payin['paid_amount'] = 2499;
check(!WPIE_WEPayments::is_confirmed_payin($wrong_payin,501,'WPIE-77',2500,12), 'Payin reconciliation rejects underpayment');
$wrong_payin = $valid_payin; $wrong_payin['currency']['code'] = 'USD';
check(!WPIE_WEPayments::is_confirmed_payin($wrong_payin,501,'WPIE-77',2500,12), 'Payin reconciliation rejects currency mismatch');
$wrong_payin = $valid_payin; $wrong_payin['payment_method'] = 'boleto';
check(!WPIE_WEPayments::is_confirmed_payin($wrong_payin,501,'WPIE-77',2500,12), 'Payin reconciliation rejects non-Pix payment');

$valid_payout = ['id'=>901,'invoice'=>'WPIE-PAYOUT-77','amount'=>1250,'merchant_id'=>12,'status'=>['id'=>3]];
check(WPIE_WEPayments::is_paid_payout($valid_payout,901,'WPIE-PAYOUT-77',1250,12), 'Payout reconciliation accepts final paid transaction');
$wrong_payout = $valid_payout; $wrong_payout['amount'] = 1249;
check(!WPIE_WEPayments::is_paid_payout($wrong_payout,901,'WPIE-PAYOUT-77',1250,12), 'Payout reconciliation rejects amount mismatch');
$wrong_payout = $valid_payout; $wrong_payout['status']['id'] = 2;
check(!WPIE_WEPayments::is_paid_payout($wrong_payout,901,'WPIE-PAYOUT-77',1250,12), 'Payout reconciliation rejects non-final status');
$wrong_payout = $valid_payout; $wrong_payout['id'] = 902;
check(!WPIE_WEPayments::is_paid_payout($wrong_payout,901,'WPIE-PAYOUT-77',1250,12), 'Payout reconciliation rejects provider ID mismatch');
$wrong_payout = $valid_payout; $wrong_payout['invoice'] = 'WPIE-PAYOUT-78';
check(!WPIE_WEPayments::is_paid_payout($wrong_payout,901,'WPIE-PAYOUT-77',1250,12), 'Payout reconciliation rejects invoice mismatch');
$wrong_payout = $valid_payout; $wrong_payout['merchant_id'] = 99;
check(!WPIE_WEPayments::is_paid_payout($wrong_payout,901,'WPIE-PAYOUT-77',1250,12), 'Payout reconciliation rejects merchant mismatch');


$timestamp = (string) time();
$raw = '{"event":"payin"}';
$signature = hash_hmac('sha256', $raw . $timestamp, 'sandbox-secret');
check(WPIE_WEPayments::verify_webhook($raw, $timestamp, $signature), 'HMAC accepts valid raw-body + timestamp signature');
check(!WPIE_WEPayments::verify_webhook($raw, $timestamp, strtoupper($signature) . '00'), 'HMAC rejects altered signature');
check(!WPIE_WEPayments::verify_webhook($raw, (string)(time() - 301), hash_hmac('sha256', $raw . (string)(time() - 301), 'sandbox-secret')), 'HMAC rejects timestamps outside five-minute window');
check(!WPIE_WEPayments::verify_webhook('', $timestamp, $signature), 'HMAC rejects empty body');

$GLOBALS['http_responses'][] = response([
    'id' => 501, 'payment_page' => 'https://sandbox.example.test/pay/501',
    'invoice' => 'WPIE-77', 'amount' => 2500, 'merchant' => ['id' => 12],
    'status' => ['name' => 'Created']
]);
$payin = WPIE_WEPayments::create_payin(77, 12, 'Comprador Teste', 'buyer@example.test', '12345678901', 2500);
check(is_array($payin) && (int)$payin['id'] === 501, 'Payin accepts matching sandbox response');
$last = end($GLOBALS['http_calls']);
$payload = json_decode($last['args']['body'] ?? '{}', true);
check(str_ends_with($last['url'], '/v2/payin/payments'), 'Payin uses documented create endpoint');
check(($payload['amount'] ?? null) === 2500 && ($payload['merchant_id'] ?? null) === 12, 'Payin sends amount in cents and selected merchant');
check(($GLOBALS['post_meta'][77]['_wpie_wepayments_charge_id'] ?? 0) === 501, 'Payin stores provider charge ID against order');

$GLOBALS['http_responses'][] = response(['id' => 501, 'status' => ['id' => 4, 'name' => 'CREDITED']]);
$payin_lookup = WPIE_WEPayments::get_payin(501);
check(is_array($payin_lookup) && (int)$payin_lookup['id'] === 501, 'Payin status lookup returns provider response');
$last = end($GLOBALS['http_calls']);
check(str_ends_with($last['url'], '/v2/payin/payments/501'), 'Payin lookup uses documented unique-charge endpoint');

$GLOBALS['http_responses'][] = response(['id' => 901, 'status' => ['name' => 'Created']]);
$payout = WPIE_WEPayments::create_payout(77, 12, 1250, 'Beneficiario Teste', '12345678901', 'teste@example.test');
check(is_array($payout) && (int)$payout['id'] === 901, 'Payout accepts provider transfer ID');
$last = end($GLOBALS['http_calls']);
$payload = json_decode($last['args']['body'] ?? '{}', true);
check(str_ends_with($last['url'], '/v2/payout/transfers'), 'Payout uses documented create endpoint');
check(($payload['amount'] ?? null) === 12.5, 'Payout sends amount in decimal currency units');
$call_count = count($GLOBALS['http_calls']);
$duplicate = WPIE_WEPayments::create_payout(77, 12, 1250, 'Beneficiario Teste', '12345678901', 'teste@example.test');
check($duplicate instanceof WP_Error && $duplicate->get_error_code() === 'wpie_wepayments_payout_duplicate', 'Payout duplicate is blocked before another API request');
check(count($GLOBALS['http_calls']) === $call_count, 'Duplicate Payout does not call provider again');

$GLOBALS['http_responses'][] = response(['id' => 901, 'status' => ['id' => 3, 'name' => 'Paid']]);
$lookup = WPIE_WEPayments::get_payout(901);
check(is_array($lookup) && (int)$lookup['id'] === 901, 'Payout status lookup returns provider response');
$last = end($GLOBALS['http_calls']);
check(str_ends_with($last['url'], '/v2/payout/payments/901'), 'Payout lookup uses documented unique-payment endpoint');

$GLOBALS['post_meta'][79] = ['_wpie_wepayments_payout_invoice'=>'WPIE-PAYOUT-79','_wpie_wepayments_payout_amount_cents'=>1250,'_wpie_wepayments_payout_merchant_id'=>12];
$GLOBALS['http_responses'][] = response(['id'=>991,'invoice'=>'WPIE-PAYOUT-79','amount'=>1250,'merchant_id'=>12,'status'=>['id'=>3,'name'=>'Paid']]);
$reconciled = WPIE_WEPayments::reconcile_payout(79, 991);
check(is_array($reconciled) && $reconciled['status'] === 'paid', 'Manual Payout reconciliation confirms paid transfer by provider lookup');
check(($GLOBALS['post_meta'][79]['_wpie_wepayments_payout_id'] ?? 0) === 991, 'Manual reconciliation stores verified provider transfer ID');
check(($GLOBALS['post_meta'][79]['_wpie_wepayments_payout_status'] ?? '') === 'paid', 'Manual reconciliation persists final paid status');
check(($GLOBALS['post_meta'][79]['_wpie_wepayments_payout_paid_at'] ?? '') !== '', 'Manual reconciliation records paid timestamp');

$GLOBALS['post_meta'][80] = ['_wpie_wepayments_payout_invoice'=>'WPIE-PAYOUT-80','_wpie_wepayments_payout_amount_cents'=>1250,'_wpie_wepayments_payout_merchant_id'=>12];
$GLOBALS['http_responses'][] = response(['id'=>992,'invoice'=>'WPIE-PAYOUT-80','amount'=>1250,'merchant_id'=>12,'status'=>['id'=>1,'name'=>'Processing']]);
$pending_reconcile = WPIE_WEPayments::reconcile_payout(80, 992);
check(is_array($pending_reconcile) && $pending_reconcile['status'] === 'pending', 'Manual reconciliation leaves non-final Payout pending');
check(($GLOBALS['post_meta'][80]['_wpie_wepayments_payout_status'] ?? '') === 'Processing', 'Manual reconciliation records provider pending status');

$GLOBALS['http_responses'][] = response(['id'=>992,'invoice'=>'WPIE-PAYOUT-80','amount'=>1250,'merchant_id'=>99,'status'=>['id'=>3,'name'=>'Paid']]);
$mismatch = WPIE_WEPayments::reconcile_payout(80, 992);
check($mismatch instanceof WP_Error && $mismatch->get_error_code() === 'wpie_wepayments_reconcile_mismatch', 'Manual reconciliation rejects mismatched merchant');
check(($GLOBALS['post_meta'][80]['_wpie_wepayments_payout_id'] ?? 0) === 992, 'Mismatched transfer ID is not linked to the order');


$GLOBALS['http_responses'][] = response(['message' => 'temporary provider failure'], 503);
$uncertain = WPIE_WEPayments::create_payout(78, 12, 1250, 'Beneficiario Teste', '12345678901', 'teste@example.test');
check($uncertain instanceof WP_Error, 'Payout API failure is surfaced without assuming transfer failure');
check(($GLOBALS['post_meta'][78]['_wpie_wepayments_payout_status'] ?? '') === 'request_error_manual_reconciliation_required', 'Uncertain Payout outcome is marked for manual reconciliation');
$before_retry = count($GLOBALS['http_calls']);
$retry = WPIE_WEPayments::create_payout(78, 12, 1250, 'Beneficiario Teste', '12345678901', 'teste@example.test');
check($retry instanceof WP_Error && $retry->get_error_code() === 'wpie_wepayments_payout_duplicate', 'Uncertain Payout cannot be blindly retried');
check(count($GLOBALS['http_calls']) === $before_retry, 'Blocked uncertain Payout retry makes no second provider request');

echo "All WEpayments deterministic smoke tests passed. No external API was contacted.\n";
