<?php
if (!defined('ABSPATH')) { exit; }

/**
 * Checkout and event commerce. Real split requires each organizer to authorize
 * the marketplace through Mercado Pago OAuth; platform credentials are constants.
 */
final class WPIE_Commerce {
    private const ORDER_TYPE = 'wpie_order';
    private const SECTOR_META = '_wpie_sectors';
    private const DISCOUNT_META = '_wpie_discount_codes';
    private const MODES = ['tickets', 'tables', 'both'];

    public function __construct() {
        add_action('init', [$this, 'maybe_upgrade'], 20);
        add_action('init', [$this, 'register_types']);
        add_action('add_meta_boxes', [$this, 'add_event_metabox']);
        add_action('save_post_wpie_event', [$this, 'save_event_metabox']);
        add_filter('the_content', [$this, 'append_purchase_form'], 30);
        add_action('admin_post_wpie_buy', [$this, 'create_checkout']);
        add_action('admin_post_wpie_confirm_manual_payment', [$this, 'confirm_manual_payment']);
        add_action('admin_post_wpie_cancel_table_reservation', [$this, 'cancel_table_reservation']);
        add_action('admin_post_wpie_save_discount', [$this, 'save_discount_code']);
        add_action('admin_post_wpie_save_payment_settings', [$this, 'save_payment_settings']);
        add_action('admin_post_wpie_save_event_payment', [$this, 'save_event_payment']);
        add_action('admin_post_nopriv_wpie_buy', [$this, 'require_login']);
        add_action('admin_post_wpie_mp_connect', [$this, 'start_oauth']);
        add_action('admin_post_nopriv_wpie_mp_oauth_callback', [$this, 'oauth_callback']);
        add_action('admin_post_wpie_mp_oauth_callback', [$this, 'oauth_callback']);
        add_action('rest_api_init', [$this, 'register_routes']);
        add_action('wpie_celcoin_poll_order', [$this, 'poll_celcoin_order']);
        add_action('wpie_efi_of_poll_order', [$this, 'poll_efi_of_order']);
        add_action('wpie_trio_process_webhook', [$this, 'process_trio_webhook']);
        add_action('wpie_stone_poll_order', [$this, 'poll_stone_order']);
        add_shortcode('wpie_area_usuario', [$this, 'render_account_area']);
        add_filter('wp_nav_menu_items', [$this, 'append_account_menu_items'], 20, 2);
        add_shortcode('wpie_checkin', [$this, 'render_scanner']);
        add_action('wp_enqueue_scripts', [$this, 'register_assets']);
        add_action('wpie_expire_orders', [$this, 'expire_pending_orders']);
        add_action('show_user_profile', [$this, 'profile_fields']);
        add_action('edit_user_profile', [$this, 'profile_fields']);
        add_action('personal_options_update', [$this, 'save_profile_fields']);
        add_action('edit_user_profile_update', [$this, 'save_profile_fields']);
    }

    public static function activate(): void {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $table = $wpdb->prefix . 'wpie_inventory';
        $discount_table = $wpdb->prefix . 'wpie_discount_inventory';
        $table_reservations = $wpdb->prefix . 'wpie_table_reservations';
        $charset = $wpdb->get_charset_collate();
        dbDelta("CREATE TABLE {$table} (
            event_id bigint(20) unsigned NOT NULL,
            sector_key varchar(64) NOT NULL,
            capacity int(10) unsigned NOT NULL DEFAULT 0,
            sold int(10) unsigned NOT NULL DEFAULT 0,
            reserved int(10) unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY  (event_id,sector_key)
        ) {$charset};");
        dbDelta("CREATE TABLE {$discount_table} (
            event_id bigint(20) unsigned NOT NULL,
            code_key varchar(64) NOT NULL,
            capacity int(10) unsigned NOT NULL DEFAULT 0,
            sold int(10) unsigned NOT NULL DEFAULT 0,
            reserved int(10) unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY  (event_id,code_key)
        ) {$charset};");
        dbDelta("CREATE TABLE {$table_reservations} (
            event_id bigint(20) unsigned NOT NULL,
            table_number smallint(5) unsigned NOT NULL,
            order_id bigint(20) unsigned NOT NULL DEFAULT 0,
            status varchar(16) NOT NULL DEFAULT 'released',
            expires_at bigint(20) unsigned NOT NULL DEFAULT 0,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (event_id,table_number),
            KEY order_id (order_id),
            KEY status_expires (status,expires_at)
        ) {$charset};");
        update_option('wpie_db_version', '1.2.0');
        if (!wp_next_scheduled('wpie_expire_orders')) {
            wp_schedule_event(time() + 300, 'hourly', 'wpie_expire_orders');
        }
    }

    public function maybe_upgrade(): void {
        if (get_option('wpie_db_version') !== '1.2.0') {
            self::activate();
            $events=get_posts(['post_type'=>'wpie_event','post_status'=>'any','numberposts'=>-1]);
            foreach ($events as $event) { $sectors=get_post_meta($event->ID,self::SECTOR_META,true); if (is_array($sectors) && $sectors) { $this->sync_inventory($event->ID,$sectors); } }
            $this->migrate_legacy_table_reservations();
        }
    }

    /**
     * Preserve table selections from pending orders created before exclusive
     * reservations were introduced. Conflicting legacy orders remain unpaid and
     * are routed to manual review if a provider later reports settlement.
     */
    private function migrate_legacy_table_reservations(): void {
        $orders = get_posts([
            'post_type' => self::ORDER_TYPE,
            'post_status' => 'publish',
            'numberposts' => -1,
            'fields' => 'ids',
            'meta_query' => [
                'relation' => 'AND',
                ['key' => '_wpie_order_status', 'value' => ['pending','pending_manual'], 'compare' => 'IN'],
                ['key' => '_wpie_selected_tables', 'compare' => 'EXISTS'],
            ],
        ]);
        foreach ($orders as $order_id) {
            if (get_post_meta($order_id, '_wpie_table_reservation_version', true) === '1') { continue; }
            $event_id = (int)get_post_meta($order_id, '_wpie_event_id', true);
            $numbers = get_post_meta($order_id, '_wpie_selected_tables', true);
            $expires = (int)get_post_meta($order_id, '_wpie_expires_at', true);
            if ($event_id > 0 && is_array($numbers) && $numbers && $expires >= time()) {
                if (!$this->reserve_table_numbers($event_id, (int)$order_id, $numbers, $expires)) {
                    update_post_meta($order_id, '_wpie_table_reservation_error', 'legacy_table_conflict');
                }
            }
            update_post_meta($order_id, '_wpie_table_reservation_version', '1');
        }
    }

    public function register_types(): void {
        register_post_type('wpie_ticket', [
            'labels' => ['name' => __('Ingressos emitidos', 'wp-ingresso-evento'), 'singular_name' => __('Ingresso', 'wp-ingresso-evento')],
            'public' => false, 'show_ui' => true, 'supports' => ['title', 'author'], 'menu_icon' => 'dashicons-tickets-alt',
        ]);
        register_post_type(self::ORDER_TYPE, [
            'labels' => ['name' => __('Pedidos', 'wp-ingresso-evento'), 'singular_name' => __('Pedido', 'wp-ingresso-evento')],
            'public' => false, 'show_ui' => true, 'supports' => ['title', 'author'], 'menu_icon' => 'dashicons-cart',
        ]);
    }

    public function register_assets(): void {
        wp_register_style('wpie-public', WPIE_URL . 'assets/css/public.css', [], WPIE_VERSION);
        wp_register_script('wpie-commerce', WPIE_URL . 'assets/js/commerce.js', [], WPIE_VERSION, true);
    }

    public function add_event_metabox(): void {
        add_meta_box('wpie-sales', __('Venda de ingressos e mesas', 'wp-ingresso-evento'), [$this, 'render_event_metabox'], 'wpie_event', 'normal', 'high');
    }

    public function render_event_metabox(WP_Post $post): void {
        if (!current_user_can('edit_post', $post->ID)) { return; }
        wp_nonce_field('wpie_save_sales', 'wpie_sales_nonce');
        $mode = get_post_meta($post->ID, '_wpie_sales_mode', true) ?: 'tickets';
        $sectors = get_post_meta($post->ID, self::SECTOR_META, true);
        if (!is_array($sectors) || !$sectors) {
            $sectors = [
                ['key'=>'popular','name'=>'Popular','kind'=>'ticket','price'=>0,'capacity'=>0],
                ['key'=>'pista','name'=>'Pista','kind'=>'ticket','price'=>0,'capacity'=>0],
                ['key'=>'vip','name'=>'VIP','kind'=>'ticket','price'=>0,'capacity'=>0],
                ['key'=>'elite','name'=>'Elite','kind'=>'ticket','price'=>0,'capacity'=>0],
                ['key'=>'front-stage','name'=>'Front-stage','kind'=>'ticket','price'=>0,'capacity'=>0],
                ['key'=>'camarote-avulso','name'=>'Camarote avulso','kind'=>'table','price'=>0,'capacity'=>0],
                ['key'=>'camarote-grupo','name'=>'Camarote grupo','kind'=>'table','price'=>0,'capacity'=>0],
            ];
        }
        echo '<p><label><strong>' . esc_html__('Modalidade de venda', 'wp-ingresso-evento') . '</strong><br><select name="wpie_sales_mode">';
        foreach (['tickets'=>__('Somente ingressos','wp-ingresso-evento'),'tables'=>__('Somente mesas','wp-ingresso-evento'),'both'=>__('Ingressos e mesas','wp-ingresso-evento')] as $value=>$label) {
            echo '<option value="' . esc_attr($value) . '" ' . selected($mode, $value, false) . '>' . esc_html($label) . '</option>';
        }
        echo '</select></label></p>';
        echo '<p>' . esc_html__('Configure um setor por linha no formato: identificador | nome | ingresso/mesa | preço em reais | quantidade disponível. Quantidade 0 significa ilimitada.', 'wp-ingresso-evento') . '</p>';
        echo '<textarea name="wpie_sectors_text" rows="10" style="width:100%;font-family:monospace">';
        foreach ($sectors as $sector) {
            echo esc_textarea(implode(' | ', [$sector['key'], $sector['name'], $sector['kind'], number_format((float)$sector['price'], 2, '.', ''), (int)$sector['capacity']])) . "\n";
        }
        echo '</textarea><p class="description">' . esc_html__('Exemplos: popular | Popular | ingresso | 50.00 | 500; camarote-grupo | Camarote grupo | mesa | 800.00 | 20. Os preços são por ingresso ou por mesa.', 'wp-ingresso-evento') . '</p>';
        $layout = get_post_meta($post->ID, '_wpie_event_layout', true);
        if (!is_array($layout)) $layout = [];
        $rows = max(1, min(30, (int)($layout['rows'] ?? 8)));
        $cols = max(1, min(30, (int)($layout['cols'] ?? 12)));
        $cells = is_array($layout['cells'] ?? null) ? $layout['cells'] : [];
        if (($layout['mode'] ?? 'grid') === 'automatic') {
            $cells = [];
            $sw = max(1, min(12, (int)($layout['stage_width'] ?? 3))); $sh = max(1, min(8, (int)($layout['stage_height'] ?? 1)));
            $sp = $layout['stage_position'] ?? 'top';
            $sr = $sp === 'top' ? 0 : ($sp === 'bottom' ? max(0, $rows-$sh) : (int)floor(($rows-$sh)/2));
            $sc = $sp === 'left' ? 0 : ($sp === 'right' ? max(0, $cols-$sw) : (int)floor(($cols-$sw)/2));
            for ($r=$sr; $r<min($rows,$sr+$sh); $r++) for ($c=$sc; $c<min($cols,$sc+$sw); $c++) $cells[$r.','.$c]='stage';
            if (!empty($layout['dance_enabled'])) {
                $dw=max(1,min($cols,(int)($layout['dance_width']??4))); $dh=max(1,min($rows,(int)($layout['dance_height']??2)));
                $dp=$layout['dance_position']??'center'; $dr=$dp==='front'?max(0,$rows-$dh-1):($dp==='back'?1:(int)floor(($rows-$dh)/2));
                $dc=$dp==='left'?1:($dp==='right'?max(0,$cols-$dw-1):(int)floor(($cols-$dw)/2));
                for($r=$dr;$r<min($rows,$dr+$dh);$r++) for($c=$dc;$c<min($cols,$dc+$dw);$c++) $cells[$r.','.$c]='dance';
            }
            $target=max(0,min(400,(int)($layout['table_rows']??3)*(int)($layout['table_cols']??4))); $placed=0;
            for($r=0;$r<$rows&&$placed<$target;$r++) for($c=0;$c<$cols&&$placed<$target;$c++){
                $key=$r.','.$c; if(isset($cells[$key])||$r%2!==0||$c%2!==0) continue;
                if(!empty($layout['tables_around_dance'])&&!empty($layout['dance_enabled'])&&abs($r-(int)floor($rows/2))<=2&&abs($c-(int)floor($cols/2))<=3) continue;
                $cells[$key]='table'; $placed++;
            }
        }
        $table_cells=array_filter($cells,static fn($kind)=>$kind==='table');
        echo '<div class="wpie-admin-sales-map" data-sales-map'.($mode==='tickets'?' hidden':'').'><h3>'.esc_html__('Mapa de mesas do evento','wp-ingresso-evento').'</h3>';
        if (!$table_cells) {
            echo '<p class="notice notice-warning inline">'.esc_html__('Nenhuma mesa foi encontrada. Configure as mesas na caixa “Disposição do espaço e das mesas” e atualize o evento.','wp-ingresso-evento').'</p>';
            echo '<p><a class="button" href="#wpie-layout-editor">'.esc_html__('Ir para disposição do salão','wp-ingresso-evento').'</a></p>';
        } else {
            echo '<p class="description">'.sprintf(esc_html__('%d mesas identificadas na disposição salva.','wp-ingresso-evento'),count($table_cells)).'</p>';
            echo '<div class="wpie-sales-map-grid" style="grid-template-columns:repeat('.esc_attr($cols).',minmax(22px,1fr))">';
            for($r=0;$r<$rows;$r++) for($c=0;$c<$cols;$c++){
                $kind=$cells[$r.','.$c]??''; $class=$kind==='table'?'is-table':($kind==='stage'?'is-stage':($kind==='dance'?'is-dance':'is-empty'));
                $symbol=$kind==='table'?'M':($kind==='stage'?'PALCO':($kind==='dance'?'DANÇA':''));
                echo '<span class="wpie-sales-map-cell '.esc_attr($class).'">'.esc_html($symbol).'</span>';
            }
            echo '</div><p class="wpie-sales-map-legend">M = Mesa &nbsp; | &nbsp; PALCO = Palco &nbsp; | &nbsp; DANÇA = Pista</p>';
        }
        echo '</div>';
        echo '<style>.wpie-admin-sales-map{margin:18px 0;padding:16px;background:#f6f7f7;border:1px solid #c3c4c7;border-radius:6px}.wpie-admin-sales-map[hidden]{display:none!important}.wpie-sales-map-grid{display:grid;gap:4px;max-width:100%;overflow:auto;padding:10px;background:#e8e5df;border-radius:5px}.wpie-sales-map-cell{min-width:0;min-height:27px;display:flex;align-items:center;justify-content:center;border:1px solid #d0d0d0;border-radius:4px;background:#fff;font-size:9px;overflow:hidden}.wpie-sales-map-cell.is-table{min-height:32px;margin:2px;border-radius:50%;background:#dbeafe;border:2px solid #60a5fa;color:#1e3a8a;font-weight:700}.wpie-sales-map-cell.is-stage{background:#334155;color:#fff;border-color:#1e293b}.wpie-sales-map-cell.is-dance{background:#fce7f3;border-color:#ec4899;color:#9d174d}</style>';
        echo '<script>(function(){const s=document.querySelector("select[name=wpie_sales_mode]"),m=document.querySelector("[data-sales-map]");if(!s||!m||m.dataset.bound)return;m.dataset.bound="1";const f=()=>m.hidden=s.value==="tickets";s.addEventListener("change",f);f()})();</script>';
    }

    public function save_event_metabox(int $post_id): void {
        if (!isset($_POST['wpie_sales_nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['wpie_sales_nonce'])), 'wpie_save_sales')) { return; }
        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) { return; }
        if (!current_user_can('edit_post', $post_id)) { return; }
        $mode = sanitize_key(wp_unslash($_POST['wpie_sales_mode'] ?? 'tickets'));
        if (!in_array($mode, self::MODES, true)) { $mode = 'tickets'; }
        update_post_meta($post_id, '_wpie_sales_mode', $mode);
        $lines = preg_split('/\r\n|\r|\n/', (string) wp_unslash($_POST['wpie_sectors_text'] ?? ''));
        $sectors = [];
        foreach ($lines as $line) {
            $parts = array_map('trim', explode('|', $line));
            if (count($parts) < 5) { continue; }
            [$key,$name,$kind,$price,$capacity] = array_pad($parts, 5, '');
            $key = sanitize_key($key); $name = sanitize_text_field($name);
            $kind = ($kind === 'mesa' || $kind === 'table') ? 'table' : 'ticket';
            $price = is_numeric(str_replace(',', '.', $price)) ? (float) str_replace(',', '.', $price) : -1;
            $capacity = absint($capacity);
            if (!$key || !$name || $price < 0 || isset($sectors[$key])) { continue; }
            $sectors[$key] = ['key'=>$key,'name'=>$name,'kind'=>$kind,'price'=>round($price,2),'capacity'=>$capacity];
        }
        update_post_meta($post_id, self::SECTOR_META, array_values($sectors));
        $this->sync_inventory($post_id, array_values($sectors));
    }

    public function save_discount_code(): void {
        if (!is_user_logged_in()) { auth_redirect(); exit; }
        $event_id = absint($_POST['event_id'] ?? 0);
        $nonce = sanitize_text_field(wp_unslash($_POST['wpie_discount_nonce'] ?? ''));
        $event = get_post($event_id);
        if (!$event_id || !$event || $event->post_type !== 'wpie_event' || (int)$event->post_author !== get_current_user_id() ||
            !wp_verify_nonce($nonce, 'wpie_discount_' . $event_id) || !current_user_can('edit_post', $event_id)) {
            wp_die(esc_html__('Não foi possível validar o cadastro do desconto.', 'wp-ingresso-evento'), 403);
        }
        $code = strtoupper(sanitize_text_field(wp_unslash($_POST['discount_code'] ?? '')));
        $code_key = sanitize_key(strtolower($code));
        $type = sanitize_key(wp_unslash($_POST['discount_type'] ?? 'percent'));
        $amount_raw = str_replace(',', '.', sanitize_text_field(wp_unslash($_POST['discount_amount'] ?? '')));
        $amount = is_numeric($amount_raw) ? (float)$amount_raw : 0;
        $capacity = absint($_POST['discount_quantity'] ?? 0);
        $applies_to = sanitize_key(wp_unslash($_POST['discount_applies_to'] ?? 'both'));
        if (!$code_key || strlen($code_key) > 64 || !in_array($type, ['percent','fixed'], true) ||
            !in_array($applies_to, ['ticket','table','both'], true) || $amount <= 0 || $capacity < 1 ||
            ($type === 'percent' && $amount > 100)) {
            wp_die(esc_html__('Informe um código válido, desconto maior que zero e quantidade disponível maior que zero. Percentuais devem ser de até 100%.', 'wp-ingresso-evento'), 400);
        }
        global $wpdb;
        $table = $wpdb->prefix . 'wpie_discount_inventory';
        $existing = $wpdb->get_row($wpdb->prepare("SELECT sold,reserved FROM {$table} WHERE event_id=%d AND code_key=%s", $event_id, $code_key), ARRAY_A);
        $effective_capacity = max($capacity, (int)($existing['sold'] ?? 0) + (int)($existing['reserved'] ?? 0));
        $codes = get_post_meta($event_id, self::DISCOUNT_META, true);
        if (!is_array($codes)) { $codes = []; }
        $codes[$code_key] = ['code'=>$code,'type'=>$type,'amount'=>round($amount,2),'capacity'=>$effective_capacity,'applies_to'=>$applies_to];
        update_post_meta($event_id, self::DISCOUNT_META, $codes);
        $wpdb->query($wpdb->prepare(
            "INSERT INTO {$table} (event_id,code_key,capacity,sold,reserved) VALUES (%d,%s,%d,0,0)
             ON DUPLICATE KEY UPDATE capacity=GREATEST(VALUES(capacity),sold+reserved)",
            $event_id, $code_key, $effective_capacity
        ));
        $redirect = wp_get_referer() ?: home_url('/');
        wp_safe_redirect(add_query_arg(['wpie_tab'=>'eventos','wpie_discount_saved'=>'1'], $redirect));
        exit;
    }

    private function sync_inventory(int $event_id, array $sectors): void {
        global $wpdb;
        $table = $wpdb->prefix . 'wpie_inventory';
        foreach ($sectors as $sector) {
            $wpdb->query($wpdb->prepare(
                "INSERT INTO {$table} (event_id,sector_key,capacity,sold,reserved) VALUES (%d,%s,%d,0,0)
                 ON DUPLICATE KEY UPDATE capacity=VALUES(capacity)",
                $event_id, $sector['key'], $sector['capacity']
            ));
        }
    }

    /**
     * Return only checkout methods whose adapter, provider approval and receiver data
     * are ready. The same resolver is used by the public form and order submission.
     */
    private function get_available_payment_methods(int $event_id, int $organizer_id, array $profiles): array {
        $event_profiles = get_post_meta($event_id, '_wpie_receiver_profiles', true);
        if (is_array($event_profiles)) {
            foreach ($event_profiles as $key => $values) {
                if (is_array($values)) { $profiles[$key] = array_merge((array)($profiles[$key] ?? []), array_filter($values, static fn($v) => $v !== '' && $v !== null)); }
            }
        }
        $gateway_admin = get_option('wpie_gateway_admin', []);
        $methods = [];
        $add = static function(string $key, string $label, string $description = '', bool $cpf = false) use (&$methods): void {
            $methods[$key] = ['label' => $label, 'description' => $description, 'buyer_cpf' => $cpf];
        };
        $approved = static function(string $key) use ($gateway_admin): bool {
            if (!is_array($gateway_admin) || empty($gateway_admin[$key])) { return true; }
            return !empty($gateway_admin[$key]['enabled']) && !empty($gateway_admin[$key]['commercial_approved']) && !empty($gateway_admin[$key]['technical_approved']);
        };

        $mp_token = $this->get_organizer_token($organizer_id, $event_id);
        if ($mp_token && $approved('mercadopago')) {
            $add('mercadopago', __('Pagamento online (Mercado Pago)', 'wp-ingresso-evento'));
        }
        $pix = (array)($profiles['mercadopago'] ?? []);
        if (!empty($pix['pix_key']) && !empty($pix['pix_name']) && !empty($pix['pix_city'])) {
            $add('pix_manual', __('PIX direto ao organizador (confirmação manual)', 'wp-ingresso-evento'), __('O organizador conferirá o crédito manualmente. A taxa da plataforma deverá ser acertada separadamente.', 'wp-ingresso-evento'));
        }
        if (class_exists('WPIE_Efi_Pix') && WPIE_Efi_Pix::configured($organizer_id, $event_id)) {
            $add('efi', __('Efí Bank — Pix com QR Code e Copia e Cola', 'wp-ingresso-evento'), __('Confirmação automática após consulta autenticada à Efí; sem split automático neste fluxo.'));
        }
        if (class_exists('WPIE_OpenPix') && WPIE_OpenPix::configured($organizer_id, $event_id)) {
            $add('openpix', __('OpenPix / Woovi — Pix com QR Code e Copia e Cola', 'wp-ingresso-evento'), __('Confirmação automática após webhook autenticado e consulta da cobrança; sem split automático.'));
        }
        $wp_profile = (array)($profiles['wepayments'] ?? []);
        if (class_exists('WPIE_WEPayments') && WPIE_WEPayments::configured() && !empty($wp_profile['account_id'])) {
            $add('wepayments', __('WEpayments — Pix (Payin)', 'wp-ingresso-evento'), __('Cobrança criada no Merchant ID configurado; confirmação após CREDITED e conciliação autenticada.', 'wp-ingresso-evento'), true);
        }
        $itp = (array)($profiles['celcoin_itp'] ?? []);
        foreach (['itp_cpf_cnpj','itp_pix_key','itp_name','itp_account_type','itp_ispb','itp_issuer','itp_account_number'] as $field) { $itp[$field] = WPIE_Celcoin_ITP::decrypt((string)($itp[$field] ?? '')); }
        if (class_exists('WPIE_Celcoin_ITP') && WPIE_Celcoin_ITP::configured() && !empty($itp['itp_cpf_cnpj']) && !empty($itp['itp_pix_key']) && !empty($itp['itp_name']) && !empty($itp['itp_account_type']) && !empty($itp['itp_ispb']) && !empty($itp['itp_issuer']) && !empty($itp['itp_account_number'])) {
            $add('celcoin_itp', __('Open Finance — Pix via Celcoin', 'wp-ingresso-evento'), __('Redirecionamento bancário com confirmação após liquidação (ACSC); sem split automático.', 'wp-ingresso-evento'), true);
        }
        $efi_of = (array)($profiles['efi_open_finance'] ?? []);
        foreach (['efi_of_pix_key','efi_of_name','efi_of_document'] as $field) { $efi_of[$field] = WPIE_Celcoin_ITP::decrypt((string)($efi_of[$field] ?? '')); }
        if (class_exists('WPIE_Efi_Open_Finance') && WPIE_Efi_Open_Finance::configured() && !empty($efi_of['efi_of_pix_key']) && !empty($efi_of['efi_of_name']) && !empty($efi_of['efi_of_document'])) {
            $add('efi_open_finance', __('Open Finance — Pix via Efí Bank', 'wp-ingresso-evento'), __('Redirecionamento ao banco do comprador com confirmação por webhook e conciliação.', 'wp-ingresso-evento'), true);
        }
        $trio = (array)($profiles['trio'] ?? []);
        foreach (['trio_pix_key','trio_pix_name','trio_pix_document'] as $field) { $trio[$field] = WPIE_Celcoin_ITP::decrypt((string)($trio[$field] ?? '')); }
        if (class_exists('WPIE_Trio') && WPIE_Trio::configured() && !empty($trio['trio_pix_key']) && !empty($trio['trio_pix_name']) && !empty($trio['trio_pix_document'])) {
            $add('trio', __('Trio — Pix com split automático', 'wp-ingresso-evento'), __('Split conforme a configuração aprovada; confirmação por webhook HMAC e conciliação.'));
        }
        $picpay = (array)($profiles['picpay'] ?? []);
        foreach (['picpay_client_id','picpay_client_secret','picpay_seller_token'] as $field) { $picpay[$field] = WPIE_Celcoin_ITP::decrypt((string)($picpay[$field] ?? '')); }
        if ($approved('picpay') && !empty($picpay['picpay_client_id']) && !empty($picpay['picpay_client_secret']) && !empty($picpay['picpay_seller_token'])) {
            $add('picpay', __('PicPay — carteira digital', 'wp-ingresso-evento'), '', true);
        }
        $infinite = (array)($profiles['infinitepay'] ?? []);
        foreach (['infinitepay_api_key','infinitepay_handle'] as $field) { $infinite[$field] = WPIE_Celcoin_ITP::decrypt((string)($infinite[$field] ?? '')); }
        if ($approved('infinitepay') && !empty($infinite['infinitepay_api_key']) && !empty($infinite['infinitepay_handle'])) {
            $add('infinitepay', __('InfinitePay — Pix ou cartão', 'wp-ingresso-evento'));
        }
        $stone = (array)($profiles['stone'] ?? []);
        $stone['stone_secret_key'] = WPIE_Celcoin_ITP::decrypt((string)($stone['stone_secret_key'] ?? ''));
        if ($approved('stone') && !empty($stone['stone_secret_key'])) { $add('stone', __('Stone — Pix', 'wp-ingresso-evento')); }
        $paypal = (array)($profiles['paypal'] ?? []);
        foreach (['paypal_client_id','paypal_client_secret','paypal_webhook_id'] as $field) { $paypal[$field] = WPIE_Celcoin_ITP::decrypt((string)($paypal[$field] ?? '')); }
        if ($approved('paypal') && !empty($paypal['paypal_client_id']) && !empty($paypal['paypal_client_secret']) && !empty($paypal['paypal_webhook_id'])) {
            $add('paypal', __('PayPal — carteira digital', 'wp-ingresso-evento'));
        }
        return $methods;
    }

    /**
     * Render the saved room layout on the public event page for table sales.
     */
    private function render_public_seating_map(int $event_id): string {
        $layout = get_post_meta($event_id, '_wpie_event_layout', true);
        if (!is_array($layout)) { $layout = []; }
        $rows = max(1, min(30, (int)($layout['rows'] ?? 8)));
        $cols = max(1, min(30, (int)($layout['cols'] ?? 12)));
        $cells = is_array($layout['cells'] ?? null) ? $layout['cells'] : [];

        if (($layout['mode'] ?? 'grid') === 'automatic') {
            $cells = [];
            $sw = max(1, min($cols, (int)($layout['stage_width'] ?? 3)));
            $sh = max(1, min($rows, (int)($layout['stage_height'] ?? 1)));
            $sp = $layout['stage_position'] ?? 'top';
            $sr = $sp === 'top' ? 0 : ($sp === 'bottom' ? max(0, $rows - $sh) : (int)floor(($rows - $sh) / 2));
            $sc = $sp === 'left' ? 0 : ($sp === 'right' ? max(0, $cols - $sw) : (int)floor(($cols - $sw) / 2));
            for ($r = $sr; $r < min($rows, $sr + $sh); $r++) {
                for ($col = $sc; $col < min($cols, $sc + $sw); $col++) { $cells[$r . ',' . $col] = 'stage'; }
            }
            if (!empty($layout['dance_enabled'])) {
                $dw = max(1, min($cols, (int)($layout['dance_width'] ?? 4)));
                $dh = max(1, min($rows, (int)($layout['dance_height'] ?? 2)));
                $dp = $layout['dance_position'] ?? 'center';
                $dr = $dp === 'front' ? max(0, $rows - $dh - 1) : ($dp === 'back' ? 1 : (int)floor(($rows - $dh) / 2));
                $dc = $dp === 'left' ? 1 : ($dp === 'right' ? max(0, $cols - $dw - 1) : (int)floor(($cols - $dw) / 2));
                for ($r = $dr; $r < min($rows, $dr + $dh); $r++) {
                    for ($col = $dc; $col < min($cols, $dc + $dw); $col++) { $cells[$r . ',' . $col] = 'dance'; }
                }
            }
            $target = max(0, min(400, (int)($layout['table_rows'] ?? 3) * (int)($layout['table_cols'] ?? 4)));
            $placed = 0;
            for ($r = 0; $r < $rows && $placed < $target; $r++) {
                for ($col = 0; $col < $cols && $placed < $target; $col++) {
                    $key = $r . ',' . $col;
                    if (isset($cells[$key]) || $r % 2 !== 0 || $col % 2 !== 0) { continue; }
                    if (!empty($layout['tables_around_dance']) && !empty($layout['dance_enabled']) &&
                        abs($r - (int)floor($rows / 2)) <= 2 && abs($col - (int)floor($cols / 2)) <= 3) { continue; }
                    $cells[$key] = 'table';
                    $placed++;
                }
            }
        }

        // If the editor has dimensions but no manually placed tables, build a
        // usable public preview from its configured table row/column counts.
        $table_cells = array_filter($cells, static fn($kind) => $kind === 'table');
        if (!$table_cells) {
            $target = max(0, min(400, (int)($layout['table_rows'] ?? 3) * (int)($layout['table_cols'] ?? 4)));
            if (!$cells) {
                $sw = max(1, min($cols, (int)($layout['stage_width'] ?? 4)));
                $sh = max(1, min($rows, (int)($layout['stage_height'] ?? 1)));
                for ($r = 0; $r < $sh; $r++) {
                    for ($col = (int)floor(($cols - $sw) / 2); $col < (int)floor(($cols - $sw) / 2) + $sw; $col++) {
                        $cells[$r . ',' . $col] = 'stage';
                    }
                }
                if (!empty($layout['dance_enabled'])) {
                    $dw = max(1, min($cols, (int)($layout['dance_width'] ?? 4)));
                    $dh = max(1, min($rows, (int)($layout['dance_height'] ?? 2)));
                    $dr = max(1, (int)floor(($rows - $dh) / 2));
                    $dc = (int)floor(($cols - $dw) / 2);
                    for ($r = $dr; $r < min($rows, $dr + $dh); $r++) {
                        for ($col = $dc; $col < min($cols, $dc + $dw); $col++) { $cells[$r . ',' . $col] = 'dance'; }
                    }
                }
            }
            $placed = 0;
            for ($r = 0; $r < $rows && $placed < $target; $r++) {
                for ($col = 0; $col < $cols && $placed < $target; $col++) {
                    $key = $r . ',' . $col;
                    if (isset($cells[$key]) || $r % 2 !== 0 || $col % 2 !== 0) { continue; }
                    $cells[$key] = 'table';
                    $placed++;
                }
            }
            $table_cells = array_filter($cells, static fn($kind) => $kind === 'table');
        }
        global $wpdb;
        $reservation_table = $wpdb->prefix . 'wpie_table_reservations';
        $table_states = $wpdb->get_results($wpdb->prepare(
            "SELECT table_number,status,expires_at FROM {$reservation_table} WHERE event_id=%d AND (status='sold' OR status='confirming' OR (status='reserved' AND expires_at>=%d))",
            $event_id, time()
        ), ARRAY_A);
        $unavailable_tables = [];
        foreach ((array)$table_states as $state) {
            $number = (int)$state['table_number'];
            if ($number > 0) { $unavailable_tables[$number] = $state['status']; }
        }
        ob_start();
        echo '<section class="wpie-public-seating-map" aria-labelledby="wpie-public-map-title">';
        echo '<style>.wpie-public-seating-map{margin:2rem 0;padding:1.25rem;border:1px solid #d1d5db;border-radius:12px;background:#fff}.wpie-public-map-description{color:#475569}.wpie-public-map-scroll{max-width:100%;overflow-x:auto;padding:12px;background:#f1f5f9;border-radius:8px}.wpie-public-map-grid{display:grid;gap:6px;min-width:max-content}.wpie-public-map-cell{display:flex;align-items:center;justify-content:center;min-width:34px;min-height:38px;padding:2px;border:1px solid #cbd5e1;border-radius:5px;background:#fff;font-size:10px}.wpie-public-map-cell.is-table{min-height:42px;border:2px solid #60a5fa;border-radius:50%;background:#dbeafe;color:#1e3a8a;font-weight:700;cursor:pointer}.wpie-public-map-cell.is-table:hover{background:#bfdbfe}.wpie-public-map-cell.is-table[aria-pressed=true]{background:#1d4ed8;border-color:#1e40af;color:#fff;box-shadow:0 0 0 3px #bfdbfe}.wpie-public-map-cell.is-table.is-reserved,.wpie-public-map-cell.is-table:disabled{background:#fef3c7;border-color:#f59e0b;color:#92400e;cursor:not-allowed;opacity:.9}.wpie-public-map-cell.is-table.is-sold{background:#e2e8f0;border-color:#94a3b8;color:#475569;text-decoration:line-through;cursor:not-allowed}.wpie-public-map-cell.is-table:focus-visible{outline:3px solid #f59e0b;outline-offset:2px}.wpie-public-map-cell.is-stage{background:#334155;border-color:#1e293b;color:#fff}.wpie-public-map-cell.is-dance{background:#fce7f3;border-color:#ec4899;color:#9d174d}.wpie-public-map-legend{display:flex;flex-wrap:wrap;gap:1rem;margin-top:12px}.wpie-public-map-legend span{display:inline-flex;align-items:center;gap:6px;font-size:.9rem}.wpie-public-map-legend i{display:inline-block;width:14px;height:14px;border:1px solid #94a3b8;border-radius:3px;background:#fff}.wpie-public-map-legend i.is-table{border:2px solid #60a5fa;border-radius:50%;background:#dbeafe}.wpie-public-map-legend i.is-stage{background:#334155}.wpie-public-map-legend i.is-dance{background:#fce7f3;border-color:#ec4899}</style>';
        echo '<h2 id="wpie-public-map-title">' . esc_html__('Mapa de mesas', 'wp-ingresso-evento') . '</h2>';
        if (!$table_cells) {
            echo '<p>' . esc_html__('A disposição do salão ainda não possui mesas configuradas. A organização deve configurar o mapa no painel do evento.', 'wp-ingresso-evento') . '</p>';
        } else {
            echo '<p class="wpie-public-map-description">' . esc_html__('Clique nas mesas numeradas para selecioná-las. Depois, informe no setor de mesas a mesma quantidade de mesas selecionadas.', 'wp-ingresso-evento') . '</p>';
            echo '<div class="wpie-public-map-scroll"><div class="wpie-public-map-grid" style="grid-template-columns:repeat(' . esc_attr($cols) . ',minmax(40px,1fr))">';
            $table_number = 0;
            for ($r = 0; $r < $rows; $r++) {
                for ($col = 0; $col < $cols; $col++) {
                    $kind = $cells[$r . ',' . $col] ?? '';
                    $class = $kind === 'table' ? 'is-table' : ($kind === 'stage' ? 'is-stage' : ($kind === 'dance' ? 'is-dance' : 'is-empty'));
                    if ($kind === 'table') {
                        $table_number++;
                        $table_state = $unavailable_tables[$table_number] ?? '';
                        $is_unavailable = $table_state !== '';
                        $state_class = $table_state === 'sold' ? ' is-sold' : (in_array($table_state, ['reserved','confirming'], true) ? ' is-reserved' : '');
                        $state_label = $table_state === 'sold' ? __('vendida', 'wp-ingresso-evento') : (in_array($table_state, ['reserved','confirming'], true) ? __('reservada temporariamente', 'wp-ingresso-evento') : __('disponível', 'wp-ingresso-evento'));
                        echo '<button type="button" class="wpie-public-map-cell is-table' . esc_attr($state_class) . '" data-table-number="' . esc_attr($table_number) . '" aria-pressed="false" aria-label="' . esc_attr(sprintf(__('Mesa %1$d: %2$s', 'wp-ingresso-evento'), $table_number, $state_label)) . '"' . disabled($is_unavailable, true, false) . '>' . esc_html((string)$table_number) . '</button>';
                    } else {
                        $symbol = $kind === 'stage' ? esc_html__('PALCO', 'wp-ingresso-evento') : ($kind === 'dance' ? esc_html__('PISTA', 'wp-ingresso-evento') : '');
                        echo '<span class="wpie-public-map-cell ' . esc_attr($class) . '">' . esc_html($symbol) . '</span>';
                    }
                }
            }
            echo '</div></div><p class="wpie-selected-tables" aria-live="polite">' . esc_html__('Mesas selecionadas:', 'wp-ingresso-evento') . ' <strong data-selected-table-label>' . esc_html__('Nenhuma', 'wp-ingresso-evento') . '</strong></p>';
            echo '<div class="wpie-public-map-legend"><span><i class="is-table"></i>' . esc_html__('Mesa disponível', 'wp-ingresso-evento') . '</span><span>' . esc_html__('Amarelo: reserva temporária', 'wp-ingresso-evento') . '</span><span>' . esc_html__('Cinza: mesa vendida', 'wp-ingresso-evento') . '</span><span><i class="is-stage"></i>' . esc_html__('Palco', 'wp-ingresso-evento') . '</span><span><i class="is-dance"></i>' . esc_html__('Pista', 'wp-ingresso-evento') . '</span></div>';
            echo '<script>(function(){const map=document.currentScript&&document.currentScript.closest(".wpie-public-seating-map");if(!map||map.dataset.selectionReady)return;map.dataset.selectionReady="1";const init=()=>{const selected=new Set();const label=map.querySelector("[data-selected-table-label]");const form=document.querySelector(".wpie-buy-form");const updateTotal=()=>{if(!form)return;let total=0;form.querySelectorAll(".wpie-purchase-item").forEach(row=>{const input=row.querySelector("input[type=hidden]");total+=(parseInt(input&&input.value||"0",10)||0)*(parseInt(row.dataset.unit||"0",10)||0);});const output=form.querySelector(".wpie-cart-total");if(output)output.textContent=new Intl.NumberFormat("pt-BR",{style:"currency",currency:"BRL"}).format(total/100);};const syncQuantity=()=>{if(!form)return;const rows=Array.from(form.querySelectorAll(".wpie-purchase-item[data-kind=table]"));if(!rows.length)return;const choice=form.querySelector("[name=table_sector_choice]");const key=choice?choice.value:rows[0].dataset.sectorKey;const count=selected.size;rows.forEach(row=>{const input=row.querySelector("input[type=hidden]");const output=row.querySelector("output");const qty=row.dataset.sectorKey===key?count:0;if(input)input.value=String(qty);if(output)output.textContent=String(qty);});updateTotal();};const update=()=>{const values=Array.from(selected).sort((a,b)=>a-b);if(label)label.textContent=values.length?values.map(n=>"Mesa "+n).join(", "):"Nenhuma";const field=form&&form.querySelector("[name=selected_tables]");if(field)field.value=JSON.stringify(values);syncQuantity();};map.addEventListener("click",event=>{const button=event.target.closest("[data-table-number]");if(!button||button.disabled)return;const number=Number(button.dataset.tableNumber);if(selected.has(number)){selected.delete(number);button.setAttribute("aria-pressed","false");}else{selected.add(number);button.setAttribute("aria-pressed","true");}update();});if(form){const choice=form.querySelector("[name=table_sector_choice]");if(choice)choice.addEventListener("change",syncQuantity);form.addEventListener("submit",event=>{const field=form.querySelector("[name=selected_tables]");if(field)field.value=JSON.stringify(Array.from(selected).sort((a,b)=>a-b));syncQuantity();const tableRows=form.querySelectorAll(".wpie-purchase-item[data-kind=table]");if(selected.size&&tableRows.length){const total=Array.from(tableRows).reduce((n,row)=>n+Number(row.querySelector("input[type=hidden]").value||0),0);if(total!==selected.size){event.preventDefault();window.alert("A quantidade de mesas precisa corresponder às mesas selecionadas no mapa.");}}});}update();};if(document.readyState==="loading")document.addEventListener("DOMContentLoaded",init,{once:true});else init();})();</script>';
        }
        echo '</section>';
        return (string) ob_get_clean();
    }

    public function append_purchase_form(string $content): string {
        if (!is_singular('wpie_event') || !in_the_loop() || !is_main_query()) { return $content; }
        $event_id = get_the_ID();
        $mode = get_post_meta($event_id, '_wpie_sales_mode', true) ?: 'tickets';
        $sectors = get_post_meta($event_id, self::SECTOR_META, true);
        if (!is_array($sectors)) { $sectors = []; }
        wp_enqueue_style('wpie-public');
        if ($sectors) { wp_enqueue_script('wpie-commerce'); }
        ob_start();
        if ($mode === 'tables' || $mode === 'both') {
            echo $this->render_public_seating_map($event_id);
        }
        if ($sectors) {
        echo '<section class="wpie-purchase"><h2>' . esc_html__('Comprar ingressos ou mesas', 'wp-ingresso-evento') . '</h2>';
        if (!is_user_logged_in()) {
            echo '<p>' . esc_html__('Entre ou crie uma conta para continuar a compra.', 'wp-ingresso-evento') . ' <a href="' . esc_url(wp_login_url(get_permalink($event_id))) . '">' . esc_html__('Entrar', 'wp-ingresso-evento') . '</a></p>';
        } else {
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="wpie-buy-form">';
            echo '<input type="hidden" name="action" value="wpie_buy"><input type="hidden" name="event_id" value="' . esc_attr($event_id) . '">';
            wp_nonce_field('wpie_buy_' . $event_id, 'wpie_buy_nonce');
            echo '<input type="hidden" name="selected_tables" value="[]">';
            $table_sectors = array_values(array_filter($sectors, static fn($sector) => ($sector['kind'] ?? '') === 'table'));
            if (count($table_sectors) > 1 && in_array($mode, ['tables','both'], true)) {
                echo '<p class="wpie-table-sector-choice"><label><strong>' . esc_html__('Categoria da mesa', 'wp-ingresso-evento') . '</strong><select name="table_sector_choice">';
                foreach ($table_sectors as $index => $table_sector) {
                    echo '<option value="' . esc_attr($table_sector['key']) . '"' . selected($index, 0, false) . '>' . esc_html($table_sector['name']) . '</option>';
                }
                echo '</select></label></p>';
            }
            foreach (['tickets'=>__('Ingressos','wp-ingresso-evento'),'tables'=>__('Mesas','wp-ingresso-evento')] as $kind=>$heading) {
                if (($mode === 'tickets' && $kind !== 'tickets') || ($mode === 'tables' && $kind !== 'tables')) { continue; }
                $kind_value = $kind === 'tables' ? 'table' : 'ticket';
                $items = array_filter($sectors, static fn($s) => $s['kind'] === $kind_value);
                if (!$items) { continue; }
                echo '<div class="wpie-purchase-group"><h3>' . esc_html($heading) . '</h3>';
                foreach ($items as $sector) {
                    $price = (int) round(((float)$sector['price']) * 100);
                    $fee = self::calculate_fee($price);
                    echo '<div class="wpie-purchase-item" data-kind="' . esc_attr($kind_value) . '" data-sector-key="' . esc_attr($sector['key']) . '" data-unit="' . esc_attr($price + $fee) . '">';
                    echo '<div><strong>' . esc_html($sector['name']) . '</strong><small>' . esc_html($kind_value === 'table' ? __('Preço por mesa','wp-ingresso-evento') : __('Preço por ingresso','wp-ingresso-evento')) . ': ' . esc_html(self::money($price + $fee)) . '</small></div>';
                    if ($kind_value === 'table') {
                        echo '<div class="wpie-qty wpie-table-qty"><output>0</output><input type="hidden" name="quantities[' . esc_attr($sector['key']) . ']" value="0"><small>' . esc_html__('Definida pela seleção no mapa', 'wp-ingresso-evento') . '</small></div>';
                    } else {
                        echo '<div class="wpie-qty"><button type="button" class="wpie-qty-minus" aria-label="' . esc_attr__('Diminuir quantidade','wp-ingresso-evento') . '">−</button><output>0</output><button type="button" class="wpie-qty-plus" aria-label="' . esc_attr__('Aumentar quantidade','wp-ingresso-evento') . '">+</button><input type="hidden" name="quantities[' . esc_attr($sector['key']) . ']" value="0"></div>';
                    }
                    echo '</div>';
                }
                echo '</div>';
            }
            echo '<p class="wpie-discount-field"><label>' . esc_html__('Código de desconto', 'wp-ingresso-evento') . '<input type="text" name="discount_code" maxlength="64" autocomplete="off" placeholder="' . esc_attr__('Digite seu código', 'wp-ingresso-evento') . '"></label></p>';
            echo '<p class="description">' . esc_html__('O desconto será validado e aplicado conforme a disponibilidade do código no momento da compra.', 'wp-ingresso-evento') . '</p>';
            $receiver_profiles = get_user_meta((int)get_post_field('post_author',$event_id), '_wpie_receiver_profiles', true);
            if (!is_array($receiver_profiles)) { $receiver_profiles = []; }
            $event_receiver_profiles = get_post_meta($event_id, '_wpie_receiver_profiles', true);
            if (is_array($event_receiver_profiles)) {
                foreach ($event_receiver_profiles as $profile_key=>$profile_values) {
                    if (is_array($profile_values)) { $receiver_profiles[$profile_key] = array_merge((array)($receiver_profiles[$profile_key] ?? []), $profile_values); }
                }
            }
            $available_methods = $this->get_available_payment_methods($event_id, (int)get_post_field('post_author', $event_id), $receiver_profiles);
            echo '<fieldset class="wpie-payment-method"><legend>' . esc_html__('Forma de pagamento', 'wp-ingresso-evento') . '</legend>';
            if (!$available_methods) {
                echo '<p class="description">' . esc_html__('Nenhuma forma de pagamento está habilitada e operacional para este evento. O organizador deve concluir o credenciamento e configurar uma conta recebedora em Recebimentos.', 'wp-ingresso-evento') . '</p>';
            }
            foreach ($available_methods as $method => $details) {
                echo '<label><input type="radio" name="payment_method" value="' . esc_attr($method) . '"' . (array_key_first($available_methods) === $method ? ' checked' : '') . '> ' . esc_html($details['label']) . '</label>';
                if (!empty($details['description'])) {
                    echo '<p class="description">' . esc_html($details['description']) . '</p>';
                }
                if ($method === 'efi_open_finance') {
                    $participants = WPIE_Efi_Open_Finance::participants();
                    if ($participants) {
                        echo '<p><label>' . esc_html__('Banco onde o comprador fará o pagamento', 'wp-ingresso-evento') . '<select name="efi_of_participant"><option value="">' . esc_html__('Selecione seu banco', 'wp-ingresso-evento') . '</option>';
                        foreach ($participants as $participant) {
                            echo '<option value="' . esc_attr($participant['id']) . '">' . esc_html($participant['name']) . '</option>';
                        }
                        echo '</select></label></p>';
                    }
                }
            }
            $needs_buyer_cpf = count(array_filter($available_methods, static fn($details) => !empty($details['buyer_cpf']))) > 0;
            if ($needs_buyer_cpf) {
                echo '<p><label>' . esc_html__('CPF/CNPJ do pagador (quando solicitado pelo provedor)', 'wp-ingresso-evento') . '<input type="text" name="buyer_cpf" inputmode="numeric" autocomplete="off" maxlength="18" pattern="[0-9.\\-/]{11,18}"></label></p>';
            }
            echo '<div class="wpie-purchase-total"><strong>' . esc_html__('Total estimado antes do desconto (com taxa de serviço):','wp-ingresso-evento') . '</strong> <output class="wpie-cart-total">R$ 0,00</output></div>';
            echo '<button type="submit" class="wpie-buy-submit">' . esc_html__('Continuar para pagamento','wp-ingresso-evento') . '</button></form>';
        }
        echo '</section>';
        }
        $efi_order_id = absint($_GET['wpie_efi_order'] ?? 0);
        if ($efi_order_id && (int)get_post_meta($efi_order_id, '_wpie_event_id', true) === $event_id && (int)get_post_field('post_author', $efi_order_id) === get_current_user_id() && get_post_meta($efi_order_id, '_wpie_payment_provider', true) === 'efi' && get_post_meta($efi_order_id, '_wpie_order_status', true) === 'pending') {
            $efi_payload = (string)get_post_meta($efi_order_id, '_wpie_efi_pix_copy_paste', true);
            $efi_qr = $efi_payload ? $this->qr_data_uri($efi_payload) : '';
            echo '<section class="wpie-manual-payment"><h2>' . esc_html__('Pague com Pix — Efí Bank', 'wp-ingresso-evento') . '</h2><p>' . esc_html__('Escaneie o QR Code ou copie o código Pix. O pedido será confirmado automaticamente após a Efí informar a liquidação e o servidor validar a cobrança.', 'wp-ingresso-evento') . '</p>';
            if ($efi_qr) { echo '<img alt="' . esc_attr__('QR Code Pix Efí', 'wp-ingresso-evento') . '" src="' . esc_attr($efi_qr) . '" style="max-width:280px;height:auto">'; }
            echo '<textarea readonly rows="4" style="width:100%">' . esc_textarea($efi_payload) . '</textarea><p>' . esc_html__('O pagamento é recebido na conta Efí do organizador. A taxa da plataforma não é dividida automaticamente neste fluxo.', 'wp-ingresso-evento') . '</p></section>';
        }
        $efi_of_order_id = absint($_GET['wpie_efi_of_order'] ?? 0);
        if ($efi_of_order_id && (int)get_post_meta($efi_of_order_id, '_wpie_event_id', true) === $event_id &&
            (int)get_post_field('post_author', $efi_of_order_id) === get_current_user_id() &&
            get_post_meta($efi_of_order_id, '_wpie_payment_provider', true) === 'efi_open_finance') {
            $efi_of_status = (string)get_post_meta($efi_of_order_id, '_wpie_order_status', true);
            echo '<section class="wpie-manual-payment"><h2>' . esc_html__('Retorno do Open Finance — Efí Bank', 'wp-ingresso-evento') . '</h2>';
            if ($efi_of_status === 'paid') {
                echo '<p>' . esc_html__('Pagamento confirmado pela Efí. Seus ingressos estão disponíveis na área Meus ingressos.', 'wp-ingresso-evento') . '</p>';
            } elseif ($efi_of_status === 'paid_after_expiry_review') {
                echo '<p>' . esc_html__('A Efí confirmou o pagamento após a expiração da reserva. O pedido está em revisão e os ingressos ainda não foram emitidos. Entre em contato com a organização.', 'wp-ingresso-evento') . '</p>';
            } elseif ($efi_of_status === 'failed') {
                echo '<p>' . esc_html__('A instituição financeira recusou, cancelou ou expirou o pagamento. Nenhum ingresso foi emitido.', 'wp-ingresso-evento') . '</p>';
            } else {
                echo '<p>' . esc_html__('A autorização bancária foi recebida. Estamos aguardando a confirmação da Efí; não realize outro pagamento para este pedido.', 'wp-ingresso-evento') . '</p>';
            }
            echo '<p>' . esc_html(sprintf(__('Pedido #%d', 'wp-ingresso-evento'), $efi_of_order_id)) . '</p></section>';
        }
        $trio_order_id = absint($_GET['wpie_trio_order'] ?? 0);
        if ($trio_order_id && (int)get_post_meta($trio_order_id, '_wpie_event_id', true) === $event_id &&
            (int)get_post_field('post_author', $trio_order_id) === get_current_user_id() &&
            get_post_meta($trio_order_id, '_wpie_payment_provider', true) === 'trio') {
            $trio_status = (string)get_post_meta($trio_order_id, '_wpie_order_status', true);
            echo '<section class="wpie-manual-payment"><h2>' . esc_html__('Pagamento Pix — Trio', 'wp-ingresso-evento') . '</h2>';
            if ($trio_status === 'paid') {
                echo '<p>' . esc_html__('Pagamento confirmado pela Trio. Seus ingressos estão disponíveis em Meus ingressos.', 'wp-ingresso-evento') . '</p>';
            } elseif ($trio_status === 'paid_after_expiry_review') {
                echo '<p>' . esc_html__('O Pix foi liquidado após a expiração da reserva. O pedido está em revisão e nenhum ingresso foi emitido automaticamente.', 'wp-ingresso-evento') . '</p>';
            } elseif ($trio_status === 'pending') {
                $trio_payload = (string)get_post_meta($trio_order_id, '_wpie_trio_pix_hash', true);
                $trio_qr = $trio_payload ? $this->qr_data_uri($trio_payload) : '';
                echo '<p>' . esc_html__('Escaneie o QR Code ou copie o Pix Copia e Cola. Não faça outro pagamento para este pedido. A confirmação será automática após a liquidação na Trio.', 'wp-ingresso-evento') . '</p>';
                if ($trio_qr) { echo '<img alt="' . esc_attr__('QR Code Pix Trio', 'wp-ingresso-evento') . '" src="' . esc_attr($trio_qr) . '" style="max-width:280px;height:auto">'; }
                echo '<textarea readonly rows="4" style="width:100%">' . esc_textarea($trio_payload) . '</textarea>';
            } else {
                echo '<p>' . esc_html__('Este pedido não está mais aguardando pagamento. Consulte a área Meus ingressos ou entre em contato com a organização.', 'wp-ingresso-evento') . '</p>';
            }
            echo '<p>' . esc_html(sprintf(__('Pedido #%d', 'wp-ingresso-evento'), $trio_order_id)) . '</p></section>';
        }
        $openpix_order_id = absint($_GET['wpie_openpix_order'] ?? 0);
        if ($openpix_order_id && (int)get_post_meta($openpix_order_id,'_wpie_event_id',true)===$event_id && (int)get_post_field('post_author',$openpix_order_id)===get_current_user_id() && get_post_meta($openpix_order_id,'_wpie_payment_provider',true)==='openpix' && get_post_meta($openpix_order_id,'_wpie_order_status',true)==='pending') {
            $payload = (string)get_post_meta($openpix_order_id,'_wpie_openpix_brcode',true);
            $qr = $payload ? $this->qr_data_uri($payload) : '';
            echo '<section class="wpie-manual-payment"><h2>' . esc_html__('Pague com Pix — OpenPix / Woovi', 'wp-ingresso-evento') . '</h2><p>' . esc_html__('Escaneie o QR Code ou copie o código Pix. A confirmação será automática após validação da cobrança diretamente na API OpenPix.', 'wp-ingresso-evento') . '</p>';
            if ($qr) { echo '<img alt="' . esc_attr__('QR Code Pix OpenPix', 'wp-ingresso-evento') . '" src="' . esc_attr($qr) . '" style="max-width:280px;height:auto">'; }
            echo '<textarea readonly rows="4" style="width:100%">' . esc_textarea($payload) . '</textarea><p>' . esc_html__('O recebimento ocorre na conta OpenPix/Woovi do organizador. A taxa da plataforma não é dividida automaticamente.', 'wp-ingresso-evento') . '</p></section>';
        }
        $stone_order_id = absint($_GET['wpie_stone_order'] ?? 0);
        if ($stone_order_id && (int)get_post_meta($stone_order_id,'_wpie_event_id',true)===$event_id && (int)get_post_field('post_author',$stone_order_id)===get_current_user_id() && get_post_meta($stone_order_id,'_wpie_payment_provider',true)==='stone' && get_post_meta($stone_order_id,'_wpie_order_status',true)==='pending') {
            $stone_payload = (string)get_post_meta($stone_order_id,'_wpie_stone_qr_code',true);
            $stone_qr = $stone_payload ? $this->qr_data_uri($stone_payload) : '';
            echo '<section class="wpie-manual-payment"><h2>' . esc_html__('Pague com Pix — Stone', 'wp-ingresso-evento') . '</h2><p>' . esc_html__('Escaneie o QR Code ou copie o código Pix. A confirmação será consultada diretamente na API Stone.', 'wp-ingresso-evento') . '</p>';
            if ($stone_qr) { echo '<img alt="' . esc_attr__('QR Code Pix Stone', 'wp-ingresso-evento') . '" src="' . esc_attr($stone_qr) . '" style="max-width:280px;height:auto">'; }
            echo '<textarea readonly rows="4" style="width:100%">' . esc_textarea($stone_payload) . '</textarea></section>';
        }
        $manual_order_id = absint($_GET['wpie_manual_order'] ?? 0);
        if ($manual_order_id && (int)get_post_meta($manual_order_id,'_wpie_event_id',true)===$event_id && (int)get_post_field('post_author',$manual_order_id)===get_current_user_id() && get_post_meta($manual_order_id,'_wpie_order_status',true)==='pending_manual') {
            $payload=(string)get_post_meta($manual_order_id,'_wpie_pix_payload',true); $qr=$payload ? $this->qr_data_uri($payload) : '';
            echo '<section class="wpie-manual-payment"><h2>' . esc_html__('Pague com Pix', 'wp-ingresso-evento') . '</h2><p>' . esc_html__('Escaneie o QR Code ou copie o código Pix. O pedido só será confirmado após o organizador conferir o crédito na conta.', 'wp-ingresso-evento') . '</p>';
            if ($qr) { echo '<img alt="' . esc_attr__('QR Code Pix', 'wp-ingresso-evento') . '" src="' . esc_attr($qr) . '" style="max-width:280px;height:auto">'; }
            echo '<textarea readonly rows="4" style="width:100%">' . esc_textarea($payload) . '</textarea><p>' . esc_html__('A taxa de serviço da plataforma não é retida automaticamente neste pagamento; o organizador deve acertá-la separadamente.', 'wp-ingresso-evento') . '</p></section>';
        }
        return $content . ob_get_clean();
    }

    private static function calculate_fee(int $face_cents): int {
        if ($face_cents <= 0) { return 0; }
        $settings = get_option('wpie_settings', []);
        $value = max(0, (float)($settings['service_fee_value'] ?? 0));
        return (($settings['service_fee_type'] ?? 'percent') === 'fixed') ? (int)round($value * 100) : (int)round($face_cents * $value / 100);
    }
    private static function money(int $cents): string { return 'R$ ' . number_format($cents / 100, 2, ',', '.'); }

    public function require_login(): void { auth_redirect(); exit; }

    public function create_checkout(): void {
        if (!is_user_logged_in()) { auth_redirect(); exit; }
        $event_id = absint($_POST['event_id'] ?? 0);
        if (!$event_id || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['wpie_buy_nonce'] ?? '')), 'wpie_buy_' . $event_id)) { wp_die(esc_html__('Solicitação inválida.', 'wp-ingresso-evento'), 403); }
        $event = get_post($event_id);
        if (!$event || $event->post_type !== 'wpie_event' || $event->post_status !== 'publish') { wp_die(esc_html__('Evento indisponível.', 'wp-ingresso-evento'), 404); }
        $payment_method = sanitize_key(wp_unslash($_POST['payment_method'] ?? ''));
        $receiver_profiles = get_user_meta((int)$event->post_author, '_wpie_receiver_profiles', true);
        if (!is_array($receiver_profiles)) { $receiver_profiles = []; }
        $available_methods = $this->get_available_payment_methods($event_id, (int)$event->post_author, $receiver_profiles);
        if ($payment_method === '' || !isset($available_methods[$payment_method])) {
            wp_die(esc_html__('A forma de pagamento selecionada não está habilitada ou não possui configuração válida para este evento. Atualize a página e escolha uma opção disponível.', 'wp-ingresso-evento'), 409);
        }
        if ($payment_method === 'efi' && !WPIE_Efi_Pix::configured((int)$event->post_author, $event_id)) { wp_die(esc_html__('Efí Pix ainda não está configurada e aprovada para este organizador.', 'wp-ingresso-evento'), 409); }
        if ($payment_method === 'openpix' && !WPIE_OpenPix::configured((int)$event->post_author, $event_id)) { wp_die(esc_html__('OpenPix/Woovi ainda não está configurada e aprovada para este organizador.', 'wp-ingresso-evento'), 409); }
        if ($payment_method === 'celcoin_itp' && (!class_exists('WPIE_Celcoin_ITP') || !WPIE_Celcoin_ITP::configured())) { wp_die(esc_html__('Open Finance via Celcoin ainda não está credenciado e habilitado pelo administrador.', 'wp-ingresso-evento'), 409); }
        if ($payment_method === 'trio' && (!class_exists('WPIE_Trio') || !WPIE_Trio::configured())) { wp_die(esc_html__('Trio ainda não está credenciada, autorizada para split multi-organizador ou configurada pelo administrador.', 'wp-ingresso-evento'), 409); }
        if ($payment_method === 'wepayments' && (!class_exists('WPIE_WEPayments') || !WPIE_WEPayments::configured())) { wp_die(esc_html__('WEpayments Payin bloqueado: confirme autorização multi-organizador, modelo de merchants e liquidação das wallets.','wp-ingresso-evento'), 409); }
        if ($payment_method === 'efi_open_finance' && (!class_exists('WPIE_Efi_Open_Finance') || !WPIE_Efi_Open_Finance::configured())) { wp_die(esc_html__('Open Finance via Efí ainda não está credenciado e habilitado pelo administrador.', 'wp-ingresso-evento'), 409); }
        $gateway_admin = get_option('wpie_gateway_admin', []);
        if ($payment_method === 'mercadopago' && is_array($gateway_admin) && !empty($gateway_admin['mercadopago']) &&
            (empty($gateway_admin['mercadopago']['enabled']) || empty($gateway_admin['mercadopago']['commercial_approved']) || empty($gateway_admin['mercadopago']['technical_approved']))) {
            wp_die(esc_html__('O Mercado Pago está bloqueado para vendas até o administrador aprovar o credenciamento comercial e a homologação técnica.', 'wp-ingresso-evento'), 409);
        }
        $sectors = get_post_meta($event_id, self::SECTOR_META, true);
        $quantities = is_array($_POST['quantities'] ?? null) ? wp_unslash($_POST['quantities']) : [];
        $items = []; $face_total = 0; $fee_total = 0; $quantity_total = 0;
        $selected_tables_raw = wp_unslash($_POST['selected_tables'] ?? '[]');
        $selected_tables = is_string($selected_tables_raw) ? json_decode($selected_tables_raw, true) : [];
        if (!is_array($selected_tables)) { $selected_tables = []; }
        $selected_tables = array_values(array_unique(array_filter(array_map('absint', $selected_tables), static fn($number) => $number >= 1 && $number <= 400)));

        $mode=get_post_meta($event_id,'_wpie_sales_mode',true) ?: 'tickets';
        foreach ((array)$sectors as $sector) {
            if (($mode==='tickets' && $sector['kind']==='table') || ($mode==='tables' && $sector['kind']!=='table')) { continue; }
            $qty = min(20, absint($quantities[$sector['key']] ?? 0));
            if (!$qty) { continue; }
            $face = (int)round(((float)$sector['price']) * 100);
            $fee = self::calculate_fee($face);
            $items[] = ['sector_key'=>$sector['key'],'name'=>$sector['name'],'kind'=>$sector['kind'],'quantity'=>$qty,'unit_face_cents'=>$face,'unit_fee_cents'=>$fee];
            $face_total += $face * $qty; $fee_total += $fee * $qty; $quantity_total += $qty;
        }
        $table_quantity = array_sum(array_map(static fn($item) => $item['kind'] === 'table' ? (int)$item['quantity'] : 0, $items));
        if ($table_quantity > 0 && count($selected_tables) !== $table_quantity) {
            wp_die(esc_html__('Selecione no mapa exatamente a mesma quantidade de mesas informada no pedido.', 'wp-ingresso-evento'), 400);
        }
        if ($table_quantity === 0) { $selected_tables = []; }
        if (!$items) { wp_die(esc_html__('Selecione pelo menos um ingresso ou uma mesa.', 'wp-ingresso-evento'), 400); }

        $discount_code = strtoupper(sanitize_text_field(wp_unslash($_POST['discount_code'] ?? '')));
        $discount_code_key = sanitize_key(strtolower($discount_code));
        $discount = null;
        $discounted_quantity = 0;
        if ($discount_code !== '') {
            $codes = get_post_meta($event_id, self::DISCOUNT_META, true);
            $discount = is_array($codes) ? ($codes[$discount_code_key] ?? null) : null;
            if (!$discount || empty($discount['type']) || empty($discount['amount'])) {
                wp_die(esc_html__('Código de desconto inválido para este evento.', 'wp-ingresso-evento'), 400);
            }
            $eligible_quantity = 0;
            foreach ($items as $item) {
                if (($discount['applies_to'] ?? 'both') === 'both' || ($discount['applies_to'] ?? 'both') === $item['kind']) {
                    $eligible_quantity += (int)$item['quantity'];
                }
            }
            if ($eligible_quantity < 1) {
                wp_die(esc_html__('Este código não se aplica aos itens selecionados.', 'wp-ingresso-evento'), 400);
            }
            $discounted_quantity = $this->reserve_discount_inventory($event_id, $discount_code_key, $eligible_quantity);
            if ($discounted_quantity < 1) {
                wp_die(esc_html__('A quantidade de descontos deste código já foi utilizada. Remova o código ou escolha outro.', 'wp-ingresso-evento'), 409);
            }
            $remaining_discount = $discounted_quantity;
            $face_total = 0; $fee_total = 0;
            foreach ($items as &$item) {
                $eligible = ($discount['applies_to'] ?? 'both') === 'both' || ($discount['applies_to'] ?? 'both') === $item['kind'];
                $discount_qty = $eligible ? min((int)$item['quantity'], $remaining_discount) : 0;
                $remaining_discount -= $discount_qty;
                $original_face = (int)$item['unit_face_cents'];
                $original_fee = (int)$item['unit_fee_cents'];
                $discounted_face = $discount['type'] === 'percent'
                    ? (int)round($original_face * (100 - (float)$discount['amount']) / 100)
                    : max(0, $original_face - (int)round((float)$discount['amount'] * 100));
                $discounted_fee = self::calculate_fee($discounted_face);
                $item['discounted_quantity'] = $discount_qty;
                $item['discounted_unit_face_cents'] = $discounted_face;
                $item['discounted_unit_fee_cents'] = $discounted_fee;
                $face_total += $discount_qty * $discounted_face + ((int)$item['quantity'] - $discount_qty) * $original_face;
                $fee_total += $discount_qty * $discounted_fee + ((int)$item['quantity'] - $discount_qty) * $original_fee;
            }
            unset($item);
        } else {
            foreach ($items as &$item) {
                $item['discounted_quantity'] = 0;
                $item['discounted_unit_face_cents'] = (int)$item['unit_face_cents'];
                $item['discounted_unit_fee_cents'] = (int)$item['unit_fee_cents'];
            }
            unset($item);
        }

        $order_id = wp_insert_post(['post_type'=>self::ORDER_TYPE,'post_status'=>'publish','post_title'=>'Pedido pendente - ' . current_time('mysql'),'post_author'=>get_current_user_id()], true);
        if (is_wp_error($order_id)) {
            if ($discounted_quantity > 0) { $this->release_discount_inventory($event_id,$discount_code_key,$discounted_quantity); }
            wp_die(esc_html($order_id->get_error_message()), 500);
        }
        update_post_meta($order_id,'_wpie_event_id',$event_id);
        update_post_meta($order_id,'_wpie_items',$items);
        if ($selected_tables) { update_post_meta($order_id, '_wpie_selected_tables', $selected_tables); }
        if ($discount_code !== '' && $discounted_quantity > 0) {
            update_post_meta($order_id,'_wpie_discount_code',$discount_code);
            update_post_meta($order_id,'_wpie_discount_code_key',$discount_code_key);
            update_post_meta($order_id,'_wpie_discount_quantity',$discounted_quantity);
        }
        update_post_meta($order_id,'_wpie_face_total_cents',$face_total);
        update_post_meta($order_id,'_wpie_fee_total_cents',$fee_total);
        update_post_meta($order_id,'_wpie_total_cents',$face_total+$fee_total);
        update_post_meta($order_id,'_wpie_platform_fee_due_cents',$fee_total);
        update_post_meta($order_id,'_wpie_organizer_face_value_cents',$face_total);
        update_post_meta($order_id,'_wpie_order_status','pending');
        update_post_meta($order_id,'_wpie_expires_at',time()+30*MINUTE_IN_SECONDS);
        if (!$this->reserve_inventory($event_id,$items)) {
            if ($discounted_quantity > 0) { $this->release_discount_inventory($event_id,$discount_code_key,$discounted_quantity); }
            wp_update_post(['ID'=>$order_id,'post_status'=>'trash']);
            wp_die(esc_html__('A quantidade selecionada não está mais disponível. Atualize a página e tente novamente.', 'wp-ingresso-evento'), 409);
        }
        if ($selected_tables && !$this->reserve_table_numbers($event_id, $order_id, $selected_tables, (int)get_post_meta($order_id, '_wpie_expires_at', true))) {
            $this->release_inventory($event_id, $items, $order_id);
            if ($discounted_quantity > 0) { $this->release_discount_inventory($event_id, $discount_code_key, $discounted_quantity); }
            update_post_meta($order_id, '_wpie_order_status', 'failed');
            wp_die(esc_html__('Uma ou mais mesas foram reservadas ou vendidas por outra pessoa. Atualize o mapa e selecione outras mesas.', 'wp-ingresso-evento'), 409);
        }
        if ($selected_tables) { update_post_meta($order_id, '_wpie_table_reservation_version', '1'); }
        if ($face_total + $fee_total === 0) {
            $this->mark_order_paid($order_id, 'free');
            wp_safe_redirect(add_query_arg('wpie_order','free',get_permalink($event_id))); exit;
        }
        if ($payment_method === 'pix_manual') {
            $profiles = get_user_meta((int)$event->post_author, '_wpie_receiver_profiles', true);
            if (!is_array($profiles)) { $profiles = []; }
            $event_profiles = get_post_meta($event_id, '_wpie_receiver_profiles', true);
            if (is_array($event_profiles) && is_array($event_profiles['mercadopago'] ?? null)) {
                $profiles['mercadopago'] = array_merge((array)($profiles['mercadopago'] ?? []), array_filter($event_profiles['mercadopago'], static fn($value) => $value !== '' && $value !== null));
            }
            $pix = (array)($profiles['mercadopago'] ?? []);
            $pix_key = trim((string)($pix['pix_key'] ?? '')); $pix_name = trim((string)($pix['pix_name'] ?? '')); $pix_city = trim((string)($pix['pix_city'] ?? ''));
            if ($pix_key === '' || $pix_name === '' || $pix_city === '') {
                $this->release_inventory($event_id,$items,$order_id); if ($discounted_quantity > 0) { $this->release_discount_inventory($event_id,$discount_code_key,$discounted_quantity); }
                update_post_meta($order_id,'_wpie_order_status','failed'); wp_die(esc_html__('O organizador ainda não cadastrou chave Pix, nome do titular e cidade na aba Recebimentos.', 'wp-ingresso-evento'), 409);
            }
            $payload = $this->build_static_pix_payload($pix_key, $pix_name, $pix_city, ($face_total + $fee_total) / 100, 'WP' . $order_id);
            update_post_meta($order_id,'_wpie_payment_provider','pix_manual'); update_post_meta($order_id,'_wpie_order_status','pending_manual'); update_post_meta($order_id,'_wpie_pix_payload',$payload); update_post_meta($order_id,'_wpie_pix_key',$pix_key);
            wp_safe_redirect(add_query_arg('wpie_manual_order',$order_id,get_permalink($event_id))); exit;
        }

        if ($payment_method === 'celcoin_itp') {
            $profiles = get_user_meta((int)$event->post_author, '_wpie_receiver_profiles', true);
            $receiver = is_array($profiles) ? (array)($profiles['celcoin_itp'] ?? []) : [];
            $event_profiles = get_post_meta($event_id, '_wpie_receiver_profiles', true);
            if (is_array($event_profiles) && is_array($event_profiles['celcoin_itp'] ?? null)) {
                $receiver = array_merge($receiver, array_filter($event_profiles['celcoin_itp'], static fn($value) => $value !== '' && $value !== null));
            }
            foreach (['itp_cpf_cnpj','itp_name','itp_pix_key','itp_account_type','itp_ispb','itp_issuer','itp_account_number'] as $field) { $receiver[$field] = WPIE_Celcoin_ITP::decrypt((string)($receiver[$field] ?? '')); }
            $buyer_cpf = sanitize_text_field(wp_unslash($_POST['buyer_cpf'] ?? ''));
            $itp_url = WPIE_Celcoin_ITP::create_payment($order_id, $buyer_cpf, $receiver, $face_total + $fee_total);
            if (is_wp_error($itp_url)) {
                $this->release_inventory($event_id, $items, $order_id);
                if ($discounted_quantity > 0) { $this->release_discount_inventory($event_id, $discount_code_key, $discounted_quantity); }
                update_post_meta($order_id, '_wpie_order_status', 'failed');
                wp_die(esc_html($itp_url->get_error_message()), 502);
            }
            update_post_meta($order_id, '_wpie_celcoin_distribution_status', $fee_total > 0 ? 'platform_fee_receivable_not_split' : 'no_platform_fee');
            wp_redirect($itp_url); exit;
        }
        if ($payment_method === 'trio') {
            $profiles = get_user_meta((int)$event->post_author, '_wpie_receiver_profiles', true); $receiver = is_array($profiles) ? (array)($profiles['trio'] ?? []) : [];
            $event_profiles = get_post_meta($event_id, '_wpie_receiver_profiles', true);
            if (is_array($event_profiles) && is_array($event_profiles['trio'] ?? null)) { $receiver = array_merge($receiver, array_filter($event_profiles['trio'], static fn($value) => $value !== '' && $value !== null)); }
            foreach (['trio_pix_key','trio_pix_name','trio_pix_document'] as $field) { $receiver[$field] = WPIE_Celcoin_ITP::decrypt((string)($receiver[$field] ?? '')); }
            $charge = WPIE_Trio::create_charge($order_id, $receiver, $face_total, $face_total + $fee_total);
            if (is_wp_error($charge)) { $this->release_inventory($event_id, $items, $order_id); if ($discounted_quantity > 0) { $this->release_discount_inventory($event_id, $discount_code_key, $discounted_quantity); } update_post_meta($order_id, '_wpie_order_status', 'failed'); wp_die(esc_html($charge->get_error_message()), 502); }
            update_post_meta($order_id, '_wpie_trio_distribution_status', $fee_total > 0 ? 'organizer_split_platform_fee_retained' : 'organizer_split_no_platform_fee');
            wp_safe_redirect(add_query_arg('wpie_trio_order', $order_id, get_permalink($event_id))); exit;
        }
        if ($payment_method === 'wepayments') {
            $profiles = get_user_meta((int)$event->post_author, '_wpie_receiver_profiles', true);
            $receiver = is_array($profiles) ? (array)($profiles['wepayments'] ?? []) : [];
            $event_profiles = get_post_meta($event_id, '_wpie_receiver_profiles', true);
            if (is_array($event_profiles) && is_array($event_profiles['wepayments'] ?? null)) { $receiver = array_merge($receiver, array_filter($event_profiles['wepayments'], static fn($value) => $value !== '' && $value !== null)); }
            $merchant_id = absint($receiver['account_id'] ?? 0);
            $buyer_document = preg_replace('/\\D+/', '', sanitize_text_field(wp_unslash($_POST['buyer_cpf'] ?? '')));
            $buyer = wp_get_current_user();
            $charge = WPIE_WEPayments::create_payin($order_id, $merchant_id, $buyer->display_name ?: $buyer->user_login, $buyer->user_email, $buyer_document, $face_total + $fee_total);
            if (is_wp_error($charge)) {
                $this->release_inventory($event_id, $items, $order_id);
                if ($discounted_quantity > 0) { $this->release_discount_inventory($event_id, $discount_code_key, $discounted_quantity); }
                update_post_meta($order_id, '_wpie_order_status', 'failed');
                wp_die(esc_html($charge->get_error_message()), 502);
            }
            update_post_meta($order_id, '_wpie_wepayments_distribution_status', 'no_automatic_split_contractual_settlement_pending');
            wp_safe_redirect(esc_url_raw($charge['payment_page']));
            exit;
        }
        if ($payment_method === 'efi_open_finance') {
            $profiles = get_user_meta((int)$event->post_author, '_wpie_receiver_profiles', true);
            $receiver = is_array($profiles) ? (array)($profiles['efi_open_finance'] ?? []) : [];
            $event_profiles = get_post_meta($event_id, '_wpie_receiver_profiles', true);
            if (is_array($event_profiles) && is_array($event_profiles['efi_open_finance'] ?? null)) {
                $receiver = array_merge($receiver, array_filter($event_profiles['efi_open_finance'], static fn($value) => $value !== '' && $value !== null));
            }
            foreach (['efi_of_pix_key','efi_of_name','efi_of_document'] as $field) {
                $receiver[$field] = WPIE_Celcoin_ITP::decrypt((string)($receiver[$field] ?? ''));
            }
            $buyer_cpf = sanitize_text_field(wp_unslash($_POST['buyer_cpf'] ?? ''));
            $participant_id = sanitize_text_field(wp_unslash($_POST['efi_of_participant'] ?? ''));
            $redirect_url = WPIE_Efi_Open_Finance::create_payment($order_id, $buyer_cpf, $participant_id, $receiver, $face_total + $fee_total);
            if (is_wp_error($redirect_url)) {
                $this->release_inventory($event_id, $items, $order_id);
                if ($discounted_quantity > 0) { $this->release_discount_inventory($event_id, $discount_code_key, $discounted_quantity); }
                update_post_meta($order_id, '_wpie_order_status', 'failed');
                wp_die(esc_html($redirect_url->get_error_message()), 502);
            }
            update_post_meta($order_id, '_wpie_efi_of_distribution_status', $fee_total > 0 ? 'platform_fee_due_not_split' : 'no_platform_fee');
            wp_redirect($redirect_url);
            exit;
        }
        if ($payment_method === 'efi') {
            $efi_charge = WPIE_Efi_Pix::create_charge($order_id, (int)$event->post_author, $event_id, $face_total + $fee_total);
            if (is_wp_error($efi_charge)) {
                $this->release_inventory($event_id, $items, $order_id);
                if ($discounted_quantity > 0) { $this->release_discount_inventory($event_id, $discount_code_key, $discounted_quantity); }
                update_post_meta($order_id, '_wpie_order_status', 'failed');
                wp_die(esc_html($efi_charge->get_error_message()), 502);
            }
            update_post_meta($order_id, '_wpie_efi_distribution_status', $fee_total > 0 ? 'platform_fee_due_not_split' : 'no_platform_fee');
            wp_safe_redirect(add_query_arg('wpie_efi_order', $order_id, get_permalink($event_id)));
            exit;
        }
        if ($payment_method === 'openpix') {
            $charge = WPIE_OpenPix::create_charge($order_id, (int)$event->post_author, $event_id, $face_total + $fee_total);
            if (is_wp_error($charge)) {
                $this->release_inventory($event_id, $items, $order_id);
                if ($discounted_quantity > 0) { $this->release_discount_inventory($event_id, $discount_code_key, $discounted_quantity); }
                update_post_meta($order_id, '_wpie_order_status', 'failed');
                wp_die(esc_html($charge->get_error_message()), 502);
            }
            update_post_meta($order_id, '_wpie_openpix_distribution_status', $fee_total > 0 ? 'platform_fee_due_not_split' : 'no_platform_fee');
            wp_safe_redirect(add_query_arg('wpie_openpix_order', $order_id, get_permalink($event_id)));
            exit;
        }
        if (in_array($payment_method, ['picpay','infinitepay','stone','paypal'], true)) {
            $checkout = WPIE_Extra_Gateways::create($order_id, $payment_method, $event, $face_total + $fee_total);
            if (is_wp_error($checkout)) {
                $this->release_inventory($event_id, $items, $order_id);
                if ($discounted_quantity > 0) { $this->release_discount_inventory($event_id, $discount_code_key, $discounted_quantity); }
                update_post_meta($order_id, '_wpie_order_status', 'failed');
                wp_die(esc_html($checkout->get_error_message()), 502);
            }
            update_post_meta($order_id, '_wpie_extra_gateway_distribution_status', $fee_total > 0 ? 'platform_fee_due_not_split' : 'no_platform_fee');
            wp_safe_redirect($checkout);
            exit;
        }
        $organizer_token = $this->get_organizer_token((int)$event->post_author, $event_id);
        if (!$organizer_token) {
            $this->release_inventory($event_id,$items,$order_id);
            if ($discounted_quantity > 0) { $this->release_discount_inventory($event_id,$discount_code_key,$discounted_quantity); }
            update_post_meta($order_id,'_wpie_order_status','failed');
            wp_die(esc_html__('O organizador ainda não conectou a conta Mercado Pago. Entre em contato com o organizador.', 'wp-ingresso-evento'), 409);
        }
        update_post_meta($order_id,'_wpie_payment_provider','mercadopago');
        update_post_meta($order_id,'_wpie_payment_access_token',$this->encrypt($organizer_token));
        $snapshot_seller_id=get_user_meta((int)$event->post_author,'_wpie_payment_scope',true)==='per_event' && get_post_meta($event_id,'_wpie_payment_provider',true)==='mercadopago'
            ? (string)get_post_meta($event_id,'_wpie_mp_user_id',true)
            : (string)get_user_meta((int)$event->post_author,'_wpie_mp_user_id',true);
        update_post_meta($order_id,'_wpie_payment_seller_id',$snapshot_seller_id);
        $preference = $this->create_mp_preference($order_id,$event,$items,$face_total,$fee_total,$organizer_token);
        if (is_wp_error($preference)) {
            $this->release_inventory($event_id,$items,$order_id);
            if ($discounted_quantity > 0) { $this->release_discount_inventory($event_id,$discount_code_key,$discounted_quantity); }
            update_post_meta($order_id,'_wpie_order_status','failed');
            wp_die(esc_html($preference->get_error_message()), 502);
        }
        update_post_meta($order_id,'_wpie_mp_preference_id',$preference['id']);
        $checkout_url = esc_url_raw($preference['init_point']);
        $checkout_host = wp_parse_url($checkout_url, PHP_URL_HOST);
        if (!in_array($checkout_host, ['www.mercadopago.com.br','mercadopago.com.br','sandbox.mercadopago.com.br'], true)) { wp_die(esc_html__('URL de checkout Mercado Pago inválida.','wp-ingresso-evento'),502); }
        wp_redirect($checkout_url); exit;
    }

    public function expire_pending_orders(): void {
        $orders=get_posts(['post_type'=>self::ORDER_TYPE,'post_status'=>'publish','numberposts'=>100,'meta_query'=>['relation'=>'OR',['key'=>'_wpie_order_status','value'=>'pending'],['key'=>'_wpie_order_status','value'=>'pending_manual']]]);
        foreach ($orders as $order) {
            $expires=(int)get_post_meta($order->ID,'_wpie_expires_at',true);
            if ($expires && $expires < time()) {
                global $wpdb;
                $current_status=(string)get_post_meta($order->ID,'_wpie_order_status',true);
                $claimed=in_array($current_status,['pending','pending_manual'],true) ? $wpdb->update($wpdb->postmeta,['meta_value'=>'expired'],['post_id'=>$order->ID,'meta_key'=>'_wpie_order_status','meta_value'=>$current_status],['%s'],['%d','%s','%s']) : 0;
                if ($claimed===1) {
                    $event_id=(int)get_post_meta($order->ID,'_wpie_event_id',true);
                    $items=get_post_meta($order->ID,'_wpie_items',true);
                    $this->release_inventory($event_id,(array)$items,$order->ID);
                    $discount_quantity=(int)get_post_meta($order->ID,'_wpie_discount_quantity',true);
                    $discount_key=(string)get_post_meta($order->ID,'_wpie_discount_code_key',true);
                    if ($discount_quantity>0 && $discount_key!=='') { $this->release_discount_inventory($event_id,$discount_key,$discount_quantity); }
                }
            }
        }
    }

    private function reserve_discount_inventory(int $event_id, string $code_key, int $eligible_quantity): int {
        global $wpdb;
        $table = $wpdb->prefix . 'wpie_discount_inventory';
        $row = $wpdb->get_row($wpdb->prepare("SELECT capacity,sold,reserved FROM {$table} WHERE event_id=%d AND code_key=%s", $event_id, $code_key), ARRAY_A);
        if (!$row) { return 0; }
        $available = max(0, (int)$row['capacity'] - (int)$row['sold'] - (int)$row['reserved']);
        $quantity = min($eligible_quantity, $available);
        if ($quantity < 1) { return 0; }
        $updated = $wpdb->query($wpdb->prepare(
            "UPDATE {$table} SET reserved=reserved+%d WHERE event_id=%d AND code_key=%s AND sold+reserved+%d<=capacity",
            $quantity, $event_id, $code_key, $quantity
        ));
        return $updated === 1 ? $quantity : 0;
    }

    private function release_discount_inventory(int $event_id, string $code_key, int $quantity): void {
        global $wpdb;
        $table = $wpdb->prefix . 'wpie_discount_inventory';
        $wpdb->query($wpdb->prepare("UPDATE {$table} SET reserved=GREATEST(0,reserved-%d) WHERE event_id=%d AND code_key=%s", $quantity, $event_id, $code_key));
    }

    /**
     * Atomically reserve the selected numbered tables. The unique event/table key
     * serializes concurrent checkouts; an active reservation or a sold table cannot
     * be claimed by another order.
     */
    private function reserve_table_numbers(int $event_id, int $order_id, array $numbers, int $expires_at): bool {
        global $wpdb;
        $table = $wpdb->prefix . 'wpie_table_reservations';
        $html = $this->render_public_seating_map($event_id);
        preg_match_all('/data-table-number="([0-9]+)"/', $html, $matches);
        $valid = array_map('intval', $matches[1] ?? []);
        $numbers = array_values(array_unique(array_map('absint', $numbers)));
        if (!$numbers || count($numbers) !== count($valid ? array_intersect($numbers, $valid) : [])) { return false; }
        $now = current_time('mysql', true);
        $reserved = [];
        foreach ($numbers as $number) {
            $wpdb->query($wpdb->prepare(
                "INSERT INTO {$table} (event_id,table_number,order_id,status,expires_at,created_at,updated_at)
                 VALUES (%d,%d,%d,'reserved',%d,%s,%s)
                 ON DUPLICATE KEY UPDATE
                    order_id=IF(status='released' OR (status='reserved' AND expires_at<%d) OR (status='confirming' AND expires_at<%d),VALUES(order_id),order_id),
                    status=IF(status='released' OR (status='reserved' AND expires_at<%d) OR (status='confirming' AND expires_at<%d),'reserved',status),
                    expires_at=IF(status='released' OR (status='reserved' AND expires_at<%d) OR (status='confirming' AND expires_at<%d),VALUES(expires_at),expires_at),
                    updated_at=IF(status='released' OR (status='reserved' AND expires_at<%d) OR (status='confirming' AND expires_at<%d),VALUES(updated_at),updated_at)",
                $event_id, $number, $order_id, $expires_at, $now, $now, time(), time(), time(), time(), time(), time(), time(), time()
            ));
            $owner = (int)$wpdb->get_var($wpdb->prepare(
                "SELECT order_id FROM {$table} WHERE event_id=%d AND table_number=%d AND status='reserved'",
                $event_id, $number
            ));
            if ($owner !== $order_id) {
                if ($reserved) {
                    $ids = implode(',', array_map('absint', $reserved));
                    $wpdb->query($wpdb->prepare(
                        "UPDATE {$table} SET status='released',order_id=0,expires_at=0,updated_at=%s WHERE event_id=%d AND order_id=%d AND table_number IN ({$ids}) AND status='reserved'",
                        $now, $event_id, $order_id
                    ));
                }
                return false;
            }
            $reserved[] = $number;
        }
        return true;
    }

    private function release_table_reservations(int $order_id): void {
        global $wpdb;
        $table = $wpdb->prefix . 'wpie_table_reservations';
        $wpdb->query($wpdb->prepare(
            "UPDATE {$table} SET status='released',order_id=0,expires_at=0,updated_at=%s WHERE order_id=%d AND status IN ('reserved','confirming')",
            current_time('mysql', true), $order_id
        ));
    }

    /**
     * Claim every table row before finalizing payment. The intermediate state
     * prevents an expired reservation from being reassigned during the paid CAS.
     */
    private function claim_table_reservations(int $order_id): bool {
        global $wpdb;
        $table = $wpdb->prefix . 'wpie_table_reservations';
        $numbers = get_post_meta($order_id, '_wpie_selected_tables', true);
        $numbers = is_array($numbers) ? array_values(array_unique(array_map('absint', $numbers))) : [];
        if (!$numbers) { return true; }
        $event_id = (int)get_post_meta($order_id, '_wpie_event_id', true);
        $wpdb->query($wpdb->prepare(
            "UPDATE {$table} SET status='confirming',expires_at=%d,updated_at=%s WHERE event_id=%d AND order_id=%d AND status='reserved' AND expires_at>=%d",
            time() + 120, current_time('mysql', true), $event_id, $order_id, time()
        ));
        $count = (int)$wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$table} WHERE event_id=%d AND order_id=%d AND status='confirming'",
            $event_id, $order_id
        ));
        if ($count !== count($numbers)) {
            $this->release_table_reservations($order_id);
            return false;
        }
        return true;
    }

    private function reserve_inventory(int $event_id, array $items): bool {
        global $wpdb; $table=$wpdb->prefix.'wpie_inventory'; $reserved=[];
        foreach ($items as $item) {
            $qty=(int)$item['quantity']; $key=$item['sector_key'];
            $ok=$wpdb->query($wpdb->prepare(
                "UPDATE {$table} SET reserved=reserved+%d WHERE event_id=%d AND sector_key=%s AND (capacity=0 OR sold+reserved+%d<=capacity)",
                $qty,$event_id,$key,$qty
            ));
            if ($ok !== 1) {
                foreach ($reserved as $r) { $wpdb->query($wpdb->prepare("UPDATE {$table} SET reserved=GREATEST(0,reserved-%d) WHERE event_id=%d AND sector_key=%s",$r['quantity'],$event_id,$r['sector_key'])); }
                return false;
            }
            $reserved[]=$item;
        }
        return true;
    }

    private function release_inventory(int $event_id, array $items, int $order_id = 0): void {
        global $wpdb;
        $table = $wpdb->prefix . 'wpie_inventory';
        foreach ($items as $item) {
            $wpdb->query($wpdb->prepare(
                "UPDATE {$table} SET reserved=GREATEST(0,reserved-%d) WHERE event_id=%d AND sector_key=%s",
                (int)$item['quantity'], $event_id, $item['sector_key']
            ));
        }
        if ($order_id > 0) { $this->release_table_reservations($order_id); }
    }

    private function create_mp_preference(int $order_id, WP_Post $event, array $items, int $face_total, int $fee_total, string $seller_token) {
        $lines=[];
        foreach ($items as $item) {
            $unit=(int)$item['unit_face_cents']+(int)$item['unit_fee_cents'];
            $discounted_quantity = (int)($item['discounted_quantity'] ?? 0);
            $regular_quantity = (int)$item['quantity'] - $discounted_quantity;
            if ($discounted_quantity > 0) {
                $discounted_unit = (int)$item['discounted_unit_face_cents'] + (int)$item['discounted_unit_fee_cents'];
                $lines[]=['id'=>$item['sector_key'].'-discount','title'=>$event->post_title.' - '.$item['name'].' (desconto)','currency_id'=>'BRL','quantity'=>$discounted_quantity,'unit_price'=>$discounted_unit/100];
            }
            if ($regular_quantity > 0) {
                $lines[]=['id'=>$item['sector_key'],'title'=>$event->post_title.' - '.$item['name'],'currency_id'=>'BRL','quantity'=>$regular_quantity,'unit_price'=>$unit/100];
            }
        }
        $callback=rest_url('wpie/v1/mercadopago-webhook');
        $payload=[
            'items'=>$lines,'marketplace_fee'=>$fee_total/100,
            'external_reference'=>(string)$order_id,
            'expires'=>true,
            'expiration_date_from'=>gmdate('Y-m-d\\TH:i:s.000P'),
            'expiration_date_to'=>gmdate('Y-m-d\\TH:i:s.000P',time()+30*MINUTE_IN_SECONDS),
            'notification_url'=>add_query_arg('order_id',$order_id,$callback),
            'back_urls'=>['success'=>add_query_arg('wpie_order','success',get_permalink($event)),'failure'=>add_query_arg('wpie_order','failure',get_permalink($event)),'pending'=>add_query_arg('wpie_order','pending',get_permalink($event))],
            'auto_return'=>'approved',
            'statement_descriptor'=>'INGRESSO EVENTO',
        ];
        $response=wp_remote_post('https://api.mercadopago.com/checkout/preferences',[
            'timeout'=>25,'headers'=>['Authorization'=>'Bearer '.$seller_token,'Content-Type'=>'application/json','X-Idempotency-Key'=>'wpie-order-'.$order_id],
            'body'=>wp_json_encode($payload),
        ]);
        if (is_wp_error($response)) { return $response; }
        $code=wp_remote_retrieve_response_code($response); $body=json_decode(wp_remote_retrieve_body($response),true);
        if ($code < 200 || $code >= 300 || empty($body['init_point'])) {
            return new WP_Error('wpie_mp_preference_failed',$body['message'] ?? __('Não foi possível iniciar o checkout Mercado Pago.','wp-ingresso-evento'));
        }
        return $body;
    }

    public function mark_order_paid(int $order_id,string $payment_id): void {
        global $wpdb;
        if (get_post_meta($order_id, '_wpie_order_status', true) === 'cancelled') {
            $late = $wpdb->update(
                $wpdb->postmeta,
                ['meta_value' => 'paid_after_cancellation_review'],
                ['post_id' => $order_id, 'meta_key' => '_wpie_order_status', 'meta_value' => 'cancelled'],
                ['%s'], ['%d','%s','%s']
            );
            if ($late === 1) {
                update_post_meta($order_id, '_wpie_late_payment_id', $payment_id);
                update_post_meta($order_id, '_wpie_table_reservation_error', 'payment_received_after_organizer_cancellation');
                wp_mail(get_option('admin_email'), __('Pagamento recebido após cancelamento de reserva - WP Ingresso Eventos', 'wp-ingresso-evento'), sprintf(__('O pedido %1$d recebeu confirmação de pagamento depois de o organizador cancelar a reserva e liberar as mesas. Nenhuma mesa foi confirmada nem ingresso emitido automaticamente. Verifique a transação e providencie reembolso ou solução manual.', 'wp-ingresso-evento'), $order_id));
            }
            return;
        }
        // Compare-and-set makes repeated webhooks idempotent across concurrent requests.
        if (get_post_meta($order_id, '_wpie_table_reservation_version', true) === '1' && !$this->claim_table_reservations($order_id)) {
            $late = $wpdb->update($wpdb->postmeta, ['meta_value'=>'paid_after_expiry_review'], ['post_id'=>$order_id,'meta_key'=>'_wpie_order_status','meta_value'=>'pending'], ['%s'], ['%d','%s','%s']);
            if ($late === 1) {
                update_post_meta($order_id, '_wpie_late_payment_id', $payment_id);
                update_post_meta($order_id, '_wpie_table_reservation_error', 'reservation_missing_or_expired');
                wp_mail(get_option('admin_email'), __('Pagamento recebido sem reserva válida de mesa - WP Ingresso Eventos', 'wp-ingresso-evento'), sprintf(__('O pedido %1$d foi pago, mas a reserva exclusiva de uma ou mais mesas não estava mais válida. Nenhuma mesa foi confirmada nem ingresso emitido automaticamente. Verifique a transação e providencie reembolso ou solução manual.', 'wp-ingresso-evento'), $order_id));
            }
            return;
        }
        $claimed=$wpdb->update($wpdb->postmeta,['meta_value'=>'paid'],['post_id'=>$order_id,'meta_key'=>'_wpie_order_status','meta_value'=>'pending'],['%s'],['%d','%s','%s']);
        if ($claimed !== 1) {
            if (get_post_meta($order_id, '_wpie_table_reservation_version', true) === '1') { $this->release_table_reservations($order_id); }
            if (get_post_meta($order_id,'_wpie_order_status',true)==='paid') { $this->ensure_tickets_issued($order_id); }
            return;
        }
        $event_id=(int)get_post_meta($order_id,'_wpie_event_id',true);
        $items=get_post_meta($order_id,'_wpie_items',true);
        $table=$wpdb->prefix.'wpie_inventory';
        foreach ((array)$items as $item) {
            $wpdb->query($wpdb->prepare("UPDATE {$table} SET reserved=GREATEST(0,reserved-%d),sold=sold+%d WHERE event_id=%d AND sector_key=%s",(int)$item['quantity'],(int)$item['quantity'],$event_id,$item['sector_key']));
        }
        if (get_post_meta($order_id, '_wpie_table_reservation_version', true) === '1') {
            $table_reservations = $wpdb->prefix . 'wpie_table_reservations';
            $selected = get_post_meta($order_id, '_wpie_selected_tables', true);
            $selected = is_array($selected) ? array_values(array_unique(array_map('absint', $selected))) : [];
            foreach ($selected as $number) {
                $wpdb->query($wpdb->prepare(
                    "UPDATE {$table_reservations} SET status='sold',updated_at=%s WHERE event_id=%d AND table_number=%d AND order_id=%d AND status='confirming'",
                    current_time('mysql', true), $event_id, $number, $order_id
                ));
            }
        }
        update_post_meta($order_id,'_wpie_order_status','paid');
        update_post_meta($order_id,'_wpie_payment_id',$payment_id);
        update_post_meta($order_id,'_wpie_paid_at',current_time('mysql',true));
        $discount_quantity = (int)get_post_meta($order_id,'_wpie_discount_quantity',true);
        $discount_key = (string)get_post_meta($order_id,'_wpie_discount_code_key',true);
        if ($discount_quantity > 0 && $discount_key !== '') {
            $discount_table = $wpdb->prefix . 'wpie_discount_inventory';
            $wpdb->query($wpdb->prepare(
                "UPDATE {$discount_table} SET reserved=GREATEST(0,reserved-%d),sold=sold+%d WHERE event_id=%d AND code_key=%s",
                $discount_quantity, $discount_quantity, $event_id, $discount_key
            ));
        }
        $this->ensure_tickets_issued($order_id);
    }

    private function build_static_pix_payload(string $key, string $name, string $city, float $amount, string $txid): string {
        $field = static function(string $id, string $value): string { return $id . str_pad((string)strlen($value), 2, '0', STR_PAD_LEFT) . $value; };
        $merchant = $field('00','BR.GOV.BCB.PIX') . $field('01',$key);
        $additional = $field('05',substr(preg_replace('/[^A-Za-z0-9]/','',$txid) ?: '***',0,25));
        $payload = $field('00','01') . $field('26',$merchant) . $field('52','0000') . $field('53','986') . $field('54',number_format($amount,2,'.','')) . $field('58','BR') . $field('59',substr(remove_accents($name),0,25)) . $field('60',substr(remove_accents($city),0,15)) . $field('62',$additional) . '6304';
        $crc = 0xFFFF; for ($i=0,$len=strlen($payload);$i<$len;$i++) { $crc ^= ord($payload[$i]) << 8; for ($j=0;$j<8;$j++) { $crc = ($crc & 0x8000) ? (($crc << 1) ^ 0x1021) : ($crc << 1); $crc &= 0xFFFF; } }
        return $payload . strtoupper(str_pad(dechex($crc),4,'0',STR_PAD_LEFT));
    }

    /**
     * Organizer-only cancellation for an unpaid order holding table reservations.
     * Paid orders are immutable here; refund/reversal must be handled through the
     * payment provider before any sold table can be released.
     */
    public function cancel_table_reservation(): void {
        if (!is_user_logged_in()) { auth_redirect(); exit; }
        $order_id = absint($_POST['order_id'] ?? 0);
        $event_id = (int)get_post_meta($order_id, '_wpie_event_id', true);
        $event = get_post($event_id);
        $nonce = sanitize_text_field(wp_unslash($_POST['_wpnonce'] ?? ''));
        if (!$order_id || !$event || $event->post_type !== 'wpie_event' ||
            (int)$event->post_author !== get_current_user_id() ||
            !current_user_can('edit_post', $event_id) ||
            !wp_verify_nonce($nonce, 'wpie_cancel_table_reservation_' . $order_id)) {
            wp_die(esc_html__('Não foi possível validar o cancelamento desta reserva.', 'wp-ingresso-evento'), 403);
        }
        global $wpdb;
        $status = (string)get_post_meta($order_id, '_wpie_order_status', true);
        if (!in_array($status, ['pending','pending_manual'], true)) {
            wp_die(esc_html__('Somente pedidos ainda não pagos podem ser cancelados por esta ação. Pedidos pagos exigem estorno confirmado pelo provedor.', 'wp-ingresso-evento'), 409);
        }
        $claimed = $wpdb->update(
            $wpdb->postmeta,
            ['meta_value' => 'cancelled'],
            ['post_id' => $order_id, 'meta_key' => '_wpie_order_status', 'meta_value' => $status],
            ['%s'], ['%d','%s','%s']
        );
        if ($claimed !== 1) {
            wp_die(esc_html__('O pedido foi alterado por outra operação. Atualize a página e confira o estado atual.', 'wp-ingresso-evento'), 409);
        }
        $items = get_post_meta($order_id, '_wpie_items', true);
        $this->release_inventory($event_id, (array)$items, $order_id);
        $discount_quantity = (int)get_post_meta($order_id, '_wpie_discount_quantity', true);
        $discount_key = (string)get_post_meta($order_id, '_wpie_discount_code_key', true);
        if ($discount_quantity > 0 && $discount_key !== '') {
            $this->release_discount_inventory($event_id, $discount_key, $discount_quantity);
        }
        update_post_meta($order_id, '_wpie_cancelled_by', get_current_user_id());
        update_post_meta($order_id, '_wpie_cancelled_at', current_time('mysql', true));
        wp_safe_redirect(add_query_arg(['wpie_tab'=>'eventos','wpie_table_cancelled'=>'1'], wp_get_referer() ?: home_url('/')));
        exit;
    }

    private function render_organizer_table_ledger(int $event_id): string {
        global $wpdb;
        $table = $wpdb->prefix . 'wpie_table_reservations';
        $exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table));
        if ($exists !== $table) { return ''; }
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT table_number,order_id,status,expires_at,updated_at FROM {$table}
             WHERE event_id=%d AND status IN ('reserved','confirming','sold')
             ORDER BY table_number ASC",
            $event_id
        ), ARRAY_A);
        $html = '<details class="wpie-organizer-table-ledger"><summary>' . esc_html__('Reservas e vendas de mesas', 'wp-ingresso-evento') . ' (' . count($rows) . ')</summary>';
        if (!$rows) { return $html . '<p>' . esc_html__('Ainda não existem reservas ou vendas de mesas.', 'wp-ingresso-evento') . '</p></details>'; }
        $html .= '<div class="wpie-ledger-scroll"><table class="wpie-ledger"><thead><tr><th>' . esc_html__('Mesa','wp-ingresso-evento') . '</th><th>' . esc_html__('Estado','wp-ingresso-evento') . '</th><th>' . esc_html__('Pedido / comprador','wp-ingresso-evento') . '</th><th>' . esc_html__('Prazo / atualização','wp-ingresso-evento') . '</th><th>' . esc_html__('Ação','wp-ingresso-evento') . '</th></tr></thead><tbody>';
        foreach ($rows as $row) {
            $order_id = (int)$row['order_id'];
            $order_status = $order_id ? (string)get_post_meta($order_id, '_wpie_order_status', true) : '';
            $buyer_id = $order_id ? (int)get_post_field('post_author', $order_id) : 0;
            $buyer = $buyer_id ? get_userdata($buyer_id) : false;
            $buyer_label = $buyer ? $buyer->display_name . ' (' . $buyer->user_email . ')' : __('Comprador indisponível', 'wp-ingresso-evento');
            $state = $row['status'] === 'sold' ? __('Vendida', 'wp-ingresso-evento') : ($row['status'] === 'confirming' ? __('Confirmando pagamento', 'wp-ingresso-evento') : __('Reservada', 'wp-ingresso-evento'));
            $deadline = $row['status'] === 'sold' ? __('Pagamento confirmado', 'wp-ingresso-evento') : date_i18n(get_option('date_format') . ' ' . get_option('time_format'), (int)$row['expires_at']);
            $html .= '<tr><td><strong>' . (int)$row['table_number'] . '</strong></td><td>' . esc_html($state) . '</td><td>' .
                ($order_id ? '<a href="' . esc_url(get_edit_post_link($order_id)) . '">#' . $order_id . '</a><br>' : '') . esc_html($buyer_label) .
                '</td><td>' . esc_html($deadline) . '</td><td>';
            if ($order_id && $row['status'] === 'reserved' && in_array($order_status, ['pending','pending_manual'], true)) {
                $html .= '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" onsubmit="return confirm(\'' . esc_js(__('Cancelar o pedido e liberar todas as mesas deste pedido?', 'wp-ingresso-evento')) . '\')">' .
                    '<input type="hidden" name="action" value="wpie_cancel_table_reservation"><input type="hidden" name="order_id" value="' . $order_id . '">' .
                    wp_nonce_field('wpie_cancel_table_reservation_' . $order_id, '_wpnonce', true, false) .
                    '<button type="submit" class="button button-secondary">' . esc_html__('Cancelar reserva', 'wp-ingresso-evento') . '</button></form>';
            } else {
                $html .= '—';
            }
            $html .= '</td></tr>';
        }
        $html .= '</tbody></table></div><p class="description">' . esc_html__('O cancelamento libera todas as mesas e a capacidade do pedido somente enquanto o pagamento estiver pendente. Mesas vendidas não são liberadas por esta tela.', 'wp-ingresso-evento') . '</p></details>';
        return $html;
    }

    public function confirm_manual_payment(): void {
        if (!is_user_logged_in()) { auth_redirect(); exit; }
        $order_id=absint($_POST['order_id']??0); $event_id=(int)get_post_meta($order_id,'_wpie_event_id',true); $event=get_post($event_id);
        if (!$order_id || !$event || (int)$event->post_author!==get_current_user_id() || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['_wpnonce']??'')),'wpie_confirm_manual_'.$order_id) || get_post_meta($order_id,'_wpie_payment_provider',true)!=='pix_manual' || get_post_meta($order_id,'_wpie_order_status',true)!=='pending_manual') { wp_die(esc_html__('Não foi possível validar a confirmação deste pagamento.', 'wp-ingresso-evento'),403); }
        global $wpdb;
        $claimed=$wpdb->update($wpdb->postmeta,['meta_value'=>'pending'],['post_id'=>$order_id,'meta_key'=>'_wpie_order_status','meta_value'=>'pending_manual'],['%s'],['%d','%s','%s']);
        if ($claimed !== 1) { wp_die(esc_html__('Este pedido já foi confirmado, expirou ou não está mais pendente.', 'wp-ingresso-evento'),409); }
        $this->mark_order_paid($order_id,'manual-confirmed-by-organizer');
        wp_safe_redirect(add_query_arg(['wpie_tab'=>'recebimentos','wpie_manual_confirmed'=>'1'],wp_get_referer()?:home_url('/'))); exit;
    }

    private function ensure_tickets_issued(int $order_id): void {
        $event_id=(int)get_post_meta($order_id,'_wpie_event_id',true);
        $items=get_post_meta($order_id,'_wpie_items',true);
        $user_id=(int)get_post_field('post_author',$order_id);
        foreach ((array)$items as $item) {
            $existing=get_posts(['post_type'=>'wpie_ticket','post_status'=>'publish','numberposts'=>-1,'fields'=>'ids','meta_query'=>[
                ['key'=>'_wpie_order_id','value'=>$order_id],
                ['key'=>'_wpie_sector_key','value'=>$item['sector_key']]
            ]]);
            $discounted_existing=0;
            foreach ($existing as $ticket_id) {
                if (get_post_meta($ticket_id,'_wpie_discount_applied',true)==='1') { $discounted_existing++; }
            }
            $discounted_target=(int)($item['discounted_quantity']??0);
            $discounted_missing=max(0,$discounted_target-$discounted_existing);
            for ($i=0;$i<$discounted_missing;$i++) {
                $discounted_item=$item;
                $discounted_item['unit_face_cents']=(int)($item['discounted_unit_face_cents']??$item['unit_face_cents']);
                $discounted_item['unit_fee_cents']=(int)($item['discounted_unit_fee_cents']??$item['unit_fee_cents']);
                $discounted_item['discount_applied']=true;
                $issued=$this->issue_ticket($order_id,$event_id,$user_id,$discounted_item);
                if (!is_wp_error($issued)) { add_post_meta($order_id,'_wpie_ticket_id',$issued['ticket_id']); }
            }
            $regular_existing=max(0,count($existing)-$discounted_existing);
            $regular_target=max(0,(int)$item['quantity']-$discounted_target);
            $regular_missing=max(0,$regular_target-$regular_existing);
            for ($i=0;$i<$regular_missing;$i++) {
                $regular_item=$item;
                $regular_item['discount_applied']=false;
                $issued=$this->issue_ticket($order_id,$event_id,$user_id,$regular_item);
                if (!is_wp_error($issued)) { add_post_meta($order_id,'_wpie_ticket_id',$issued['ticket_id']); }
            }
        }
    }

    private function issue_ticket(int $order_id,int $event_id,int $user_id,array $item) {
        $serial='WPIE-'.strtoupper(wp_generate_password(5,false,false)).'-'.strtoupper(bin2hex(random_bytes(6)));
        $token=bin2hex(random_bytes(32));
        $ticket_id=wp_insert_post(['post_type'=>'wpie_ticket','post_status'=>'publish','post_title'=>$serial,'post_author'=>$user_id],true);
        if (is_wp_error($ticket_id)) { return $ticket_id; }
        update_post_meta($ticket_id,'_wpie_serial',$serial);
        update_post_meta($ticket_id,'_wpie_token_hash',hash('sha256',$token));
        update_post_meta($ticket_id,'_wpie_token_encrypted',$this->encrypt($token));
        update_post_meta($ticket_id,'_wpie_order_id',$order_id);
        update_post_meta($ticket_id,'_wpie_event_id',$event_id);
        update_post_meta($ticket_id,'_wpie_sector',$item['name']);
        update_post_meta($ticket_id,'_wpie_sector_key',$item['sector_key']);
        update_post_meta($ticket_id,'_wpie_ticket_status','valid');
        update_post_meta($ticket_id,'_wpie_checkin_at','');
        update_post_meta($ticket_id,'_wpie_discount_applied',!empty($item['discount_applied'])?'1':'0');
        update_post_meta($ticket_id,'_wpie_face_value_cents',(int)$item['unit_face_cents']);
        update_post_meta($ticket_id,'_wpie_service_fee_cents',(int)$item['unit_fee_cents']);
        return ['ticket_id'=>$ticket_id,'serial'=>$serial];
    }

    private function encrypt(string $plain): string {
        if (!function_exists('openssl_encrypt')) { return ''; }
        $key=hash('sha256',wp_salt('auth'),true); $iv=random_bytes(12); $tag='';
        $cipher=openssl_encrypt($plain,'aes-256-gcm',$key,OPENSSL_RAW_DATA,$iv,$tag);
        return $cipher===false ? '' : base64_encode($iv.$tag.$cipher);
    }
    private function decrypt(string $encoded): string {
        if (!function_exists('openssl_decrypt') || !$encoded) { return ''; }
        $raw=base64_decode($encoded,true); if ($raw===false || strlen($raw)<29) { return ''; }
        $key=hash('sha256',wp_salt('auth'),true);
        $plain=openssl_decrypt(substr($raw,28),'aes-256-gcm',$key,OPENSSL_RAW_DATA,substr($raw,0,12),substr($raw,12,16));
        return is_string($plain)?$plain:'';
    }

    private function get_organizer_token(int $user_id, int $event_id = 0): string {
        $per_event = get_user_meta($user_id, '_wpie_payment_scope', true) === 'per_event';
        if ($per_event && $event_id) {
            $provider=(string)get_post_meta($event_id,'_wpie_payment_provider',true);
            if ($provider==='mercadopago') {
                $expires=(int)get_post_meta($event_id,'_wpie_mp_token_expires',true);
                $event_token=$this->decrypt((string)get_post_meta($event_id,'_wpie_mp_access_token',true));
                if ($event_token && (!$expires || $expires>time()+300)) { return $event_token; }
                $refresh=$this->decrypt((string)get_post_meta($event_id,'_wpie_mp_refresh_token',true));
                if (!$refresh) { return ''; }
                $refreshed=$this->refresh_mp_token($refresh);
                if (!$refreshed) { return ''; }
                update_post_meta($event_id,'_wpie_mp_access_token',$this->encrypt($refreshed['access_token']));
                if (!empty($refreshed['refresh_token'])) { update_post_meta($event_id,'_wpie_mp_refresh_token',$this->encrypt($refreshed['refresh_token'])); }
                update_post_meta($event_id,'_wpie_mp_token_expires',time()+absint($refreshed['expires_in']??0));
                return $refreshed['access_token'];
            }
            if ($provider!=='') { return ''; }
        }
        $auth_method = get_user_meta($user_id, '_wpie_mp_auth_method', true) ?: 'oauth';
        if ($auth_method === 'api_key') {
            return $this->decrypt((string)get_user_meta($user_id, '_wpie_mp_api_token', true));
        }
        $expires=(int)get_user_meta($user_id,'_wpie_mp_token_expires',true);
        $token=$this->decrypt((string)get_user_meta($user_id,'_wpie_mp_access_token',true));
        if ($token && $expires > time()+300) { return $token; }
        $refresh=$this->decrypt((string)get_user_meta($user_id,'_wpie_mp_refresh_token',true));
        if (!$refresh) { return ''; }
        $refreshed=$this->refresh_mp_token($refresh);
        if (!$refreshed) { return ''; }
        update_user_meta($user_id,'_wpie_mp_access_token',$this->encrypt($refreshed['access_token']));
        if (!empty($refreshed['refresh_token'])) { update_user_meta($user_id,'_wpie_mp_refresh_token',$this->encrypt($refreshed['refresh_token'])); }
        update_user_meta($user_id,'_wpie_mp_token_expires',time()+absint($refreshed['expires_in']??0));
        return $refreshed['access_token'];
    }

    private function refresh_mp_token(string $refresh_token): array {
        $client_id=defined('WPIE_MP_CLIENT_ID')?WPIE_MP_CLIENT_ID:(class_exists('WPIE_Gateway_Admin')?WPIE_Gateway_Admin::platform_credential('mercadopago','client_id'):'');
        $secret=defined('WPIE_MP_CLIENT_SECRET')?WPIE_MP_CLIENT_SECRET:(class_exists('WPIE_Gateway_Admin')?WPIE_Gateway_Admin::platform_credential('mercadopago','client_secret'):'');
        if (!$client_id || !$secret) { return []; }
        $response=wp_remote_post('https://api.mercadopago.com/oauth/token',[
            'timeout'=>25,'headers'=>['Content-Type'=>'application/json'],
            'body'=>wp_json_encode(['client_id'=>$client_id,'client_secret'=>$secret,'grant_type'=>'refresh_token','refresh_token'=>$refresh_token])
        ]);
        if (is_wp_error($response) || wp_remote_retrieve_response_code($response)>=300) { return []; }
        $data=json_decode(wp_remote_retrieve_body($response),true);
        return is_array($data)&&!empty($data['access_token'])?$data:[];
    }

    public function save_payment_settings(): void {
        if (!is_user_logged_in() || !current_user_can('edit_posts')) { wp_die(esc_html__('Acesso não autorizado.','wp-ingresso-evento'),403); }
        $user_id=get_current_user_id();
        $nonce=sanitize_text_field(wp_unslash($_POST['wpie_payment_nonce']??''));
        if (!wp_verify_nonce($nonce,'wpie_payment_settings_'.$user_id)) { wp_die(esc_html__('Sessão expirada. Atualize a página e tente novamente.','wp-ingresso-evento'),403); }
        $scope=sanitize_key(wp_unslash($_POST['payment_scope']??'all_events'));
        if (!in_array($scope,['all_events','per_event'],true)) { $scope='all_events'; }
        update_user_meta($user_id,'_wpie_payment_scope',$scope);
        $method=sanitize_key(wp_unslash($_POST['mp_auth_method']??'oauth'));
        if (!in_array($method,['oauth','api_key'],true)) { $method='oauth'; }
        update_user_meta($user_id,'_wpie_mp_auth_method',$method);
        $api_token=trim((string)wp_unslash($_POST['mp_api_token']??''));
        if ($api_token!=='') { update_user_meta($user_id,'_wpie_mp_api_token',$this->encrypt(sanitize_text_field($api_token))); }
        $seller_id=sanitize_text_field(wp_unslash($_POST['mp_seller_id']??''));
        if ($seller_id!=='') { update_user_meta($user_id,'_wpie_mp_user_id',$seller_id); }
        if (!empty($_POST['clear_mp_api_token'])) { delete_user_meta($user_id,'_wpie_mp_api_token'); }
        wp_safe_redirect(add_query_arg('wpie_payment_saved','1',wp_get_referer()?:home_url('/'))); exit;
    }

    public function save_event_payment(): void {
        if (!is_user_logged_in()) { auth_redirect(); exit; }
        $event_id=absint($_POST['event_id']??0); $event=get_post($event_id);
        $nonce=sanitize_text_field(wp_unslash($_POST['wpie_event_payment_nonce']??''));
        if (!$event || $event->post_type!=='wpie_event' || (int)$event->post_author!==get_current_user_id() ||
            !current_user_can('edit_post',$event_id) || !wp_verify_nonce($nonce,'wpie_event_payment_'.$event_id)) {
            wp_die(esc_html__('Não foi possível validar a configuração de pagamento do evento.','wp-ingresso-evento'),403);
        }
        $provider=sanitize_key(wp_unslash($_POST['event_payment_provider']??''));
        if (!in_array($provider,['inherit','mercadopago'],true)) { $provider='inherit'; }
        update_post_meta($event_id,'_wpie_payment_provider',$provider==='inherit'?'':$provider);
        if ($provider==='mercadopago') {
            $api_token=trim((string)wp_unslash($_POST['event_mp_api_token']??''));
            if ($api_token!=='') { update_post_meta($event_id,'_wpie_mp_access_token',$this->encrypt(sanitize_text_field($api_token))); }
            $seller_id=sanitize_text_field(wp_unslash($_POST['event_mp_seller_id']??''));
            if ($seller_id!=='') { update_post_meta($event_id,'_wpie_mp_user_id',$seller_id); }
            if (!empty($_POST['clear_event_mp_api_token'])) {
                delete_post_meta($event_id,'_wpie_mp_access_token');
                delete_post_meta($event_id,'_wpie_mp_refresh_token');
                delete_post_meta($event_id,'_wpie_mp_token_expires');
                delete_post_meta($event_id,'_wpie_mp_user_id');
            }
        } else {
            delete_post_meta($event_id,'_wpie_mp_access_token');
            delete_post_meta($event_id,'_wpie_mp_refresh_token');
            delete_post_meta($event_id,'_wpie_mp_token_expires');
            delete_post_meta($event_id,'_wpie_mp_user_id');
        }
        wp_safe_redirect(add_query_arg(['wpie_tab'=>'eventos','wpie_payment_saved'=>'1'],wp_get_referer()?:home_url('/'))); exit;
    }

    public function start_oauth(): void {
        if (!is_user_logged_in() || !current_user_can('edit_posts')) { wp_die(esc_html__('Acesso não autorizado.','wp-ingresso-evento'),403); }
        $client_id=defined('WPIE_MP_CLIENT_ID')?WPIE_MP_CLIENT_ID:(class_exists('WPIE_Gateway_Admin')?WPIE_Gateway_Admin::platform_credential('mercadopago','client_id'):'');
        if (!$client_id) { wp_die(esc_html__('Configure WPIE_MP_CLIENT_ID e WPIE_MP_CLIENT_SECRET no wp-config.php.','wp-ingresso-evento'),500); }
        $state=wp_generate_password(40,false,false);
        $event_id=absint($_GET['event_id']??0);
        $redirect=wp_get_referer()?:home_url('/');
        if ($event_id) {
            $nonce=sanitize_text_field(wp_unslash($_GET['_wpnonce']??''));
            $event=get_post($event_id);
            if (!$event || $event->post_type!=='wpie_event' || (int)$event->post_author!==get_current_user_id() || !wp_verify_nonce($nonce,'wpie_event_mp_'.$event_id)) {
                wp_die(esc_html__('Evento inválido para conectar o recebimento.','wp-ingresso-evento'),403);
            }
        }
        set_transient('wpie_mp_oauth_'.hash('sha256',$state),['user_id'=>get_current_user_id(),'event_id'=>$event_id,'redirect'=>$redirect],10*MINUTE_IN_SECONDS);
        $redirect=admin_url('admin-post.php?action=wpie_mp_oauth_callback');
        $url=add_query_arg(['client_id'=>$client_id,'response_type'=>'code','platform_id'=>'mp','state'=>$state,'redirect_uri'=>$redirect],'https://auth.mercadopago.com/authorization');
        wp_redirect(esc_url_raw($url)); exit;
    }

    public function oauth_callback(): void {
        $state=sanitize_text_field(wp_unslash($_GET['state']??'')); $code=sanitize_text_field(wp_unslash($_GET['code']??''));
        $oauth_data=get_transient('wpie_mp_oauth_'.hash('sha256',$state));
        delete_transient('wpie_mp_oauth_'.hash('sha256',$state));
        $user_id=is_array($oauth_data)?absint($oauth_data['user_id']??0):absint($oauth_data);
        $event_id=is_array($oauth_data)?absint($oauth_data['event_id']??0):0;
        if (!$user_id || !$code) { wp_die(esc_html__('Autorização Mercado Pago inválida ou expirada.','wp-ingresso-evento'),403); }
        $client_id=defined('WPIE_MP_CLIENT_ID')?WPIE_MP_CLIENT_ID:(class_exists('WPIE_Gateway_Admin')?WPIE_Gateway_Admin::platform_credential('mercadopago','client_id'):'');
        $secret=defined('WPIE_MP_CLIENT_SECRET')?WPIE_MP_CLIENT_SECRET:(class_exists('WPIE_Gateway_Admin')?WPIE_Gateway_Admin::platform_credential('mercadopago','client_secret'):'');
        $response=wp_remote_post('https://api.mercadopago.com/oauth/token',['timeout'=>25,'headers'=>['Content-Type'=>'application/json'],'body'=>wp_json_encode([
            'client_id'=>$client_id,'client_secret'=>$secret,'grant_type'=>'authorization_code','code'=>$code,'redirect_uri'=>admin_url('admin-post.php?action=wpie_mp_oauth_callback')
        ])]);
        if (is_wp_error($response)) { wp_die(esc_html($response->get_error_message()),502); }
        $data=json_decode(wp_remote_retrieve_body($response),true);
        if (wp_remote_retrieve_response_code($response)>=300 || empty($data['access_token'])) { wp_die(esc_html__('Não foi possível concluir a autorização do Mercado Pago.','wp-ingresso-evento'),502); }
        if ($event_id) {
            update_post_meta($event_id,'_wpie_mp_access_token',$this->encrypt($data['access_token']));
            update_post_meta($event_id,'_wpie_mp_refresh_token',$this->encrypt($data['refresh_token']??''));
            update_post_meta($event_id,'_wpie_mp_token_expires',time()+absint($data['expires_in']??0));
            update_post_meta($event_id,'_wpie_mp_user_id',sanitize_text_field((string)($data['user_id']??'')));
            update_post_meta($event_id,'_wpie_payment_provider','mercadopago');
        } else {
            update_user_meta($user_id,'_wpie_mp_access_token',$this->encrypt($data['access_token']));
            if (!empty($data['refresh_token'])) { update_user_meta($user_id,'_wpie_mp_refresh_token',$this->encrypt($data['refresh_token'])); }
            update_user_meta($user_id,'_wpie_mp_token_expires',time()+absint($data['expires_in']??0));
            update_user_meta($user_id,'_wpie_mp_user_id',sanitize_text_field((string)($data['user_id']??'')));
            update_user_meta($user_id,'_wpie_mp_auth_method','oauth');
        }
        $redirect=is_array($oauth_data)?(string)($oauth_data['redirect']??''):get_author_posts_url($user_id);
        wp_safe_redirect(add_query_arg('wpie_mp_connected','1',$redirect?:home_url('/'))); exit;
    }

    public function register_routes(): void {
        register_rest_route('wpie/v1','/mercadopago-webhook',['methods'=>'POST','callback'=>[$this,'mercadopago_webhook'],'permission_callback'=>'__return_true']);
        register_rest_route('wpie/v1','/celcoin-itp-callback',['methods'=>'GET','callback'=>[$this,'celcoin_itp_callback'],'permission_callback'=>'__return_true']);
        register_rest_route('wpie/v1','/celcoin-itp-webhook',['methods'=>'POST','callback'=>[$this,'celcoin_itp_webhook'],'permission_callback'=>'__return_true']);
        register_rest_route('wpie/v1','/picpay-webhook',['methods'=>'POST','callback'=>[$this,'picpay_webhook'],'permission_callback'=>'__return_true']);
        register_rest_route('wpie/v1','/infinitepay-webhook',['methods'=>'POST','callback'=>[$this,'infinitepay_webhook'],'permission_callback'=>'__return_true']);
        register_rest_route('wpie/v1','/stone-webhook',['methods'=>'POST','callback'=>[$this,'stone_webhook'],'permission_callback'=>'__return_true']);
        register_rest_route('wpie/v1','/paypal-return',['methods'=>'GET','callback'=>[$this,'paypal_return'],'permission_callback'=>'__return_true']);
        register_rest_route('wpie/v1','/paypal-webhook',['methods'=>'POST','callback'=>[$this,'paypal_webhook'],'permission_callback'=>'__return_true']);
        register_rest_route('wpie/v1','/efi-webhook',['methods'=>'POST','callback'=>[$this,'efi_webhook'],'permission_callback'=>'__return_true']);
        register_rest_route('wpie/v1','/efi-of-return',['methods'=>'GET','callback'=>['WPIE_Efi_Open_Finance','callback'],'permission_callback'=>'__return_true']);
        register_rest_route('wpie/v1','/efi-of-webhook',['methods'=>'POST','callback'=>['WPIE_Efi_Open_Finance','webhook'],'permission_callback'=>'__return_true']);
        register_rest_route('wpie/v1','/trio-webhook',['methods'=>'POST','callback'=>[$this,'trio_webhook'],'permission_callback'=>'__return_true']);
        register_rest_route('wpie/v1','/openpix-webhook',['methods'=>'POST','callback'=>[$this,'openpix_webhook'],'permission_callback'=>'__return_true']);
        register_rest_route('wpie/v1','/wepayments-webhook',['methods'=>'POST','callback'=>[$this,'wepayments_webhook'],'permission_callback'=>'__return_true']);
        register_rest_route('wpie/v1','/check-in',['methods'=>'POST','callback'=>[$this,'check_in'],'permission_callback'=>function(){return is_user_logged_in() && (current_user_can('manage_options') || current_user_can('edit_others_posts'));},'args'=>[
            'serial'=>['required'=>true,'type'=>'string'],'key'=>['required'=>true,'type'=>'string']
        ]]);
    }

    public function mercadopago_webhook(WP_REST_Request $request) {
        $order_id=absint($request->get_param('order_id'));
        $body=$request->get_json_params();
        $payment_id=sanitize_text_field($body['data']['id']??$request->get_param('data.id')??'');
        if (!$order_id || !$payment_id) { return new WP_Error('wpie_invalid_notification','Notificação incompleta.',['status'=>400]); }
        if (get_post_meta($order_id,'_wpie_order_status',true)==='paid') { $this->ensure_tickets_issued($order_id); return rest_ensure_response(['received'=>true,'duplicate'=>true]); }
        $event_id=(int)get_post_meta($order_id,'_wpie_event_id',true);
        $event=get_post($event_id);
        if (!$event) { return new WP_Error('wpie_order_not_found','Pedido não encontrado.',['status'=>404]); }
        $token=$this->decrypt((string)get_post_meta($order_id,'_wpie_payment_access_token',true));
        if (!$token) { $token=$this->get_organizer_token((int)$event->post_author,(int)$event->ID); }
        if (!$token) { return new WP_Error('wpie_seller_not_connected','Conta do organizador não conectada.',['status'=>409]); }
        $response=wp_remote_get('https://api.mercadopago.com/v1/payments/'.rawurlencode($payment_id),['timeout'=>20,'headers'=>['Authorization'=>'Bearer '.$token]]);
        if (is_wp_error($response) || wp_remote_retrieve_response_code($response)!==200) { return new WP_Error('wpie_payment_lookup_failed','Não foi possível confirmar o pagamento no Mercado Pago.',['status'=>502]); }
        $payment=json_decode(wp_remote_retrieve_body($response),true);
        $expected=(int)get_post_meta($order_id,'_wpie_total_cents',true);
        $event_uses_own_gateway=get_user_meta((int)$event->post_author,'_wpie_payment_scope',true)==='per_event' && get_post_meta((int)$event->ID,'_wpie_payment_provider',true)==='mercadopago';
        $seller_id=(string)get_post_meta($order_id,'_wpie_payment_seller_id',true);
        if ($seller_id==='') {
            $seller_id=$event_uses_own_gateway
                ? (string)get_post_meta((int)$event->ID,'_wpie_mp_user_id',true)
                : (string)get_user_meta((int)$event->post_author,'_wpie_mp_user_id',true);
        }
        if (($payment['status']??'')!=='approved' || (string)($payment['external_reference']??'')!==(string)$order_id || (int)round(((float)($payment['transaction_amount']??0))*100)!==$expected || ($payment['currency_id']??'')!=='BRL' || ($seller_id && (string)($payment['collector_id']??'')!==$seller_id)) {
            return new WP_Error('wpie_payment_not_approved','O pagamento não corresponde a este pedido ou ainda não foi aprovado.',['status'=>409]);
        }
        $order_status=get_post_meta($order_id,'_wpie_order_status',true);
        if ($order_status !== 'pending') {
            update_post_meta($order_id,'_wpie_late_payment_id',(string)$payment_id);
            update_post_meta($order_id,'_wpie_order_status','paid_after_expiry_review');
            wp_mail(get_option('admin_email'),__('Pagamento após expiração - WP Ingresso Eventos','wp-ingresso-evento'),
                sprintf(__('O pedido %1$d recebeu pagamento aprovado (%2$s) após a reserva expirar. Nenhum ingresso foi emitido; verifique o pagamento e providencie o reembolso ou solução manual.','wp-ingresso-evento'),$order_id,$payment_id));
            return new WP_Error('wpie_payment_after_expiry','Pagamento aprovado após expiração do pedido. A equipe foi notificada para análise.',['status'=>409]);
        }
        $this->mark_order_paid($order_id,(string)$payment_id);
        if (get_post_meta($order_id,'_wpie_order_status',true)!=='paid') {
            return new WP_Error('wpie_order_state_conflict','Não foi possível confirmar o pedido de forma segura.',['status'=>409]);
        }
        return rest_ensure_response(['received'=>true,'paid'=>true]);
    }

    private function complete_paypal_order(int $order_id, string $paypal_order_id) {
        $captured = WPIE_Extra_Gateways::paypal_capture($order_id,$paypal_order_id);
        if (is_wp_error($captured)) { return $captured; }
        $status = (string)get_post_meta($order_id,'_wpie_order_status',true);
        if ($status === 'paid') { $this->ensure_tickets_issued($order_id); return ['paid'=>true,'duplicate'=>true]; }
        if ($status !== 'pending') {
            update_post_meta($order_id,'_wpie_late_payment_id','paypal:'.$captured['capture_id']);
            update_post_meta($order_id,'_wpie_order_status','paid_after_expiry_review');
            wp_mail(get_option('admin_email'),__('Pagamento PayPal após expiração - WP Ingresso Eventos','wp-ingresso-evento'),
                sprintf(__('O pedido %1$d foi capturado no PayPal após a reserva expirar. Nenhum ingresso foi emitido; verifique o pagamento e providencie reembolso ou solução manual.','wp-ingresso-evento'),$order_id));
            return new WP_Error('wpie_paypal_late_payment','Pagamento capturado após expiração; encaminhado para revisão.',['status'=>409]);
        }
        $this->mark_order_paid($order_id,'paypal:'.$captured['capture_id']);
        if (get_post_meta($order_id,'_wpie_order_status',true) !== 'paid') {
            return new WP_Error('wpie_paypal_state_conflict','Não foi possível confirmar o pedido de forma segura.',['status'=>409]);
        }
        return ['paid'=>true,'capture_id'=>$captured['capture_id']];
    }

    public function paypal_return(WP_REST_Request $request) {
        $order_id = absint($request->get_param('order_id'));
        $state = sanitize_text_field((string)$request->get_param('state'));
        $paypal_order_id = sanitize_text_field((string)$request->get_param('token'));
        if (!$order_id || !$state || !$paypal_order_id || get_post_meta($order_id,'_wpie_payment_provider',true) !== 'paypal') {
            return new WP_Error('wpie_paypal_return_invalid','Retorno PayPal incompleto ou inválido.',['status'=>400]);
        }
        $expected_hash = (string)get_post_meta($order_id,'_wpie_paypal_state_hash',true);
        if (!$expected_hash || !hash_equals($expected_hash,hash('sha256',$state)) ||
            !hash_equals((string)get_post_meta($order_id,'_wpie_paypal_order_id',true),$paypal_order_id)) {
            return new WP_Error('wpie_paypal_return_state','Não foi possível validar a sessão de retorno PayPal.',['status'=>403]);
        }
        $result = $this->complete_paypal_order($order_id,$paypal_order_id);
        $event_id = absint(get_post_meta($order_id,'_wpie_event_id',true));
        $redirect = $event_id ? get_permalink($event_id) : home_url('/');
        if (is_wp_error($result)) {
            $redirect = add_query_arg(['wpie_paypal_result'=>'pending','wpie_order'=>$order_id],$redirect);
        } else {
            $redirect = add_query_arg(['wpie_paypal_result'=>'paid','wpie_order'=>$order_id],$redirect);
        }
        wp_safe_redirect($redirect);
        exit;
    }

    public function paypal_webhook(WP_REST_Request $request) {
        $body = $request->get_json_params();
        if (!is_array($body) || empty($body['event_type'])) {
            return new WP_Error('wpie_paypal_webhook_invalid','Evento PayPal inválido.',['status'=>400]);
        }
        $event_type = sanitize_text_field((string)$body['event_type']);
        $resource = is_array($body['resource'] ?? null) ? $body['resource'] : [];
        $paypal_order_id = '';
        if ($event_type === 'CHECKOUT.ORDER.APPROVED' || $event_type === 'CHECKOUT.ORDER.COMPLETED') {
            $paypal_order_id = sanitize_text_field((string)($resource['id'] ?? ''));
        } elseif ($event_type === 'PAYMENT.CAPTURE.COMPLETED') {
            $paypal_order_id = sanitize_text_field((string)($resource['supplementary_data']['related_ids']['order_id'] ?? ''));
        } else {
            return rest_ensure_response(['received'=>true,'ignored'=>true]);
        }
        if (!$paypal_order_id) { return new WP_Error('wpie_paypal_webhook_reference','Evento PayPal sem referência de pedido.',['status'=>400]); }
        $orders = get_posts(['post_type'=>self::ORDER_TYPE,'post_status'=>'publish','numberposts'=>1,'fields'=>'ids','meta_key'=>'_wpie_paypal_order_id','meta_value'=>$paypal_order_id]);
        if (!$orders) { return new WP_Error('wpie_paypal_order_missing','Pedido PayPal não encontrado.',['status'=>404]); }
        $order_id = (int)$orders[0];
        if (!WPIE_Extra_Gateways::verify_paypal_webhook($order_id,$request)) {
            return new WP_Error('wpie_paypal_webhook_signature','Assinatura do webhook PayPal inválida ou Webhook ID não configurado.',['status'=>401]);
        }
        $result = $this->complete_paypal_order($order_id,$paypal_order_id);
        if (is_wp_error($result) && $result->get_error_code() !== 'wpie_paypal_late_payment') { return $result; }
        return rest_ensure_response(['received'=>true,'paid'=>!is_wp_error($result)]);
    }

    public function efi_webhook(WP_REST_Request $request) {
        if (!WPIE_Efi_Pix::mTLS_verified()) {
            return new WP_Error('wpie_efi_mtls_required', 'Webhook Efí recusado: o servidor não confirmou o certificado cliente mTLS.', ['status'=>401]);
        }
        $body = $request->get_json_params();
        $pix_items = is_array($body['pix'] ?? null) ? $body['pix'] : [];
        if (!$pix_items) { return rest_ensure_response(['received'=>true,'ignored'=>true]); }
        $processed = 0;
        foreach ($pix_items as $pix) {
            $txid = sanitize_text_field((string)($pix['txid'] ?? ''));
            if (!$txid) { continue; }
            $orders = get_posts(['post_type'=>self::ORDER_TYPE,'post_status'=>'publish','numberposts'=>1,'fields'=>'ids','meta_key'=>'_wpie_efi_txid','meta_value'=>$txid]);
            if (!$orders) { continue; }
            $order_id = (int)$orders[0];
            if (get_post_meta($order_id, '_wpie_payment_provider', true) !== 'efi') { continue; }
            $status = (string)get_post_meta($order_id, '_wpie_order_status', true);
            if ($status === 'paid') { $this->ensure_tickets_issued($order_id); $processed++; continue; }
            if (!WPIE_Efi_Pix::verify_payment($order_id)) { continue; }
            if ($status !== 'pending') {
                update_post_meta($order_id, '_wpie_late_payment_id', 'efi:' . $txid);
                update_post_meta($order_id, '_wpie_order_status', 'paid_after_expiry_review');
                wp_mail(get_option('admin_email'), __('Pagamento Efí após expiração - WP Ingresso Eventos', 'wp-ingresso-evento'),
                    sprintf(__('O pedido %1$d recebeu Pix liquidado após a expiração. Nenhum ingresso foi emitido; verifique o pagamento e providencie reembolso ou solução manual.', 'wp-ingresso-evento'), $order_id));
                continue;
            }
            $this->mark_order_paid($order_id, 'efi:' . $txid);
            if (get_post_meta($order_id, '_wpie_order_status', true) === 'paid') { $processed++; }
        }
        return rest_ensure_response(['received'=>true,'processed'=>$processed]);
    }

    public function poll_efi_of_order($order_id): void {
        $order_id = absint($order_id);
        if (!$order_id || get_post_meta($order_id, '_wpie_payment_provider', true) !== 'efi_open_finance') { return; }
        $order_status = (string)get_post_meta($order_id, '_wpie_order_status', true);
        if (!in_array($order_status, ['pending','expired'], true)) { return; }
        $detail = WPIE_Efi_Open_Finance::payments_for_order($order_id);
        if (is_wp_error($detail)) {
            $attempts = (int)get_post_meta($order_id, '_wpie_efi_of_poll_attempts', true) + 1;
            update_post_meta($order_id, '_wpie_efi_of_poll_attempts', $attempts);
            if ($attempts < 24) { wp_schedule_single_event(time() + min(60, 5 + $attempts * 3), 'wpie_efi_of_poll_order', [$order_id]); }
            return;
        }
        $order_status = (string)get_post_meta($order_id, '_wpie_order_status', true);
        if (!in_array($order_status, ['pending','expired'], true)) { return; }
        $payment_id = (string)get_post_meta($order_id, '_wpie_efi_of_payment_id', true);
        $own_id = (string)get_post_meta($order_id, '_wpie_efi_of_id_proprio', true);
        $expected = (int)get_post_meta($order_id, '_wpie_total_cents', true);
        $actual = (int)round(((float)($detail['valor'] ?? 0)) * 100);
        if ((string)($detail['identificadorPagamento'] ?? '') !== $payment_id ||
            (string)($detail['idProprio'] ?? '') !== $own_id || $actual !== $expected) {
            update_post_meta($order_id, '_wpie_efi_of_reconciliation_error', 'payment_identifier_own_id_or_amount_mismatch');
            return;
        }
        $status = strtolower((string)($detail['status'] ?? ''));
        update_post_meta($order_id, '_wpie_efi_of_payment_status', sanitize_key($status ?: 'unknown'));
        if ($status === 'aceito') {
            $end_to_end = sanitize_text_field((string)($detail['endToEndId'] ?? $payment_id));
            if ($order_status === 'expired') {
                global $wpdb;
                $claimed = $wpdb->update($wpdb->postmeta, ['meta_value'=>'paid_after_expiry_review'], ['post_id'=>$order_id,'meta_key'=>'_wpie_order_status','meta_value'=>'expired'], ['%s'], ['%d','%s','%s']);
                if ($claimed === 1) {
                    update_post_meta($order_id, '_wpie_late_payment_id', 'efi-open-finance:' . $end_to_end);
                    update_post_meta($order_id, '_wpie_efi_of_settled_at', current_time('mysql', true));
                    wp_mail(get_option('admin_email'), __('Pagamento Efí Open Finance após expiração - WP Ingresso Eventos', 'wp-ingresso-evento'),
                        sprintf(__('O pedido %1$d foi aceito pela Efí Open Finance após a reserva expirar. Nenhum ingresso foi emitido; confira a liquidação e providencie reembolso ou solução manual.', 'wp-ingresso-evento'), $order_id));
                }
                return;
            }
            $this->mark_order_paid($order_id, 'efi-open-finance:' . $end_to_end);
            if (get_post_meta($order_id, '_wpie_order_status', true) === 'paid') {
                update_post_meta($order_id, '_wpie_efi_of_settled_at', current_time('mysql', true));
            }
            return;
        }
        if (in_array($status, ['rejeitado','cancelado','expirado','erro'], true) && $order_status === 'pending') {
            $this->fail_efi_of_order($order_id, $status);
            return;
        }
        $attempts = (int)get_post_meta($order_id, '_wpie_efi_of_poll_attempts', true) + 1;
        update_post_meta($order_id, '_wpie_efi_of_poll_attempts', $attempts);
        if ($attempts < 24) { wp_schedule_single_event(time() + min(60, 5 + $attempts * 3), 'wpie_efi_of_poll_order', [$order_id]); }
    }

    private function fail_efi_of_order(int $order_id, string $reason): void {
        global $wpdb;
        $claimed = $wpdb->update($wpdb->postmeta, ['meta_value'=>'failed'], ['post_id'=>$order_id,'meta_key'=>'_wpie_order_status','meta_value'=>'pending'], ['%s'], ['%d','%s','%s']);
        if ($claimed !== 1) { return; }
        $event_id = (int)get_post_meta($order_id, '_wpie_event_id', true);
        $items = (array)get_post_meta($order_id, '_wpie_items', true);
        $this->release_inventory($event_id, $items, $order_id);
        $discount_quantity = (int)get_post_meta($order_id, '_wpie_discount_quantity', true);
        $discount_key = (string)get_post_meta($order_id, '_wpie_discount_code_key', true);
        if ($discount_quantity > 0 && $discount_key !== '') { $this->release_discount_inventory($event_id, $discount_key, $discount_quantity); }
        update_post_meta($order_id, '_wpie_efi_of_failure_reason', sanitize_key($reason));
    }

    public function wepayments_webhook(WP_REST_Request $request) {
        $raw=(string)$request->get_body();
        $timestamp=(string)$request->get_header('x-webhook-wp-timestamp');
        $signature=(string)$request->get_header('x-webhook-wp-signature');
        $type=(string)$request->get_header('x-webhook-wp-type');
        if (!WPIE_WEPayments::verify_webhook($raw,$timestamp,$signature)) { return new WP_REST_Response(['ok'=>false],401); }
        if ($type==='payout-pix') {
            $payout_payload=json_decode($raw,true);
            if (!is_array($payout_payload)||empty($payout_payload['id'])||empty($payout_payload['invoice'])) return new WP_REST_Response(['ok'=>false],400);
            $payout_invoice=sanitize_text_field((string)$payout_payload['invoice']);
            if (!preg_match('/^WPIE-PAYOUT-(\\d+)$/',$payout_invoice,$payout_match)) return new WP_REST_Response(['ok'=>true,'ignored'=>true],200);
            $payout_order=absint($payout_match[1]);
            if (!$payout_order||get_post_type($payout_order)!=='wpie_order'||(string)get_post_meta($payout_order,'_wpie_wepayments_payout_invoice',true)!==$payout_invoice) return new WP_REST_Response(['ok'=>false],404);
            $payout=WPIE_WEPayments::get_payout(absint($payout_payload['id']));
            if (is_wp_error($payout)) return new WP_REST_Response(['ok'=>false],502);
            $payout_amount=(int)get_post_meta($payout_order,'_wpie_wepayments_payout_amount_cents',true);
            $payout_merchant=(int)get_post_meta($payout_order,'_wpie_wepayments_payout_merchant_id',true);
            if ((string)($payout['invoice']??$payout['external_id']??'')!==$payout_invoice||(int)($payout['amount']??0)!==$payout_amount||(int)($payout['merchant_id']??0)!==$payout_merchant||(int)($payout['status']['id']??0)!==3) {
                update_post_meta($payout_order,'_wpie_wepayments_payout_status',sanitize_text_field((string)($payout['status']['name']??'processing')));
                return new WP_REST_Response(['ok'=>true,'pending'=>true],200);
            }
            update_post_meta($payout_order,'_wpie_wepayments_payout_status','paid');
            update_post_meta($payout_order,'_wpie_wepayments_payout_paid_at',current_time('mysql',true));
            update_post_meta($payout_order,'_wpie_wepayments_payout_id',absint($payout['id']??$payout_payload['id']));
            return new WP_REST_Response(['ok'=>true],200);
        }
        if ($type!=='payin-pix') { return new WP_REST_Response(['ok'=>true,'ignored'=>true],200); }
        $payload=json_decode($raw,true);
        if (!is_array($payload)||empty($payload['id'])||empty($payload['invoice'])) { return new WP_REST_Response(['ok'=>false],400); }
        $invoice=sanitize_text_field((string)$payload['invoice']);
        if (!preg_match('/^WPIE-(\\d+)$/',$invoice,$match)) { return new WP_REST_Response(['ok'=>true,'ignored'=>true],200); }
        $order_id=absint($match[1]);
        if (!$order_id||get_post_type($order_id)!=='wpie_order'||get_post_meta($order_id,'_wpie_payment_provider',true)!=='wepayments') { return new WP_REST_Response(['ok'=>false],404); }
        $charge=WPIE_WEPayments::get_payin(absint($payload['id']));
        if (is_wp_error($charge)) { return new WP_REST_Response(['ok'=>false],502); }
        $expected=(int)get_post_meta($order_id,'_wpie_total_cents',true);
        $actual=(int)($charge['amount']??0);
        $paid=(int)($charge['paid_amount']??0);
        $status=(int)($charge['status']['id']??0);
        $expected_merchant=(int)get_post_meta($order_id,'_wpie_wepayments_merchant_id',true);
        $actual_merchant=(int)($charge['merchant']['id']??0);
        $currency=is_array($charge['currency']??null)?(string)($charge['currency']['code']??''):(string)($charge['currency']??'');
        if ((int)($charge['id']??0)!==absint($payload['id'])||(string)($charge['invoice']??'')!==$invoice||$actual!==$expected||$paid<$expected||$status!==4||$currency!=='BRL'||$expected_merchant<1||$actual_merchant!==$expected_merchant||(string)($charge['payment_method']??'')!=='pix') {
            return new WP_REST_Response(['ok'=>true,'pending'=>true],200);
        }
        $order_status=(string)get_post_meta($order_id,'_wpie_order_status',true);
        if ($order_status==='paid') { $this->ensure_tickets_issued($order_id); return new WP_REST_Response(['ok'=>true,'duplicate'=>true],200); }
        if ($order_status!=='pending') {
            update_post_meta($order_id,'_wpie_late_payment_id','wepayments:'.absint($charge['id']));
            update_post_meta($order_id,'_wpie_order_status','paid_after_expiry_review');
            update_post_meta($order_id,'_wpie_wepayments_status','credited_after_order_expiry');
            wp_mail(get_option('admin_email'),__('Pagamento WEpayments após expiração - WP Ingresso Eventos','wp-ingresso-evento'),
                sprintf(__('O pedido %1$d recebeu crédito WEpayments (%2$s) após a reserva expirar. Nenhum ingresso foi emitido; verifique o pagamento e providencie reembolso ou solução manual.','wp-ingresso-evento'),$order_id,absint($charge['id'])));
            return new WP_REST_Response(['ok'=>true,'review_required'=>true],200);
        }
        update_post_meta($order_id,'_wpie_wepayments_charge_id',absint($charge['id']));
        update_post_meta($order_id,'_wpie_wepayments_credited_at',current_time('mysql',true));
        $this->mark_order_paid($order_id,(string)$charge['id']);
        if (get_post_meta($order_id,'_wpie_order_status',true)!=='paid') { return new WP_REST_Response(['ok'=>false,'pending'=>true],409); }
        return new WP_REST_Response(['ok'=>true],200);
    }

    public function trio_webhook(WP_REST_Request $request) {
        $raw=(string)$request->get_body(); $key=WPIE_Trio::webhook_key(); $secret=WPIE_Trio::webhook_secret();
        $signature=strtoupper((string)$request->get_header('x-webhook-signature')); $provided=(string)$request->get_header('x-webhook-secret');
        if(!$key||!$secret||!hash_equals($secret,$provided))return new WP_Error('wpie_trio_webhook_auth','Autenticação do webhook Trio inválida.',['status'=>401]);
        if(!$signature||!hash_equals(strtoupper(hash_hmac('sha256',$raw,$key)),$signature))return new WP_Error('wpie_trio_webhook_signature','Assinatura HMAC Trio inválida.',['status'=>401]);
        $body=json_decode($raw,true); if(!is_array($body)||($body['category']??'')!=='in_document'||($body['type']??'')!=='settled')return rest_ensure_response(['received'=>true,'ignored'=>true]);
        $data=is_array($body['data']??null)?$body['data']:[]; $external=sanitize_text_field((string)($data['external_id']??''));
        if(!$external)return new WP_Error('wpie_trio_missing_external','Webhook Trio sem external_id.',['status'=>400]);
        $orders=get_posts(['post_type'=>self::ORDER_TYPE,'post_status'=>'publish','numberposts'=>1,'fields'=>'ids','meta_key'=>'_wpie_trio_external_id','meta_value'=>$external]);
        if(!$orders)return rest_ensure_response(['received'=>true,'unmatched'=>true]); $order=(int)$orders[0];
        if(get_post_meta($order,'_wpie_payment_provider',true)!=='trio')return new WP_Error('wpie_trio_provider_mismatch','Pedido não pertence à Trio.',['status'=>409]);
        $qr=(string)get_post_meta($order,'_wpie_trio_qrcode_id',true); $reference=(string)($data['reference_id']??$data['ref_id']??($data['reference']['id']??''));
        $account=(string)get_post_meta($order,'_wpie_trio_bank_account_id',true); $actual=(int)($data['amount']['amount']??0); $expected=(int)get_post_meta($order,'_wpie_total_cents',true);
        if(!$qr||$reference!==$qr||(string)($data['bank_account_id']??'')!==$account||$actual!==$expected||($data['amount']['currency']??'BRL')!=='BRL'||($data['document_type']??'pix')!=='pix') {
            update_post_meta($order,'_wpie_trio_reconciliation_error','reference_account_amount_currency_or_type_mismatch');
            return new WP_Error('wpie_trio_reconciliation_failed','Recebimento Trio não corresponde ao QR Code, conta, moeda ou valor do pedido.',['status'=>409]);
        }
        update_post_meta($order,'_wpie_trio_webhook_payload',wp_json_encode($data));
        if(!wp_next_scheduled('wpie_trio_process_webhook',[$order]))wp_schedule_single_event(time()+1,'wpie_trio_process_webhook',[$order]);
        return rest_ensure_response(['received'=>true,'queued'=>true]);
    }

    public function process_trio_webhook(int $order_id): void {
        $order_id=absint($order_id); if(!$order_id||get_post_meta($order_id,'_wpie_payment_provider',true)!=='trio')return;
        $data=json_decode((string)get_post_meta($order_id,'_wpie_trio_webhook_payload',true),true); if(!is_array($data))return;
        $state=(string)get_post_meta($order_id,'_wpie_order_status',true);
        if($state==='paid'){$this->ensure_tickets_issued($order_id);return;}
        if($state!=='pending'){
            update_post_meta($order_id,'_wpie_late_payment_id','trio:'.sanitize_text_field((string)($data['id']??'')));
            update_post_meta($order_id,'_wpie_order_status','paid_after_expiry_review');
            wp_mail(get_option('admin_email'),__('Pagamento Trio após expiração - WP Ingresso Eventos','wp-ingresso-evento'),sprintf(__('O pedido %d recebeu Pix liquidado após expiração. Nenhum ingresso foi emitido; verifique e providencie reembolso ou solução manual.','wp-ingresso-evento'),$order_id));
            return;
        }
        $document=sanitize_text_field((string)($data['id']??'')); if(!$document)return;
        $this->mark_order_paid($order_id,'trio:'.$document);
        if(get_post_meta($order_id,'_wpie_order_status',true)==='paid')update_post_meta($order_id,'_wpie_trio_document_id',$document);
    }

    public function openpix_webhook(WP_REST_Request $request) {
        $body = $request->get_json_params();
        $charge = is_array($body['charge'] ?? null) ? $body['charge'] : [];
        $correlation = sanitize_text_field((string)($charge['correlationID'] ?? ''));
        if (($body['event'] ?? '') !== 'OPENPIX:CHARGE_COMPLETED' || $correlation === '') {
            return new WP_Error('wpie_openpix_invalid_webhook', 'Notificação OpenPix inválida ou sem correlationID.', ['status'=>400]);
        }
        $orders = get_posts(['post_type'=>self::ORDER_TYPE,'post_status'=>'publish','numberposts'=>1,'fields'=>'ids','meta_key'=>'_wpie_openpix_correlation_id','meta_value'=>$correlation]);
        if (!$orders) { return new WP_Error('wpie_openpix_order_missing', 'Pedido OpenPix não encontrado.', ['status'=>404]); }
        $order_id = (int)$orders[0];
        if (!WPIE_OpenPix::verify_webhook($request, $order_id)) {
            return new WP_Error('wpie_openpix_webhook_auth', 'Autorização do webhook OpenPix inválida.', ['status'=>401]);
        }
        if (get_post_meta($order_id, '_wpie_order_status', true) === 'paid') {
            $this->ensure_tickets_issued($order_id);
            return rest_ensure_response(['received'=>true,'duplicate'=>true]);
        }
        if (!WPIE_OpenPix::verify_payment($order_id)) {
            return new WP_Error('wpie_openpix_payment_unconfirmed', 'A API OpenPix ainda não confirma o pagamento ou o valor não corresponde ao pedido.', ['status'=>409]);
        }
        $status = (string)get_post_meta($order_id, '_wpie_order_status', true);
        if ($status !== 'pending') {
            update_post_meta($order_id, '_wpie_late_payment_id', 'openpix:' . $correlation);
            update_post_meta($order_id, '_wpie_order_status', 'paid_after_expiry_review');
            wp_mail(get_option('admin_email'), __('Pagamento OpenPix após expiração - WP Ingresso Eventos', 'wp-ingresso-evento'),
                sprintf(__('O pedido %1$d recebeu Pix liquidado após a expiração. Nenhum ingresso foi emitido; verifique o pagamento e providencie reembolso ou solução manual.', 'wp-ingresso-evento'), $order_id));
            return rest_ensure_response(['received'=>true,'late_payment'=>true]);
        }
        $this->mark_order_paid($order_id, 'openpix:' . $correlation);
        return rest_ensure_response(['received'=>true,'paid'=>get_post_meta($order_id, '_wpie_order_status', true)==='paid']);
    }

    public function picpay_webhook(WP_REST_Request $request) {
        $body = $request->get_json_params();
        $reference = sanitize_text_field((string)($body['referenceId'] ?? ''));
        if (!$reference) { return new WP_Error('wpie_picpay_callback_invalid','Callback PicPay sem referenceId.',['status'=>400]); }
        $orders = get_posts(['post_type'=>self::ORDER_TYPE,'post_status'=>'publish','numberposts'=>1,'fields'=>'ids','meta_key'=>'_wpie_picpay_reference','meta_value'=>$reference]);
        if (!$orders) { return new WP_Error('wpie_picpay_order_missing','Pedido PicPay não encontrado.',['status'=>404]); }
        $order_id = (int)$orders[0];
        $user_id = absint(get_post_meta($order_id,'_wpie_picpay_user_id',true));
        $profiles = get_user_meta($user_id,'_wpie_receiver_profiles',true);
        $profile = is_array($profiles) ? ($profiles['picpay'] ?? []) : [];
        $seller_token = WPIE_Celcoin_ITP::decrypt((string)($profile['picpay_seller_token'] ?? ''));
        $provided = (string)$request->get_header('x-seller-token');
        if (!$seller_token || !$provided || !hash_equals($seller_token,$provided)) {
            return new WP_Error('wpie_picpay_invalid_callback_token','Token de callback PicPay inválido.',['status'=>401]);
        }
        $status = WPIE_Extra_Gateways::picpay_status($order_id);
        if (is_wp_error($status)) { return new WP_Error('wpie_picpay_status_failed','Não foi possível consultar o status diretamente no PicPay.',['status'=>502]); }
        if ((string)($status['referenceId'] ?? '') !== $reference) { return new WP_Error('wpie_picpay_reference_mismatch','Referência retornada pelo PicPay não corresponde ao pedido.',['status'=>409]); }
        if (($status['status'] ?? '') !== 'paid') { update_post_meta($order_id,'_wpie_picpay_last_status',sanitize_key((string)($status['status'] ?? 'unknown'))); return rest_ensure_response(['received'=>true,'paid'=>false]); }
        if ((int)round(((float)($status['summary']['paid'] ?? 0))*100) !== (int)get_post_meta($order_id,'_wpie_total_cents',true)) {
            return new WP_Error('wpie_picpay_amount_mismatch','O valor confirmado pelo PicPay não corresponde ao pedido.',['status'=>409]);
        }
        update_post_meta($order_id,'_wpie_picpay_authorization_id',sanitize_text_field((string)($body['authorizationId'] ?? $status['authorizationId'] ?? '')));
        $current_status = (string)get_post_meta($order_id,'_wpie_order_status',true);
        if ($current_status === 'paid') { return rest_ensure_response(['received'=>true,'duplicate'=>true]); }
        if ($current_status !== 'pending') {
            if (!in_array($current_status, ['expired','failed'], true)) { return new WP_Error('wpie_picpay_order_state','Pedido PicPay não está em estado pagável.',['status'=>409]); }
            update_post_meta($order_id,'_wpie_late_payment_id','picpay:'.$reference);
            update_post_meta($order_id,'_wpie_order_status','paid_after_expiry_review');
            return new WP_Error('wpie_picpay_late_payment','Pagamento recebido após expiração; encaminhado para revisão.',['status'=>409]);
        }
        $this->mark_order_paid($order_id,'picpay:'.$reference);
        return rest_ensure_response(['received'=>true,'paid'=>get_post_meta($order_id,'_wpie_order_status',true)==='paid']);
    }

    public function infinitepay_webhook(WP_REST_Request $request) {
        $body = $request->get_json_params();
        if (!is_array($body)) { return new WP_Error('wpie_infinitepay_payload','Webhook InfinitePay inválido.',['status'=>400]); }
        $event_type = sanitize_key((string)($body['event'] ?? $body['type'] ?? ''));
        if (in_array($event_type, ['created','canceled','refunded','payment_failed'], true) || empty($body['transaction_nsu']) || empty($body['invoice_slug']) && empty($body['slug'])) {
            return rest_ensure_response(['received'=>true,'ignored'=>true]);
        }
        $order_nsu = sanitize_text_field((string)($body['order_nsu'] ?? ''));
        if (!preg_match('/^WPIE-(\\d+)$/',$order_nsu,$match)) { return new WP_Error('wpie_infinitepay_order','Referência InfinitePay inválida.',['status'=>400]); }
        $order_id = absint($match[1]);
        if (get_post_meta($order_id,'_wpie_payment_provider',true)!=='infinitepay') { return new WP_Error('wpie_infinitepay_provider','Pedido não pertence à InfinitePay.',['status'=>404]); }
        $verified = WPIE_Extra_Gateways::verify_infinitepay($order_id,$body);
        if (is_wp_error($verified)) { return new WP_Error('wpie_infinitepay_unverified','A notificação não foi confirmada pela API payment_check da InfinitePay.',['status'=>409]); }
        $current_status = (string)get_post_meta($order_id,'_wpie_order_status',true);
        if ($current_status === 'paid') { return rest_ensure_response(['received'=>true,'duplicate'=>true]); }
        if ($current_status !== 'pending') {
            if (!in_array($current_status, ['expired','failed'], true)) { return new WP_Error('wpie_infinitepay_order_state','Pedido InfinitePay não está em estado pagável.',['status'=>409]); }
            update_post_meta($order_id,'_wpie_late_payment_id','infinitepay:'.sanitize_text_field((string)$body['transaction_nsu']));
            update_post_meta($order_id,'_wpie_order_status','paid_after_expiry_review');
            return rest_ensure_response(['received'=>true,'review_required'=>true]);
        }
        $this->mark_order_paid($order_id,'infinitepay:'.sanitize_text_field((string)$body['transaction_nsu']));
        return rest_ensure_response(['received'=>true,'paid'=>get_post_meta($order_id,'_wpie_order_status',true)==='paid']);
    }

    public function stone_webhook(WP_REST_Request $request) {
        $body = $request->get_json_params();
        $stone_id = sanitize_text_field((string)($body['data']['id'] ?? $body['id'] ?? $body['order']['id'] ?? ''));
        if (!$stone_id) { return new WP_Error('wpie_stone_webhook_invalid','Webhook Stone sem ID de pedido.',['status'=>400]); }
        $orders = get_posts(['post_type'=>self::ORDER_TYPE,'post_status'=>'publish','numberposts'=>1,'fields'=>'ids','meta_key'=>'_wpie_stone_order_id','meta_value'=>$stone_id]);
        if (!$orders) { $orders = get_posts(['post_type'=>self::ORDER_TYPE,'post_status'=>'publish','numberposts'=>1,'fields'=>'ids','meta_key'=>'_wpie_stone_charge_id','meta_value'=>$stone_id]); }
        if (!$orders) { return new WP_Error('wpie_stone_order_missing','Pedido Stone não encontrado.',['status'=>404]); }
        $order_id = (int)$orders[0];
        wp_schedule_single_event(time()+1,'wpie_stone_poll_order',[$order_id]);
        return rest_ensure_response(['received'=>true,'queued'=>true]);
    }

    public function poll_stone_order($order_id): void {
        $order_id = absint($order_id);
        if (!$order_id || get_post_meta($order_id,'_wpie_payment_provider',true)!=='stone') { return; }
        $initial_status = (string)get_post_meta($order_id,'_wpie_order_status',true);
        if (!in_array($initial_status, ['pending','expired'], true)) { return; }
        $detail = WPIE_Extra_Gateways::stone_status($order_id);
        if (is_wp_error($detail)) {
            $attempts=(int)get_post_meta($order_id,'_wpie_stone_poll_attempts',true)+1;
            update_post_meta($order_id,'_wpie_stone_poll_attempts',$attempts);
            if ($attempts<100 && (int)get_post_meta($order_id,'_wpie_expires_at',true)>time()) { wp_schedule_single_event(time()+15,'wpie_stone_poll_order',[$order_id]); }
            return;
        }
        $expected = (int)get_post_meta($order_id,'_wpie_total_cents',true);
        $code = (string)($detail['code'] ?? '');
        $status = strtolower((string)($detail['status'] ?? ''));
        $charges = is_array($detail['charges'] ?? null) ? $detail['charges'] : [];
        $paid_cents = 0; $paid = $status === 'paid';
        foreach ($charges as $charge) {
            if (!is_array($charge)) { continue; }
            $charge_status = strtolower((string)($charge['status'] ?? ''));
            if ($charge_status === 'paid') { $paid = true; }
            $paid_cents += absint($charge['amount'] ?? 0);
        }
        if ($code !== (string)get_post_meta($order_id,'_wpie_stone_order_code',true)) {
            update_post_meta($order_id,'_wpie_stone_reconciliation_error','order_code_mismatch');
            return;
        }
        if ($paid) {
            if ($paid_cents !== $expected) {
                update_post_meta($order_id,'_wpie_stone_reconciliation_error','amount_mismatch');
                return;
            }
            if ($initial_status === 'expired' || (int)get_post_meta($order_id,'_wpie_expires_at',true)<time()) {
                update_post_meta($order_id,'_wpie_order_status','paid_after_expiry_review');
                update_post_meta($order_id,'_wpie_late_payment_id','stone:'.$stone_id);
                return;
            }
            $this->mark_order_paid($order_id,'stone:'.$stone_id);
            return;
        }
        if ((int)get_post_meta($order_id,'_wpie_expires_at',true)>time()) {
            wp_schedule_single_event(time()+15,'wpie_stone_poll_order',[$order_id]);
        }
    }

    public function celcoin_itp_callback(WP_REST_Request $request) {
        $state = sanitize_text_field((string)$request->get_param('state'));
        $correlation = $state ? get_transient('wpie_celcoin_state_' . hash('sha256', $state)) : false;
        $result = WPIE_Celcoin_ITP::process_callback($request);
        if (is_wp_error($result)) { return $result; }
        $order_id = is_array($correlation) ? absint($correlation['order_id'] ?? 0) : 0;
        $event_id = $order_id ? (int)get_post_meta($order_id, '_wpie_event_id', true) : 0;
        wp_safe_redirect(add_query_arg('wpie_open_finance', 'processing', $event_id ? get_permalink($event_id) : home_url('/')));
        exit;
    }

    public function celcoin_itp_webhook(WP_REST_Request $request) {
        if (!WPIE_Celcoin_ITP::valid_webhook($request)) { return new WP_Error('wpie_celcoin_invalid_signature', 'Assinatura do webhook Celcoin inválida.', ['status'=>401]); }
        $event_key = sanitize_text_field((string)$request->get_header('x-celcoin-event-id'));
        $dedupe = $event_key ? 'wpie_celcoin_event_' . hash('sha256', $event_key) : '';
        if ($dedupe && get_transient($dedupe)) { return rest_ensure_response(['received'=>true,'duplicate'=>true]); }
        $body = $request->get_json_params();
        $data = is_array($body['data'] ?? null) ? $body['data'] : [];
        $itp_id = sanitize_text_field((string)($data['paymentInitiationId'] ?? ''));
        if (!$itp_id) { return new WP_Error('wpie_celcoin_webhook_invalid', 'Webhook sem paymentInitiationId.', ['status'=>400]); }
        $orders = get_posts(['post_type'=>self::ORDER_TYPE,'post_status'=>'publish','numberposts'=>1,'fields'=>'ids','meta_key'=>'_wpie_celcoin_itp_id','meta_value'=>$itp_id]);
        if (!$orders) { return new WP_Error('wpie_celcoin_order_missing', 'Pedido da notificação não encontrado.', ['status'=>404]); }
        if ($dedupe) { set_transient($dedupe, 1, DAY_IN_SECONDS); }
        wp_schedule_single_event(time() + 1, 'wpie_celcoin_poll_order', [(int)$orders[0]]);
        return rest_ensure_response(['received'=>true,'queued'=>true]);
    }

    public function poll_celcoin_order($order_id): void {
        $order_id = absint($order_id);
        if (!$order_id || get_post_meta($order_id, '_wpie_payment_provider', true) !== 'celcoin_itp') { return; }
        $order_status = (string)get_post_meta($order_id, '_wpie_order_status', true);
        if (!in_array($order_status, ['pending','expired'], true)) { return; }
        $itp_id = (string)get_post_meta($order_id, '_wpie_celcoin_itp_id', true);
        if (!$itp_id) { return; }
        $detail = WPIE_Celcoin_ITP::get_payment($itp_id);
        if (is_wp_error($detail)) {
            $attempts=(int)get_post_meta($order_id,'_wpie_celcoin_poll_attempts',true)+1;
            update_post_meta($order_id,'_wpie_celcoin_poll_attempts',$attempts);
            if ($attempts<12) { wp_schedule_single_event(time()+5,'wpie_celcoin_poll_order',[$order_id]); }
            return;
        }
        $order_status = (string)get_post_meta($order_id, '_wpie_order_status', true);
        if (!in_array($order_status, ['pending','expired'], true)) { return; }
        if ((string)($detail['id'] ?? '') !== $itp_id) { update_post_meta($order_id,'_wpie_celcoin_reconciliation_error','payment_initiation_id_mismatch'); return; }
        $creditor = is_array($detail['creditor'] ?? null) ? $detail['creditor'] : [];
        $creditor_document = preg_replace('/\\D+/', '', (string)($creditor['cpfCnpj'] ?? ''));
        $expected_creditor_hash = (string)get_post_meta($order_id, '_wpie_celcoin_creditor_document_hash', true);
        if (!$creditor_document || !$expected_creditor_hash || !hash_equals($expected_creditor_hash, hash('sha256', $creditor_document))) { update_post_meta($order_id,'_wpie_celcoin_reconciliation_error','creditor_mismatch'); return; }
        $payment = is_array($detail['payment'] ?? null) ? $detail['payment'] : [];
        $status = strtoupper((string)($payment['status'] ?? ''));
        $expected = (int)get_post_meta($order_id, '_wpie_total_cents', true);
        $actual = (int)round(((float)($payment['amount'] ?? 0))*100);
        if ($status === 'ACSC') {
            if ($actual !== $expected || (string)($payment['currency'] ?? 'BRL') !== 'BRL') { update_post_meta($order_id,'_wpie_celcoin_reconciliation_error','amount_or_currency_mismatch'); return; }
            $ref=sanitize_text_field((string)($payment['endToEndId'] ?? $payment['paymentId'] ?? $itp_id));
            if ($order_status === 'expired') {
                global $wpdb;
                $late_claimed = $wpdb->update($wpdb->postmeta, ['meta_value'=>'paid_after_expiry_review'], ['post_id'=>$order_id,'meta_key'=>'_wpie_order_status','meta_value'=>'expired'], ['%s'], ['%d','%s','%s']);
                if ($late_claimed === 1) {
                    update_post_meta($order_id, '_wpie_late_payment_id', 'celcoin:' . $ref);
                    update_post_meta($order_id, '_wpie_celcoin_payment_status', 'ACSC');
                    update_post_meta($order_id, '_wpie_celcoin_settled_at', current_time('mysql',true));
                    wp_mail(get_option('admin_email'), __('Pagamento Open Finance após expiração - WP Ingresso Eventos', 'wp-ingresso-evento'), sprintf(__('O pedido %1$d recebeu liquidação Celcoin (%2$s) depois de a reserva expirar. Nenhum ingresso foi emitido; verifique a transação e providencie reembolso ou solução manual.', 'wp-ingresso-evento'), $order_id, $ref));
                }
                return;
            }
            $this->mark_order_paid($order_id,'celcoin:'.$ref);
            if (get_post_meta($order_id,'_wpie_order_status',true)==='paid') {
                update_post_meta($order_id,'_wpie_celcoin_payment_status','ACSC');
                update_post_meta($order_id,'_wpie_celcoin_settled_at',current_time('mysql',true));
            }
            return;
        }
        if ($status === 'RJCT') { $this->fail_celcoin_order($order_id,(string)($payment['rejectionReason'] ?? 'RJCT')); return; }
        $attempts=(int)get_post_meta($order_id,'_wpie_celcoin_poll_attempts',true)+1;
        update_post_meta($order_id,'_wpie_celcoin_poll_attempts',$attempts);
        update_post_meta($order_id,'_wpie_celcoin_payment_status',$status ?: 'UNKNOWN');
        if ($attempts<12) { wp_schedule_single_event(time()+5,'wpie_celcoin_poll_order',[$order_id]); }
    }

    private function fail_celcoin_order(int $order_id, string $reason): void {
        global $wpdb;
        $claimed=$wpdb->update($wpdb->postmeta,['meta_value'=>'failed'],['post_id'=>$order_id,'meta_key'=>'_wpie_order_status','meta_value'=>'pending'],['%s'],['%d','%s','%s']);
        if ($claimed!==1) { return; }
        $event_id=(int)get_post_meta($order_id,'_wpie_event_id',true);
        $items=(array)get_post_meta($order_id,'_wpie_items',true);
        $this->release_inventory($event_id,$items,$order_id);
        $discount_quantity=(int)get_post_meta($order_id,'_wpie_discount_quantity',true);
        $discount_key=(string)get_post_meta($order_id,'_wpie_discount_code_key',true);
        if ($discount_quantity>0 && $discount_key!=='') { $this->release_discount_inventory($event_id,$discount_key,$discount_quantity); }
        update_post_meta($order_id,'_wpie_celcoin_rejection_reason',sanitize_text_field($reason));
    }
    public function check_in(WP_REST_Request $request) {
        global $wpdb;
        $serial=sanitize_text_field($request->get_param('serial')); $key=sanitize_text_field($request->get_param('key'));
        $ids=get_posts(['post_type'=>'wpie_ticket','post_status'=>'publish','posts_per_page'=>1,'fields'=>'ids','meta_key'=>'_wpie_serial','meta_value'=>$serial]);
        if (!$ids) { return new WP_Error('wpie_ticket_not_found','Ingresso não encontrado.',['status'=>404]); }
        $id=(int)$ids[0]; $hash=(string)get_post_meta($id,'_wpie_token_hash',true);
        if (!$hash || !hash_equals($hash,hash('sha256',$key))) { return new WP_Error('wpie_invalid_ticket','QR Code inválido.',['status'=>403]); }
        $updated=$wpdb->update($wpdb->postmeta,['meta_value'=>'used'],['post_id'=>$id,'meta_key'=>'_wpie_ticket_status','meta_value'=>'valid'],['%s'],['%d','%s','%s']);
        if ($updated!==1) { return new WP_Error('wpie_ticket_used','Ingresso já utilizado ou cancelado.',['status'=>409]); }
        update_post_meta($id,'_wpie_checkin_at',current_time('mysql',true));
        update_post_meta($id,'_wpie_checkin_by',get_current_user_id());
        return rest_ensure_response(['valid'=>true,'serial'=>$serial,'event'=>get_the_title((int)get_post_meta($id,'_wpie_event_id',true)),'sector'=>get_post_meta($id,'_wpie_sector',true)]);
    }

    public function render_scanner(): string {
        if (!is_user_logged_in() || !(current_user_can('manage_options') || current_user_can('edit_others_posts'))) { return '<p>'.esc_html__('Acesso restrito à equipe de check-in.','wp-ingresso-evento').'</p>'; }
        wp_enqueue_script('wpie-commerce');
        wp_localize_script('wpie-commerce','WPIECheckin',['endpoint'=>rest_url('wpie/v1/check-in'),'nonce'=>wp_create_nonce('wp_rest')]);
        return '<section class="wpie-scanner"><h2>'.esc_html__('Leitor de ingressos','wp-ingresso-evento').'</h2><button type="button" id="wpie-start-scan">'.esc_html__('Abrir câmera','wp-ingresso-evento').'</button><video id="wpie-camera" playsinline></video><p id="wpie-scan-result" role="status"></p><label>'.esc_html__('Ou informe o conteúdo do QR Code','wp-ingresso-evento').'<input id="wpie-manual-qr" type="url"></label><button type="button" id="wpie-validate-manual">'.esc_html__('Validar ingresso','wp-ingresso-evento').'</button></section>';
    }

    public function account_page_url(): string {
        $pages = get_pages(['post_status' => 'publish', 'number' => 200]);
        foreach ($pages as $page) {
            if (has_shortcode((string)$page->post_content, 'wpie_area_usuario')) { return get_permalink($page); }
        }
        $page = get_page_by_path('minha-conta');
        return $page ? get_permalink($page) : home_url('/minha-conta/');
    }

    public function append_account_menu_items(string $items, $args): string {
        if (is_admin() || !is_user_logged_in()) { return $items; }
        $base = $this->account_page_url();
        $links = [
            'eventos' => __('Meus eventos', 'wp-ingresso-evento'),
            'ingressos' => __('Meus ingressos', 'wp-ingresso-evento'),
            'mesas' => __('Minhas mesas', 'wp-ingresso-evento'),
        ];
        foreach ($links as $tab => $label) {
            $url = add_query_arg('wpie_tab', $tab, $base);
            $items .= '<li class="menu-item menu-item-type-custom menu-item-object-custom wpie-account-menu-item wpie-account-menu-' . esc_attr($tab) . '"><a href="' . esc_url($url) . '">' . esc_html($label) . '</a></li>';
        }
        return $items;
    }

    public function render_account_area(): string {
        wp_enqueue_style('wpie-public');
        if (!is_user_logged_in()) { return '<p>'.esc_html__('Entre para acessar sua conta.','wp-ingresso-evento').' <a href="'.esc_url(wp_login_url(get_permalink())).'">'.esc_html__('Entrar','wp-ingresso-evento').'</a></p>'; }
        $user=wp_get_current_user(); $tab=sanitize_key($_GET['wpie_tab']??'dados');
        $tabs=['dados'=>__('Meus dados','wp-ingresso-evento'),'eventos'=>__('Meus eventos','wp-ingresso-evento'),'ingressos'=>__('Meus ingressos','wp-ingresso-evento'),'mesas'=>__('Minhas mesas','wp-ingresso-evento')];
        if (!isset($tabs[$tab])) {$tab='dados';}
        $base=remove_query_arg('wpie_tab'); ob_start();
        echo '<nav class="wpie-account-nav" aria-label="'.esc_attr__('Menu do usuário','wp-ingresso-evento').'">';
        foreach($tabs as $key=>$label) { echo '<a '.($tab===$key?'aria-current="page" ':'').'href="'.esc_url(add_query_arg('wpie_tab',$key,$base)).'">'.esc_html($label).'</a>'; }
        echo '</nav><section class="wpie-account-content">';
        if($tab==='dados') {
            echo '<h2>'.esc_html($tabs[$tab]).'</h2><p>'.esc_html($user->display_name).' — '.esc_html($user->user_email).'</p><p><a href="'.esc_url(get_edit_user_link($user->ID)).'">'.esc_html__('Editar perfil','wp-ingresso-evento').'</a></p>';
            $scope=get_user_meta($user->ID,'_wpie_payment_scope',true)?:'all_events';
            $auth_method=get_user_meta($user->ID,'_wpie_mp_auth_method',true)?:'oauth';
            $connected=(bool)(get_user_meta($user->ID,'_wpie_mp_access_token',true)||get_user_meta($user->ID,'_wpie_mp_api_token',true));
            if (isset($_GET['wpie_payment_saved'])) { echo '<p class="wpie-notice">'.esc_html__('Configurações de recebimento salvas.','wp-ingresso-evento').'</p>'; }
            echo '<h3>'.esc_html__('Recebimentos e sistemas de pagamento','wp-ingresso-evento').'</h3>';
            echo '<p>'.esc_html__('Os meios de recebimento disponíveis dependem do credenciamento global e das credenciais cadastradas em Recebimentos: Mercado Pago Marketplace, PicPay Empresas, InfinitePay e Stone Pix. O split automático está disponível somente no fluxo Mercado Pago Marketplace desta versão; os demais registram a taxa da plataforma para conciliação posterior.','wp-ingresso-evento').'</p>';
            echo '<form class="wpie-payment-settings" method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="wpie_save_payment_settings">';
            wp_nonce_field('wpie_payment_settings_'.$user->ID,'wpie_payment_nonce');
            echo '<p><label><strong>'.esc_html__('Onde usar esta configuração?','wp-ingresso-evento').'</strong><select name="payment_scope"><option value="all_events" '.selected($scope,'all_events',false).'>'.esc_html__('Usar em todos os meus eventos','wp-ingresso-evento').'</option><option value="per_event" '.selected($scope,'per_event',false).'>'.esc_html__('Configurar o recebimento separadamente em cada evento','wp-ingresso-evento').'</option></select></label></p>';
            echo '<p><label><strong>'.esc_html__('Forma de autenticação Mercado Pago','wp-ingresso-evento').'</strong><select name="mp_auth_method"><option value="oauth" '.selected($auth_method,'oauth',false).'>OAuth — conectar minha conta</option><option value="api_key" '.selected($auth_method,'api_key',false).'>Access Token / chave privada de API</option></select></label></p>';
            echo '<p><label>'.esc_html__('Access Token (opcional; deixe vazio para manter o atual)','wp-ingresso-evento').'<input type="password" name="mp_api_token" autocomplete="new-password" value="" placeholder="'.esc_attr($auth_method==='api_key'&&$connected?__('Credencial já cadastrada — não exibida','wp-ingresso-evento'):__('Cole o Access Token privado','wp-ingresso-evento')).'"></label></p>';
            echo '<p><label>'.esc_html__('ID da conta recebedora (opcional)','wp-ingresso-evento').'<input type="text" name="mp_seller_id" value="'.esc_attr((string)get_user_meta($user->ID,'_wpie_mp_user_id',true)).'"></label></p>';
            echo '<p><label><input type="checkbox" name="clear_mp_api_token" value="1"> '.esc_html__('Remover Access Token manual salvo','wp-ingresso-evento').'</label></p>';
            echo '<button class="wpie-button" type="submit">'.esc_html__('Salvar configuração de recebimento','wp-ingresso-evento').'</button></form>';
            $connect=admin_url('admin-post.php?action=wpie_mp_connect');
            echo '<p>'.($connected?esc_html__('Credencial Mercado Pago cadastrada.','wp-ingresso-evento'):esc_html__('Nenhuma credencial OAuth cadastrada.','wp-ingresso-evento')).'</p><a class="wpie-button" href="'.esc_url($connect).'">'.esc_html__('Conectar conta Mercado Pago via OAuth','wp-ingresso-evento').'</a>';
            echo '<p class="description">'.esc_html__('A chave privada é armazenada criptografada no servidor. Nunca informe Public Key, senha da conta ou código OAuth temporário neste campo. O ID identifica a conta, mas não substitui a credencial de acesso.','wp-ingresso-evento').'</p>';
        } elseif($tab==='eventos') {
            $events=get_posts(['post_type'=>'wpie_event','post_status'=>['publish','pending','draft'],'author'=>$user->ID,'numberposts'=>-1]);
            echo '<h2>'.esc_html($tabs[$tab]).'</h2>';
            if (isset($_GET['wpie_discount_saved'])) { echo '<p class="wpie-notice">'.esc_html__('Código de desconto salvo.','wp-ingresso-evento').'</p>'; }
            if (isset($_GET['wpie_payment_saved'])) { echo '<p class="wpie-notice">'.esc_html__('Configuração de pagamento do evento salva.','wp-ingresso-evento').'</p>'; }
            if (isset($_GET['wpie_table_cancelled'])) { echo '<p class="wpie-notice">'.esc_html__('Pedido cancelado e reservas de mesas liberadas.','wp-ingresso-evento').'</p>'; }
            $payment_scope=get_user_meta($user->ID,'_wpie_payment_scope',true)?:'all_events';
            foreach($events as $event) {
                $event_url=get_permalink($event);
                echo '<article class="wpie-organizer-event wpie-printable" data-wpie-printable><h3><a href="'.esc_url($event_url).'">'.esc_html($event->post_title).'</a></h3><p>'.esc_html(get_post_status_object($event->post_status)->label).'</p>';
                echo $this->render_share_print_actions($event->post_title,$event_url,'event');
                if ($payment_scope==='per_event') {
                    $provider=get_post_meta($event->ID,'_wpie_payment_provider',true)?:'inherit';
                    $event_token=get_post_meta($event->ID,'_wpie_mp_access_token',true);
                    echo '<details class="wpie-event-payment"><summary>'.esc_html__('Configurar recebimento deste evento','wp-ingresso-evento').'</summary>';
                    echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="wpie_save_event_payment"><input type="hidden" name="event_id" value="'.esc_attr($event->ID).'">';
                    wp_nonce_field('wpie_event_payment_'.$event->ID,'wpie_event_payment_nonce');
                    echo '<p><label>'.esc_html__('Sistema de pagamento','wp-ingresso-evento').'<select name="event_payment_provider"><option value="inherit" '.selected($provider,'inherit',false).'>'.esc_html__('Usar configuração geral da conta','wp-ingresso-evento').'</option><option value="mercadopago" '.selected($provider,'mercadopago',false).'>Mercado Pago</option></select></label></p>';
                    echo '<p><label>'.esc_html__('Access Token privado específico deste evento (opcional)','wp-ingresso-evento').'<input type="password" name="event_mp_api_token" autocomplete="new-password" value="" placeholder="'.esc_attr($event_token?__('Credencial já cadastrada — não exibida','wp-ingresso-evento'):__('Cole o Access Token','wp-ingresso-evento')).'"></label></p>';
                    echo '<p><label>'.esc_html__('ID da conta recebedora','wp-ingresso-evento').'<input type="text" name="event_mp_seller_id" value="'.esc_attr((string)get_post_meta($event->ID,'_wpie_mp_user_id',true)).'"></label></p>';
                    echo '<p><label><input type="checkbox" name="clear_event_mp_api_token" value="1"> '.esc_html__('Remover Access Token específico','wp-ingresso-evento').'</label></p>';
                    $oauth_url=wp_nonce_url(add_query_arg(['action'=>'wpie_mp_connect','event_id'=>$event->ID],admin_url('admin-post.php')),'wpie_event_mp_'.$event->ID);
                    echo '<p><a class="wpie-button" href="'.esc_url($oauth_url).'">'.esc_html__('Conectar conta deste evento via OAuth','wp-ingresso-evento').'</a></p>';
                    echo '<button class="wpie-button" type="submit">'.esc_html__('Salvar recebimento do evento','wp-ingresso-evento').'</button></form></details>';
                }
                $codes=get_post_meta($event->ID,self::DISCOUNT_META,true);
                if (is_array($codes) && $codes) {
                    echo '<ul class="wpie-discount-list">';
                    foreach ($codes as $code) {
                        $kind_label=($code['applies_to']??'both')==='ticket'?__('ingressos','wp-ingresso-evento'):(($code['applies_to']??'both')==='table'?__('mesas','wp-ingresso-evento'):__('ingressos e mesas','wp-ingresso-evento'));
                        $amount_label=($code['type']??'percent')==='percent'?number_format_i18n((float)$code['amount'],2).'%':'R$ '.number_format_i18n((float)$code['amount'],2);
                        echo '<li><strong>'.esc_html($code['code']).'</strong> — '.esc_html($amount_label).' — '.esc_html((int)$code['capacity']).' '.esc_html__('unidades com desconto','wp-ingresso-evento').' — '.esc_html($kind_label).'</li>';
                    }
                    echo '</ul>';
                }
                echo '<details class="wpie-discount-editor"><summary>'.esc_html__('Cadastrar código de desconto','wp-ingresso-evento').'</summary>';
                echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="wpie_save_discount"><input type="hidden" name="event_id" value="'.esc_attr($event->ID).'">';
                wp_nonce_field('wpie_discount_'.$event->ID,'wpie_discount_nonce');
                echo '<p><label>'.esc_html__('Código','wp-ingresso-evento').'<input name="discount_code" type="text" maxlength="64" required placeholder="EX: LANCAMENTO"></label></p>';
                echo '<p><label>'.esc_html__('Tipo de desconto','wp-ingresso-evento').'<select name="discount_type"><option value="percent">'.esc_html__('% percentual','wp-ingresso-evento').'</option><option value="fixed">'.esc_html__('Valor fixo por unidade (R$)','wp-ingresso-evento').'</option></select></label></p>';
                echo '<p><label>'.esc_html__('Desconto','wp-ingresso-evento').'<input name="discount_amount" type="number" min="0.01" step="0.01" required></label></p>';
                echo '<p><label>'.esc_html__('Quantidade de ingressos/mesas com desconto','wp-ingresso-evento').'<input name="discount_quantity" type="number" min="1" step="1" required></label></p>';
                echo '<p><label>'.esc_html__('Aplicar a','wp-ingresso-evento').'<select name="discount_applies_to"><option value="both">'.esc_html__('Ingressos e mesas','wp-ingresso-evento').'</option><option value="ticket">'.esc_html__('Somente ingressos','wp-ingresso-evento').'</option><option value="table">'.esc_html__('Somente mesas','wp-ingresso-evento').'</option></select></label></p>';
                echo '<button type="submit" class="wpie-button">'.esc_html__('Salvar código','wp-ingresso-evento').'</button></form></details>';
                echo $this->render_organizer_table_ledger((int)$event->ID);
                echo '</article>';
            }
            if(!$events) echo '<p>'.esc_html__('Você ainda não cadastrou eventos.','wp-ingresso-evento').'</p>';
        } elseif ($tab==='ingressos') {
            $tickets=get_posts(['post_type'=>'wpie_ticket','post_status'=>'publish','author'=>$user->ID,'numberposts'=>-1]);
            echo '<h2>'.esc_html($tabs[$tab]).'</h2>';
            foreach($tickets as $ticket) {
                $token=$this->decrypt((string)get_post_meta($ticket->ID,'_wpie_token_encrypted',true));
                $payload=$token ? add_query_arg(['ticket'=>get_post_meta($ticket->ID,'_wpie_serial',true),'key'=>$token],home_url('/')) : '';
                $qr=$payload ? $this->qr_data_uri($payload) : '';
                $serial=(string)get_post_meta($ticket->ID,'_wpie_serial',true);
                $event_id=(int)get_post_meta($ticket->ID,'_wpie_event_id',true);
                $event_title=get_the_title($event_id);
                echo '<article class="wpie-ticket wpie-printable" data-wpie-printable><strong>'.esc_html($serial).'</strong><p>'.esc_html($event_title).' — '.esc_html(get_post_meta($ticket->ID,'_wpie_sector',true)).'</p><p>'.esc_html(get_post_meta($ticket->ID,'_wpie_ticket_status',true)).'</p>';
                echo $this->render_share_print_actions($event_title.' — Ingresso '.$serial,get_permalink($event_id),'ticket');
                if($qr) echo '<img class="wpie-ticket-qr" alt="'.esc_attr__('QR Code do ingresso','wp-ingresso-evento').'" src="'.esc_attr($qr).'">';
                echo '</article>';
            }
            if(!$tickets) echo '<p>'.esc_html__('Você ainda não possui ingressos.','wp-ingresso-evento').'</p>';
        } else {
            global $wpdb;
            $reservation_table = $wpdb->prefix . 'wpie_table_reservations';
            $orders_table = $wpdb->posts;
            $reservations = $wpdb->get_results($wpdb->prepare(
                "SELECT r.event_id,r.table_number,r.status,r.expires_at,r.updated_at,r.order_id FROM {$reservation_table} r INNER JOIN {$orders_table} o ON o.ID=r.order_id WHERE o.post_type=%s AND o.post_author=%d AND r.status IN ('reserved','confirming','sold') ORDER BY r.updated_at DESC,r.event_id,r.table_number",
                self::ORDER_TYPE, $user->ID
            ));
            echo '<h2>'.esc_html($tabs[$tab]).'</h2>';
            if ($reservations) {
                echo '<div class="wpie-my-tables"><table class="wpie-ledger"><thead><tr><th>'.esc_html__('Evento','wp-ingresso-evento').'</th><th>'.esc_html__('Mesa','wp-ingresso-evento').'</th><th>'.esc_html__('Situação','wp-ingresso-evento').'</th><th>'.esc_html__('Pedido','wp-ingresso-evento').'</th><th>'.esc_html__('Prazo','wp-ingresso-evento').'</th></tr></thead><tbody>';
                foreach ($reservations as $reservation) {
                    $status_labels = ['reserved'=>__('Reservada','wp-ingresso-evento'),'confirming'=>__('Pagamento em confirmação','wp-ingresso-evento'),'sold'=>__('Confirmada','wp-ingresso-evento')];
                    $event_title = get_the_title((int)$reservation->event_id);
                    $event_link = get_permalink((int)$reservation->event_id);
                    $deadline = $reservation->status === 'reserved' && (int)$reservation->expires_at > 0 ? wp_date(get_option('date_format').' '.get_option('time_format'), (int)$reservation->expires_at) : '—';
                    echo '<tr><td><a href="'.esc_url($event_link).'">'.esc_html($event_title ?: __('Evento indisponível','wp-ingresso-evento')).'</a></td><td>'.esc_html((string)$reservation->table_number).'</td><td>'.esc_html($status_labels[$reservation->status] ?? $reservation->status).'</td><td>#'.esc_html((string)$reservation->order_id).'</td><td>'.esc_html($deadline).'</td></tr>';
                }
                echo '</tbody></table></div>';
            } else {
                echo '<p>'.esc_html__('Você ainda não possui mesas reservadas ou confirmadas.','wp-ingresso-evento').'</p>';
            }
        }
        echo '</section>';
        echo '<style>.wpie-organizer-table-ledger{margin:16px 0;padding:12px;border:1px solid #d1d5db;border-radius:8px}.wpie-organizer-table-ledger summary{cursor:pointer;font-weight:700}.wpie-ledger-scroll{max-width:100%;overflow-x:auto}.wpie-ledger{width:100%;border-collapse:collapse;margin-top:12px}.wpie-ledger th,.wpie-ledger td{padding:9px;border-bottom:1px solid #e5e7eb;text-align:left;vertical-align:top}.wpie-ledger form{margin:0}.wpie-table-qty{display:flex;flex-direction:column;align-items:flex-end;gap:2px}.wpie-table-qty output{font-size:1.1rem;font-weight:700}.wpie-table-qty small{font-size:.75rem;color:#64748b}@media print{body.wpie-print-mode *{visibility:hidden!important}body.wpie-print-mode .wpie-printable.wpie-print-active,body.wpie-print-mode .wpie-printable.wpie-print-active *{visibility:visible!important}body.wpie-print-mode .wpie-printable.wpie-print-active{position:absolute!important;left:0!important;top:0!important;width:100%!important;margin:0!important;padding:24px!important;box-sizing:border-box!important;background:#fff!important;color:#000!important;box-shadow:none!important}body.wpie-print-mode .wpie-action-tools{display:none!important}body.wpie-print-mode .wpie-ticket-qr{max-width:260px!important}}</style>';
        echo '<script>(function(){if(window.wpieSharePrintReady)return;window.wpieSharePrintReady=true;document.addEventListener("click",async function(e){var b=e.target.closest("[data-wpie-action]");if(!b)return;var card=b.closest("[data-wpie-printable]");var action=b.getAttribute("data-wpie-action");if(action==="share"){var data={title:b.getAttribute("data-title")||document.title,text:b.getAttribute("data-text")||"",url:b.getAttribute("data-url")||location.href};try{if(navigator.share){await navigator.share(data);}else if(navigator.clipboard&&navigator.clipboard.writeText){await navigator.clipboard.writeText(data.text+" "+data.url);b.setAttribute("aria-label","Link copiado");b.title="Link copiado";}else{window.prompt("Copie o link",data.url);}}catch(err){if(err&&err.name!=="AbortError")window.prompt("Copie o link",data.url);}return;}if(!card)return;document.querySelectorAll(".wpie-print-active").forEach(function(x){x.classList.remove("wpie-print-active")});card.classList.add("wpie-print-active");document.body.classList.add("wpie-print-mode");if(action==="pdf")card.setAttribute("data-pdf-export","1");window.print();setTimeout(function(){card.classList.remove("wpie-print-active");card.removeAttribute("data-pdf-export");document.body.classList.remove("wpie-print-mode")},500);});window.addEventListener("afterprint",function(){document.querySelectorAll(".wpie-print-active").forEach(function(x){x.classList.remove("wpie-print-active");x.removeAttribute("data-pdf-export")});document.body.classList.remove("wpie-print-mode")});})();</script>';
        return (string)ob_get_clean();
    }

    private function render_share_print_actions(string $title,string $url,string $kind): string {
        $share_text=$kind==='ticket'?__('Ingresso digital. Não compartilhe o QR Code ou o código de validação.','wp-ingresso-evento'):$title;
        $html='<div class="wpie-action-tools" role="group" aria-label="'.esc_attr__('Ações','wp-ingresso-evento').'">';
        $html.='<button type="button" class="wpie-icon-action" data-wpie-action="share" data-title="'.esc_attr($title).'" data-text="'.esc_attr($share_text).'" data-url="'.esc_url($url).'" aria-label="'.esc_attr__('Compartilhar','wp-ingresso-evento').'" title="'.esc_attr__('Compartilhar','wp-ingresso-evento').'"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 16V3m0 0L7 8m5-5 5 5M5 13v7h14v-7"/></svg></button>';
        $html.='<button type="button" class="wpie-icon-action" data-wpie-action="print" aria-label="'.esc_attr__('Imprimir','wp-ingresso-evento').'" title="'.esc_attr__('Imprimir','wp-ingresso-evento').'"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M7 8V3h10v5M7 17H5a2 2 0 0 1-2-2v-4a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2v4a2 2 0 0 1-2 2h-2M7 14h10v7H7z"/></svg></button>';
        $html.='<button type="button" class="wpie-icon-action" data-wpie-action="pdf" aria-label="'.esc_attr__('Salvar em PDF','wp-ingresso-evento').'" title="'.esc_attr__('Salvar em PDF','wp-ingresso-evento').'"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 2h9l5 5v15H6zM14 2v6h6M8 17h2a1.5 1.5 0 0 0 0-3H8v6m5 0v-6h1a3 3 0 0 1 0 6h-1m5-6h3m-3 3h2"/></svg></button></div>';
        return $html;
    }

    private function qr_data_uri(string $payload): string {
        $autoload=WPIE_PATH.'vendor/autoload.php';
        if (!file_exists($autoload)) { return ''; }
        require_once $autoload;
        if (!class_exists('Endroid\\QrCode\\QrCode') || !class_exists('Endroid\\QrCode\\Writer\\SvgWriter')) { return ''; }
        try {
            $qr=new Endroid\QrCode\QrCode($payload);
            $writer=new Endroid\QrCode\Writer\SvgWriter();
            $result=$writer->write($qr);
            return 'data:image/svg+xml;base64,'.base64_encode($result->getString());
        } catch (Throwable $e) { return ''; }
    }

    public function profile_fields(WP_User $user): void {
        if(!current_user_can('edit_user',$user->ID)) return; ?>
        <h2><?php esc_html_e('Dados do participante','wp-ingresso-evento'); ?></h2>
        <table class="form-table"><tr><th><label for="wpie_phone"><?php esc_html_e('Telefone','wp-ingresso-evento'); ?></label></th><td><input type="tel" name="wpie_phone" id="wpie_phone" value="<?php echo esc_attr(get_user_meta($user->ID,'wpie_phone',true)); ?>" class="regular-text"></td></tr></table>
        <?php
    }
    public function save_profile_fields(int $user_id): void {
        if(current_user_can('edit_user',$user_id) && isset($_POST['wpie_phone'])) update_user_meta($user_id,'wpie_phone',sanitize_text_field(wp_unslash($_POST['wpie_phone'])));
    }
}
