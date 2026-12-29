<?php
if (!defined('ABSPATH')) { exit; }

final class WPIE_Plugin {
    private static ?self $instance = null;
    public static function instance(): self {
        if (self::$instance === null) { self::$instance = new self(); }
        return self::$instance;
    }
    private function __construct() {
        $autoload = WPIE_PATH . 'vendor/autoload.php';
        if (is_readable($autoload)) { require_once $autoload; }
        require_once WPIE_PATH . 'includes/class-wpie-celcoin-itp.php';
        require_once WPIE_PATH . 'includes/class-wpie-efi-open-finance.php';
        require_once WPIE_PATH . 'includes/class-wpie-trio.php';
        require_once WPIE_PATH . 'includes/class-wpie-wepayments.php';
        require_once WPIE_PATH . 'includes/class-wpie-efi-pix.php';
        require_once WPIE_PATH . 'includes/class-wpie-openpix.php';
        require_once WPIE_PATH . 'includes/class-wpie-extra-gateways.php';
        require_once WPIE_PATH . 'includes/class-wpie-commerce.php';
        require_once WPIE_PATH . 'includes/class-wpie-gateway-admin.php';
        require_once WPIE_PATH . 'includes/class-wpie-editor-integrations.php';
        new WPIE_Commerce();
        new WPIE_Gateway_Admin();
        new WPIE_Editor_Integrations();
        add_action('init', [$this, 'register_post_types']);
        add_action('init', [$this, 'register_shortcodes']);
        add_action('admin_menu', [$this, 'admin_menu']);
        add_action('admin_init', [$this, 'register_settings']);
        add_action('admin_notices', [$this, 'show_layout_lock_notice']);
        add_action('add_meta_boxes', [$this, 'add_submission_meta_box']);
        add_action('save_post_wpie_event', [$this, 'save_event_layout']);
        add_action('save_post_wpie_event', [$this, 'save_event_admin_fields'], 20, 2);
        add_filter('use_block_editor_for_post_type', [$this, 'disable_event_block_editor'], 10, 2);
        add_action('wp_enqueue_scripts', [$this, 'register_assets']);
        add_action('admin_post_wpie_submit_event', [$this, 'handle_event_submission']);
        add_action('admin_post_nopriv_wpie_submit_event', [$this, 'handle_event_submission']);
        add_action('wp_ajax_wpie_venue_search', [$this, 'ajax_venue_search']);
        add_action('wp_ajax_nopriv_wpie_venue_search', [$this, 'ajax_venue_search']);
        add_action('wp_ajax_wpie_venue_save', [$this, 'ajax_venue_save']);
        add_action('wp_ajax_nopriv_wpie_venue_save', [$this, 'ajax_venue_save']);
        add_action('add_meta_boxes_wpie_venue', [$this, 'add_venue_meta_box']);
        add_action('save_post_wpie_venue', [$this, 'save_venue_meta'], 10, 2);
        add_filter('manage_wpie_venue_posts_columns', function($columns) {
            $columns['wpie_venue_address'] = __('Endereço', 'wp-ingresso-evento');
            return $columns;
        });
        add_action('manage_wpie_venue_posts_custom_column', function($column, $post_id) {
            if ($column === 'wpie_venue_address') echo esc_html(get_post_field('post_content', $post_id));
        }, 10, 2);

        add_filter('the_content', [$this, 'append_event_details']);
    }
    public static function activate(): void { self::instance()->register_post_types(); WPIE_Commerce::activate(); flush_rewrite_rules(); }
    public static function deactivate(): void { flush_rewrite_rules(); }

    public function register_post_types(): void {
        register_post_type('wpie_event', [
            'labels' => ['name' => __('Eventos', 'wp-ingresso-evento'), 'singular_name' => __('Evento', 'wp-ingresso-evento'), 'add_new_item' => __('Adicionar evento', 'wp-ingresso-evento')],
            'public' => true, 'show_in_rest' => true, 'has_archive' => true,
            'rewrite' => ['slug' => 'eventos'], 'menu_icon' => 'dashicons-tickets-alt',
            'supports' => ['title', 'thumbnail', 'excerpt', 'author'],
            'capability_type' => 'post', 'map_meta_cap' => true,
        ]);
        register_post_type('wpie_venue', [
            'labels' => ['name' => __('Locais cadastrados', 'wp-ingresso-evento'), 'singular_name' => __('Local cadastrado', 'wp-ingresso-evento'), 'add_new_item' => __('Adicionar local', 'wp-ingresso-evento'), 'edit_item' => __('Editar local', 'wp-ingresso-evento')],
            'public' => false, 'show_ui' => true, 'show_in_menu' => 'edit.php?post_type=wpie_event', 'show_in_rest' => false,
            'supports' => ['title'], 'capability_type' => 'post', 'map_meta_cap' => true,
        ]);
        register_post_type('wpie_ticket_type', [
            'labels' => ['name' => __('Tipos de ingresso', 'wp-ingresso-evento'), 'singular_name' => __('Tipo de ingresso', 'wp-ingresso-evento')],
            'public' => false, 'show_ui' => true, 'show_in_rest' => false, 'supports' => ['title'], 'menu_icon' => 'dashicons-tickets',
        ]);
    }
    public function register_assets(): void {
        wp_register_style('wpie-public', WPIE_URL . 'assets/css/public.css', [], WPIE_VERSION);
        wp_register_style('wpie-leaflet', 'https://unpkg.com/leaflet@1.9.4/dist/leaflet.css', [], '1.9.4');
        wp_register_style('wpie-map-picker', WPIE_URL . 'assets/css/map-picker.css', ['wpie-public','wpie-leaflet'], WPIE_VERSION);
        wp_register_script('wpie-leaflet', 'https://unpkg.com/leaflet@1.9.4/dist/leaflet.js', [], '1.9.4', true);
        wp_register_script('wpie-map-picker', WPIE_URL . 'assets/js/map-picker.js', ['wpie-leaflet'], WPIE_VERSION, true);
        wp_register_script('wpie-venue-directory', WPIE_URL . 'assets/js/venue-directory.js', [], WPIE_VERSION, true);
    }
    public function register_shortcodes(): void {
        add_shortcode('wpie_eventos', [$this, 'render_events']);
        add_shortcode('wpie_cadastro_evento', [$this, 'render_submission_form']);
    }
    public function render_events($atts = []): string {
        wp_enqueue_style('wpie-public');
        $q = new WP_Query(['post_type' => 'wpie_event', 'post_status' => 'publish', 'posts_per_page' => 12, 'orderby' => 'meta_value', 'meta_key' => '_wpie_start_at', 'order' => 'ASC']);
        ob_start(); echo '<div class="wpie-events">';
        if ($q->have_posts()) {
            while ($q->have_posts()) { $q->the_post(); $date = get_post_meta(get_the_ID(), '_wpie_start_at', true);
                echo '<article class="wpie-event-card">';
                if (has_post_thumbnail()) { echo '<a href="' . esc_url(get_permalink()) . '">' . get_the_post_thumbnail(get_the_ID(), 'medium_large') . '</a>'; }
                echo '<h3><a href="' . esc_url(get_permalink()) . '">' . esc_html(get_the_title()) . '</a></h3>';
                if ($date) { echo '<p class="wpie-event-date">' . esc_html(mysql2date(get_option('date_format') . ' ' . get_option('time_format'), $date)) . '</p>'; }
                echo '<div>' . esc_html(get_the_excerpt()) . '</div></article>';
            } wp_reset_postdata();
        } else { echo '<p>' . esc_html__('Nenhum evento publicado no momento.', 'wp-ingresso-evento') . '</p>'; }
        echo '</div>'; return (string) ob_get_clean();
    }
    public function append_event_details(string $content): string {
        if (!is_singular('wpie_event') || !in_the_loop() || !is_main_query()) { return $content; }
        $id = get_the_ID(); $start = get_post_meta($id, '_wpie_start_at', true);
        $venue = get_post_meta($id, '_wpie_venue', true); $address = get_post_meta($id, '_wpie_address', true);
        $details = '<section class="wpie-event-meta">';
        if ($start) { $details .= '<p><strong>' . esc_html__('Data:', 'wp-ingresso-evento') . '</strong> ' . esc_html(mysql2date(get_option('date_format') . ' ' . get_option('time_format'), $start)) . '</p>'; }
        if ($venue) { $details .= '<p><strong>' . esc_html__('Local:', 'wp-ingresso-evento') . '</strong> ' . esc_html($venue) . '</p>'; }
        if ($address) { $details .= '<p>' . esc_html($address) . '</p>'; }
        return $content . $details . '</section>';
    }
    public function admin_menu(): void {
        add_submenu_page('edit.php?post_type=wpie_event', __('Configurações', 'wp-ingresso-evento'), __('Configurações', 'wp-ingresso-evento'), 'manage_options', 'wpie-settings', [$this, 'render_settings']);
    }
    public function register_settings(): void { register_setting('wpie_settings_group', 'wpie_settings', ['sanitize_callback' => [$this, 'sanitize_settings']]); }
    public function add_submission_meta_box(): void {
        add_meta_box('wpie-event-details', __('Cadastro do evento', 'wp-ingresso-evento'), [$this, 'render_event_admin_fields'], 'wpie_event', 'normal', 'high');
        add_meta_box('wpie-event-layout', __('Disposição do espaço e das mesas', 'wp-ingresso-evento'), [$this, 'render_event_layout_meta_box'], 'wpie_event', 'normal', 'high');
        add_meta_box('wpie-submission-data', __('Dados enviados pelo organizador', 'wp-ingresso-evento'), [$this, 'render_submission_meta_box'], 'wpie_event', 'normal', 'default');
    }
    public function disable_event_block_editor($use_block_editor, $post_type) {
        return $post_type === 'wpie_event' ? false : $use_block_editor;
    }

    public function render_event_admin_fields($post): void {
        $values = get_post_meta($post->ID, '_wpie_submission_data', true);
        if (!is_array($values)) $values = [];
        $fields = $this->get_form_fields();
        wp_nonce_field('wpie_save_event_admin_fields', 'wpie_event_admin_fields_nonce');
        echo '<p class="description">Preencha os dados do evento. Durante o desenvolvimento, somente o nome do evento é obrigatório. Os demais campos podem ficar vazios.</p>';
        echo '<style>
            .wpie-admin-event-fields{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:16px 22px;margin-top:16px}
            .wpie-admin-event-fields .wpie-admin-field{display:flex;flex-direction:column;gap:6px;min-width:0}
            .wpie-admin-event-fields .wpie-admin-field.wide{grid-column:1/-1}
            .wpie-admin-event-fields input[type=text],.wpie-admin-event-fields input[type=email],.wpie-admin-event-fields input[type=url],.wpie-admin-event-fields input[type=tel],.wpie-admin-event-fields input[type=date],.wpie-admin-event-fields input[type=time],.wpie-admin-event-fields input[type=number],.wpie-admin-event-fields select,.wpie-admin-event-fields textarea{width:100%;max-width:100%}
            .wpie-admin-event-fields .wpie-admin-section{grid-column:1/-1;margin:12px 0 0;padding-bottom:8px;border-bottom:1px solid #dcdcde}
            .wpie-admin-event-fields .wpie-admin-field label{font-weight:600}
            .wpie-admin-event-fields .wpie-admin-current-image{display:flex;align-items:center;gap:12px}
            .wpie-admin-event-fields .wpie-admin-current-image img{width:100px;height:70px;object-fit:cover}
            @media(max-width:782px){.wpie-admin-event-fields{grid-template-columns:1fr}}
        </style>';
        echo '<div class="wpie-admin-event-fields">';
        $section = '';
        foreach ($fields as $field) {
            $key = sanitize_key($field['key'] ?? '');
            if (!$key || $key === 'event_title') continue;
            $type = $field['type'] ?? 'text';
            $label = $field['label'] ?? $key;
            $value = $values[$key] ?? '';
            if (($field['section'] ?? '') !== $section) {
                $section = (string) ($field['section'] ?? '');
                if ($section !== '') echo '<h3 class="wpie-admin-section">' . esc_html($section) . '</h3>';
            }
            $wide = in_array($type, ['textarea','file'], true) || $key === 'ticket_url';
            echo '<div class="wpie-admin-field' . ($wide ? ' wide' : '') . '">';
            if ($type === 'checkbox') {
                echo '<label><input type="checkbox" name="wpie_admin_fields[' . esc_attr($key) . ']" value="1" ' . checked(!empty($value), true, false) . '> ' . esc_html($label) . '</label>';
            } else {
                echo '<label for="wpie-admin-' . esc_attr($key) . '">' . esc_html($label) . '</label>';
                if ($type === 'textarea') {
                    echo '<textarea id="wpie-admin-' . esc_attr($key) . '" name="wpie_admin_fields[' . esc_attr($key) . ']" rows="5">' . esc_textarea($value) . '</textarea>';
                } elseif ($type === 'select') {
                    echo '<select id="wpie-admin-' . esc_attr($key) . '" name="wpie_admin_fields[' . esc_attr($key) . ']"><option value="">Selecione</option>';
                    foreach (preg_split('/\\r?\\n/', (string) ($field['options'] ?? '')) as $option) {
                        $option = trim($option);
                        if ($option !== '') echo '<option value="' . esc_attr($option) . '" ' . selected((string)$value, $option, false) . '>' . esc_html($option) . '</option>';
                    }
                    echo '</select>';
                } elseif ($type === 'file') {
                    $attachment_id = (int) get_post_meta($post->ID, '_wpie_field_file_' . $key, true);
                    echo '<input id="wpie-admin-' . esc_attr($key) . '" type="file" name="wpie_admin_files[' . esc_attr($key) . ']" accept="image/jpeg,image/png,image/webp">';
                    if ($attachment_id && wp_get_attachment_url($attachment_id)) echo '<div class="wpie-admin-current-image">' . wp_get_attachment_image($attachment_id, 'thumbnail') . '<span>Imagem atual cadastrada. Envie outra para substituir.</span></div>';
                    echo '<p class="description">JPG, PNG ou WEBP; até 8 MB.</p>';
                } else {
                    $input_type = in_array($type, ['email','tel','url','date','time','datetime-local','number'], true) ? $type : 'text';
                    echo '<input id="wpie-admin-' . esc_attr($key) . '" type="' . esc_attr($input_type) . '" name="wpie_admin_fields[' . esc_attr($key) . ']" value="' . esc_attr($value) . '">';
                }
            }
            echo '</div>';
        }
        echo '</div>';
    }

    public function save_event_admin_fields(int $post_id, $post): void {
        if (!$post || $post->post_type !== 'wpie_event' || (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE)) return;
        if (wp_is_post_revision($post_id) || !isset($_POST['wpie_event_admin_fields_nonce'])) return;
        if (!wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['wpie_event_admin_fields_nonce'])), 'wpie_save_event_admin_fields')) return;
        if (!current_user_can('edit_post', $post_id)) return;
        $title = isset($_POST['post_title']) ? sanitize_text_field(wp_unslash($_POST['post_title'])) : get_the_title($post_id);
        if ($title === '') {
            set_transient('wpie_event_title_required_' . get_current_user_id(), 1, 30);
            return;
        }
        $posted = isset($_POST['wpie_admin_fields']) && is_array($_POST['wpie_admin_fields']) ? wp_unslash($_POST['wpie_admin_fields']) : [];
        $values = [];
        foreach ($this->get_form_fields() as $field) {
            $key = sanitize_key($field['key'] ?? '');
            if (!$key || $key === 'event_title') continue;
            $type = $field['type'] ?? 'text';
            $value = $posted[$key] ?? '';
            if ($type === 'checkbox') $value = !empty($value) ? '1' : '';
            elseif ($type === 'textarea') $value = sanitize_textarea_field((string)$value);
            elseif ($type === 'email') $value = sanitize_email((string)$value);
            elseif ($type === 'url') $value = esc_url_raw((string)$value);
            else $value = sanitize_text_field((string)$value);
            $values[$key] = $value;
        }
        $values['event_title'] = $title;
        update_post_meta($post_id, '_wpie_submission_data', $values);
        update_post_meta($post_id, '_wpie_submission_schema', $this->get_form_fields());
        $date = $values['event_date'] ?? '';
        $time = $values['event_time'] ?? '';
        update_post_meta($post_id, '_wpie_start_at', $date !== '' ? sanitize_text_field($date . ' ' . ($time ?: '00:00')) : '');
        update_post_meta($post_id, '_wpie_end_at', sanitize_text_field($values['event_end_date'] ?? ''));
        update_post_meta($post_id, '_wpie_venue', sanitize_text_field($values['venue'] ?? ''));
        update_post_meta($post_id, '_wpie_address', sanitize_text_field($values['address'] ?? ''));
        update_post_meta($post_id, '_wpie_organizer_email', sanitize_email($values['organizer_email'] ?? ''));
        remove_action('save_post_wpie_event', [$this, 'save_event_admin_fields'], 20);
        wp_update_post(['ID' => $post_id, 'post_content' => sanitize_textarea_field($values['event_description'] ?? '')]);
        add_action('save_post_wpie_event', [$this, 'save_event_admin_fields'], 20, 2);

        if (!empty($_FILES['wpie_admin_files']['name']) && is_array($_FILES['wpie_admin_files']['name'])) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
            require_once ABSPATH . 'wp-admin/includes/image.php';
            foreach ($_FILES['wpie_admin_files']['name'] as $key => $filename) {
                if ($filename === '') continue;
                $key = sanitize_key($key);
                $file = ['name'=>$filename,'type'=>$_FILES['wpie_admin_files']['type'][$key] ?? '', 'tmp_name'=>$_FILES['wpie_admin_files']['tmp_name'][$key] ?? '', 'error'=>$_FILES['wpie_admin_files']['error'][$key] ?? UPLOAD_ERR_NO_FILE, 'size'=>$_FILES['wpie_admin_files']['size'][$key] ?? 0];
                if ($file['error'] !== UPLOAD_ERR_OK || $file['size'] > 8 * 1024 * 1024) continue;
                $checked = wp_check_filetype_and_ext($file['tmp_name'], $file['name']);
                if (!in_array($checked['type'] ?? '', ['image/jpeg','image/png','image/webp'], true)) continue;
                $upload = wp_handle_upload($file, ['test_form'=>false,'mimes'=>['jpg|jpeg'=>'image/jpeg','png'=>'image/png','webp'=>'image/webp']]);
                if (!empty($upload['error'])) continue;
                $attachment_id = wp_insert_attachment(['post_mime_type'=>$upload['type'],'post_title'=>sanitize_file_name($file['name']),'post_status'=>'inherit'], $upload['file'], $post_id);
                if (!is_wp_error($attachment_id)) {
                    wp_update_attachment_metadata($attachment_id, wp_generate_attachment_metadata($attachment_id, $upload['file']));
                    update_post_meta($post_id, '_wpie_field_file_' . $key, $attachment_id);
                    if ($key === 'event_image') set_post_thumbnail($post_id, $attachment_id);
                }
            }
        }
    }

    public function render_event_layout_meta_box($post): void {
        $layout = get_post_meta($post->ID, '_wpie_event_layout', true);
        if (!is_array($layout)) $layout = ['mode'=>'grid','rows'=>8,'cols'=>12,'stage_width'=>3,'stage_height'=>1,'stage_position'=>'top','dance_enabled'=>1,'dance_width'=>4,'dance_height'=>2,'dance_position'=>'center','table_rows'=>3,'table_cols'=>4,'tables_around_dance'=>0,'cells'=>[]];
        wp_nonce_field('wpie_save_event_layout', 'wpie_event_layout_nonce');
        echo '<div class="wpie-layout-editor" id="wpie-layout-editor">';
        echo '<p>Monte o mapa do salão. Escolha o modo de edição, ajuste os elementos e confira a prévia antes de atualizar o evento.</p>';
        echo '<p><label><strong>Modo de configuração </strong><select id="wpie-layout-mode" name="wpie_event_layout[mode]"><option value="grid" '.selected($layout['mode'],'grid',false).'>Matriz interativa</option><option value="automatic" '.selected($layout['mode'],'automatic',false).'>Distribuição automática</option></select></label></p>';
        echo '<div class="wpie-layout-toolbar"><strong>Ferramenta:</strong> <button type="button" data-tool="table" class="button">▦ Mesa</button> <button type="button" data-tool="stage" class="button">▰ Palco</button> <button type="button" data-tool="dance" class="button">◇ Dança</button> <button type="button" data-tool="erase" class="button">⌫ Apagar</button></div>';
        echo '<div class="wpie-layout-fields">';
        $fields = ['rows'=>['Linhas da matriz',1,30], 'cols'=>['Colunas da matriz',1,30], 'stage_width'=>['Largura do palco (blocos)',1,12], 'stage_height'=>['Profundidade do palco (blocos)',1,8], 'table_rows'=>['Filas de mesas',0,20], 'table_cols'=>['Colunas de mesas',0,20], 'dance_width'=>['Largura da pista de dança (blocos)',1,12], 'dance_height'=>['Profundidade da pista (blocos)',1,8]];
        foreach ($fields as $key=>$meta) echo '<label>'.esc_html($meta[0]).'<input type="number" min="'.(int)$meta[1].'" max="'.(int)$meta[2].'" id="wpie-'.$key.'" name="wpie_event_layout['.$key.']" value="'.esc_attr($layout[$key]??0).'"></label>';
        echo '<label>Localização do palco<select id="wpie-stage-position" name="wpie_event_layout[stage_position]"><option value="top" '.selected($layout['stage_position'],'top',false).'>Fundo / superior</option><option value="bottom" '.selected($layout['stage_position'],'bottom',false).'>Frente / inferior</option><option value="left" '.selected($layout['stage_position'],'left',false).'>Lateral esquerda</option><option value="right" '.selected($layout['stage_position'],'right',false).'>Lateral direita</option></select></label>';
        echo '<label>Localização da pista<select id="wpie-dance-position" name="wpie_event_layout[dance_position]"><option value="center" '.selected($layout['dance_position'],'center',false).'>Centro</option><option value="front" '.selected($layout['dance_position'],'front',false).'>Frente</option><option value="back" '.selected($layout['dance_position'],'back',false).'>Fundo</option><option value="left" '.selected($layout['dance_position'],'left',false).'>Lateral esquerda</option><option value="right" '.selected($layout['dance_position'],'right',false).'>Lateral direita</option></select></label>';
        echo '<label><input type="checkbox" id="wpie-dance-enabled" name="wpie_event_layout[dance_enabled]" value="1" '.checked(!empty($layout['dance_enabled']),true,false).'> Incluir área reservada para dança</label>';
        echo '<label><input type="checkbox" id="wpie-tables-around" name="wpie_event_layout[tables_around_dance]" value="1" '.checked(!empty($layout['tables_around_dance']),true,false).'> Distribuir filas de mesas ao redor da pista de dança</label>';
        echo '</div><p class="description">As mesas são posicionadas com espaçamento entre elas para preservar corredores de circulação. No modo matriz, clique nos blocos para posicionar ou apagar os elementos.</p>';
        echo '<div class="wpie-layout-preview-wrap"><h3>Pré-visualização do salão</h3><div class="wpie-layout-legend"><span>▦ Mesa</span><span>▰ Palco</span><span>◇ Dança</span><span>· Espaço de circulação</span></div><div id="wpie-layout-preview" class="wpie-layout-preview" aria-label="Prévia da disposição do evento"></div></div>';
        echo '<input type="hidden" id="wpie-layout-cells" name="wpie_event_layout[cells]" value="'.esc_attr(wp_json_encode($layout['cells']??[])).'">';
        echo '</div>';
        ?>
        <style>
        .wpie-layout-fields{display:grid;grid-template-columns:repeat(auto-fit,minmax(190px,1fr));gap:12px;margin:16px 0}.wpie-layout-fields label{display:flex;flex-direction:column;gap:5px}.wpie-layout-fields input[type=number],.wpie-layout-fields select{max-width:100%}.wpie-layout-toolbar{display:flex;align-items:center;gap:7px;flex-wrap:wrap;margin:14px 0}.wpie-layout-toolbar button.is-active{background:#2271b1;color:#fff;border-color:#135e96}.wpie-layout-preview-wrap{margin-top:18px;padding:14px;background:#f6f7f7;border:1px solid #dcdcde;border-radius:6px}.wpie-layout-legend{display:flex;gap:16px;flex-wrap:wrap;margin-bottom:12px;font-size:12px}.wpie-layout-preview{display:grid;gap:5px;max-width:100%;overflow:auto;padding:10px;background:#e8e5df;border-radius:5px}.wpie-layout-cell{min-width:30px;min-height:30px;border:1px dashed #b8b4ad;border-radius:4px;background:#fff;display:flex;align-items:center;justify-content:center;font-size:17px;cursor:pointer}.wpie-layout-cell[data-kind=table]{background:#dbeafe;border:1px solid #60a5fa;border-radius:50%;margin:3px}.wpie-layout-cell[data-kind=stage]{background:#334155;color:#fff;border:1px solid #1e293b}.wpie-layout-cell[data-kind=dance]{background:#fce7f3;border:1px solid #ec4899}.wpie-layout-cell.empty{background:rgba(255,255,255,.55)}.wpie-layout-editor[data-mode=automatic] .wpie-layout-toolbar{display:none}
        </style>
        <script>
        (function(){
          const root=document.getElementById('wpie-layout-editor');if(!root||root.dataset.ready)return;root.dataset.ready='1';
          const $=id=>document.getElementById('wpie-'+id), preview=$('layout-preview'), mode=$('layout-mode'), cellsInput=$('layout-cells');
          let cells={};try{cells=JSON.parse(cellsInput.value||'{}')||{}}catch(e){cells={}}
          let tool='table';
          const num=(id,fallback,min,max)=>Math.max(min,Math.min(max,parseInt($(id).value,10)||fallback));
          const setTool=t=>{tool=t;root.querySelectorAll('[data-tool]').forEach(b=>b.classList.toggle('is-active',b.dataset.tool===t));};
          root.querySelectorAll('[data-tool]').forEach(b=>b.addEventListener('click',()=>setTool(b.dataset.tool)));setTool(tool);
          const render=()=>{
            const rows=num('rows',8,1,30),cols=num('cols',12,1,30),automatic=mode.value==='automatic';root.dataset.mode=mode.value;
            if(automatic){cells={};const stageW=num('stage_width',3,1,12),stageH=num('stage_height',1,1,8),tr=num('table_rows',3,0,20),tc=num('table_cols',4,0,20),dance=$('dance-enabled').checked;
              const stagePos=$('stage-position').value,dancePos=$('dance-position').value;
              const put=(r,c,k)=>{if(r>=0&&r<rows&&c>=0&&c<cols)cells[r+','+c]=k};
              const stageRow=stagePos==='top'?0:stagePos==='bottom'?rows-stageH:Math.floor((rows-stageH)/2),stageCol=stagePos==='left'?0:stagePos==='right'?cols-stageW:Math.floor((cols-stageW)/2);
              for(let r=stageRow;r<stageRow+stageH;r++)for(let c=stageCol;c<stageCol+stageW;c++)put(r,c,'stage');
              if(dance){const dw=Math.min(num('dance_width',4,1,12),cols),dh=Math.min(num('dance_height',2,1,8),rows);let dr=Math.floor((rows-dh)/2),dc=Math.floor((cols-dw)/2);if(dancePos==='front')dr=rows-dh-1;if(dancePos==='back')dr=1;if(dancePos==='left')dc=1;if(dancePos==='right')dc=cols-dw-1;for(let r=dr;r<dr+dh;r++)for(let c=dc;c<dc+dw;c++)put(r,c,'dance');}
              const around=$('tables-around').checked;
              let placed=0;for(let r=0;r<rows&&placed<tr*tc;r++){for(let c=0;c<cols&&placed<tr*tc;c++){const key=r+','+c;if(cells[key])continue;if(around&&dance){const dr=Math.floor(rows/2),dc=Math.floor(cols/2);if(Math.abs(r-dr)<=2&&Math.abs(c-dc)<=3)continue;}if((r%2===0)&&(c%2===0)){put(r,c,'table');placed++;}}}
            }
            preview.style.gridTemplateColumns='repeat('+cols+',minmax(30px,1fr))';preview.innerHTML='';
            for(let r=0;r<rows;r++)for(let c=0;c<cols;c++){const key=r+','+c,kind=cells[key]||'',cell=document.createElement('button');cell.type='button';cell.className='wpie-layout-cell '+(!kind?'empty':'');cell.dataset.kind=kind;cell.textContent=kind==='table'?'▦':kind==='stage'?'PALCO':kind==='dance'?'DANÇA':'·';cell.title='Linha '+(r+1)+', coluna '+(c+1);cell.addEventListener('click',()=>{if(mode.value!=='grid')return;if(tool==='erase')delete cells[key];else cells[key]=tool;cellsInput.value=JSON.stringify(cells);render();});preview.appendChild(cell);}
            cellsInput.value=JSON.stringify(cells);
          };
          root.querySelectorAll('input,select').forEach(el=>el.addEventListener('change',render));mode.addEventListener('change',render);render();
        })();
        </script>
        <?php
    }
    public function save_event_layout(int $post_id): void {
        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) return;
        if (!isset($_POST['wpie_event_layout_nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['wpie_event_layout_nonce'])), 'wpie_save_event_layout')) return;
        if (!current_user_can('edit_post', $post_id)) return;
        $raw = isset($_POST['wpie_event_layout']) && is_array($_POST['wpie_event_layout']) ? wp_unslash($_POST['wpie_event_layout']) : [];
        $mode = ($raw['mode'] ?? '') === 'automatic' ? 'automatic' : 'grid';
        $cells = [];
        if (!empty($raw['cells'])) {
            $decoded = json_decode((string)$raw['cells'], true);
            if (is_array($decoded)) foreach (array_slice($decoded,0,900) as $key=>$kind) {
                if (preg_match('/^\d{1,2},\d{1,2}$/',(string)$key) && in_array($kind,['table','stage','dance'],true)) $cells[$key]=$kind;
            }
        }
        $clean = ['mode'=>$mode,'rows'=>max(1,min(30,(int)($raw['rows']??8))),'cols'=>max(1,min(30,(int)($raw['cols']??12))),
          'stage_width'=>max(1,min(12,(int)($raw['stage_width']??3))),'stage_height'=>max(1,min(8,(int)($raw['stage_height']??1))),
          'stage_position'=>in_array($raw['stage_position']??'top',['top','bottom','left','right'],true)?$raw['stage_position']:'top',
          'dance_enabled'=>!empty($raw['dance_enabled'])?1:0,'dance_width'=>max(1,min(12,(int)($raw['dance_width']??4))),'dance_height'=>max(1,min(8,(int)($raw['dance_height']??2))),
          'dance_position'=>in_array($raw['dance_position']??'center',['center','front','back','left','right'],true)?$raw['dance_position']:'center',
          'table_rows'=>max(0,min(20,(int)($raw['table_rows']??3))),'table_cols'=>max(0,min(20,(int)($raw['table_cols']??4))),
          'tables_around_dance'=>!empty($raw['tables_around_dance'])?1:0,'cells'=>$cells];
        $current = get_post_meta($post_id, '_wpie_event_layout', true);
        if (is_array($current) && $current !== $clean) {
            global $wpdb;
            $reservation_table = $wpdb->prefix . 'wpie_table_reservations';
            $table_exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $reservation_table));
            if ($table_exists === $reservation_table) {
                $locked = (int)$wpdb->get_var($wpdb->prepare(
                    "SELECT COUNT(*) FROM {$reservation_table} WHERE event_id=%d AND (status='sold' OR (status='reserved' AND expires_at>=%d))",
                    $post_id, time()
                ));
                if ($locked > 0) {
                    set_transient('wpie_layout_locked_notice_' . get_current_user_id(), 1, 90);
                    return;
                }
            }
        }
        update_post_meta($post_id,'_wpie_event_layout',$clean);
    }

    public function show_layout_lock_notice(): void {
        if (!is_admin() || !current_user_can('edit_posts')) { return; }
        $key = 'wpie_layout_locked_notice_' . get_current_user_id();
        if (!get_transient($key)) { return; }
        delete_transient($key);
        echo '<div class="notice notice-error is-dismissible"><p>' .
            esc_html__('O mapa não foi alterado: este evento já possui mesas vendidas ou reservas ativas. Para preservar a identidade e a numeração das mesas, finalize ou libere as reservas antes de modificar a disposição do salão.', 'wp-ingresso-evento') .
            '</p></div>';
    }

    public function render_submission_meta_box($post): void {
        $values = get_post_meta($post->ID, '_wpie_submission_data', true);
        $schema = get_post_meta($post->ID, '_wpie_submission_schema', true);
        if (!is_array($values) || !$values) { echo '<p>' . esc_html__('Nenhum formulário de submissão foi associado a este evento.', 'wp-ingresso-evento') . '</p>'; return; }
        $labels = [];
        foreach (is_array($schema) ? $schema : $this->get_form_fields() as $field) { if (isset($field['key'])) $labels[$field['key']] = $field['label'] ?? $field['key']; }
        echo '<table class="widefat striped"><tbody>';
        foreach ($values as $key => $value) {
            if ($value === '' || $value === null) continue;
            echo '<tr><th style="width:28%">' . esc_html($labels[$key] ?? $key) . '</th><td>' . esc_html($value === '1' && in_array($key, ['free_entry','consent_truth','consent_contact'], true) ? __('Sim', 'wp-ingresso-evento') : (string) $value) . '</td></tr>';
        }
        foreach (is_array($schema) ? $schema : [] as $field) {
            if (($field['type'] ?? '') !== 'file' || empty($field['key'])) continue;
            $attachment_id = (int) get_post_meta($post->ID, '_wpie_field_file_' . sanitize_key($field['key']), true);
            if ($attachment_id) echo '<tr><th>' . esc_html($field['label'] ?? $field['key']) . '</th><td><a href="' . esc_url(wp_get_attachment_url($attachment_id)) . '" target="_blank" rel="noopener">' . esc_html__('Visualizar arquivo enviado', 'wp-ingresso-evento') . '</a></td></tr>';
        }
        echo '</tbody></table>';
    }
    public function default_form_fields(): array {
        return [
            ['key'=>'event_title','label'=>'Nome do evento','type'=>'text','section'=>'O evento','required'=>1],
            ['key'=>'event_type','label'=>'Tipo de evento','type'=>'select','section'=>'O evento','required'=>0,'options'=>"Show\nTeatro\nFesta\nExposição\nFeira\nCurso\nEsporte\nOutro"],
            ['key'=>'event_date','label'=>'Data','type'=>'date','section'=>'O evento','required'=>0],
            ['key'=>'event_time','label'=>'Horário de início','type'=>'time','section'=>'O evento','required'=>0],
            ['key'=>'event_end_date','label'=>'Até (se tiver mais dias)','type'=>'date','section'=>'O evento','required'=>0],
            ['key'=>'event_description','label'=>'Sobre o evento','type'=>'textarea','section'=>'O evento','required'=>0],
            ['key'=>'event_image','label'=>'Foto de divulgação','type'=>'file','section'=>'O evento','required'=>0],
            ['key'=>'venue','label'=>'Local','type'=>'text','section'=>'Onde e quanto','required'=>0],
            ['key'=>'address','label'=>'Endereço','type'=>'text','section'=>'Onde e quanto','required'=>0],
            ['key'=>'neighborhood','label'=>'Bairro','type'=>'text','section'=>'Onde e quanto','required'=>0],
            ['key'=>'price','label'=>'Preço','type'=>'text','section'=>'Onde e quanto','required'=>0],
            ['key'=>'free_entry','label'=>'Entrada gratuita','type'=>'checkbox','section'=>'Onde e quanto','required'=>0],
            ['key'=>'ticket_url','label'=>'Link para comprar ingresso ou se inscrever','type'=>'url','section'=>'Onde e quanto','required'=>0],
            ['key'=>'producer','label'=>'Produtora ou realizador','type'=>'text','section'=>'Quem produz','required'=>0],
            ['key'=>'producer_instagram','label'=>'Instagram da produtora','type'=>'text','section'=>'Quem produz','required'=>0],
            ['key'=>'organizer_name','label'=>'Seu nome','type'=>'text','section'=>'Quem produz','required'=>0],
            ['key'=>'organizer_email','label'=>'E-mail','type'=>'email','section'=>'Quem produz','required'=>0],
            ['key'=>'organizer_whatsapp','label'=>'WhatsApp','type'=>'tel','section'=>'Quem produz','required'=>0],
            ['key'=>'consent_truth','label'=>'Declaro que as informações são verdadeiras, que tenho direito de uso da foto e autorizo a publicação.','type'=>'checkbox','section'=>'Autorizações','required'=>0],
            ['key'=>'consent_contact','label'=>'Autorizo o uso dos meus dados de contato somente para tratar deste evento.','type'=>'checkbox','section'=>'Autorizações','required'=>0],
        ];
    }
    public function get_form_fields(): array {
        $settings = get_option('wpie_settings', []);
        return (isset($settings['form_fields']) && is_array($settings['form_fields']) && $settings['form_fields']) ? $settings['form_fields'] : $this->default_form_fields();
    }
    public function sanitize_form_fields($fields): array {
        $allowed = ['text','textarea','email','tel','url','date','time','datetime-local','number','select','checkbox','file']; $clean = []; $seen = [];
        foreach (is_array($fields) ? array_slice($fields,0,60) : [] as $field) {
            if (!is_array($field)) continue;
            $key=sanitize_key($field['key']??''); $label=sanitize_text_field($field['label']??''); $type=sanitize_key($field['type']??'text');
            if (!$key || !$label || !in_array($type,$allowed,true) || in_array($key,['action','wpie_nonce'],true) || in_array($key,$seen,true)) continue;
            $seen[] = $key;
            $opts=array_filter(array_map('sanitize_text_field',preg_split('/\r?\n/',(string)($field['options']??''))));
            $clean[]=['key'=>$key,'label'=>$label,'type'=>$type,'section'=>sanitize_text_field($field['section']??''),'required'=>!empty($field['required'])?1:0,'options'=>implode("\n",$opts)];
        }
        $keys=array_column($clean,'key');
        foreach (['event_title','event_description','event_date','venue','organizer_email'] as $needed) if(!in_array($needed,$keys,true)) foreach($this->default_form_fields() as $d) if($d['key']===$needed)$clean[]=$d;
        return $clean ?: $this->default_form_fields();
    }
    public function sanitize_settings($input): array {
        $input=is_array($input)?$input:[];
        return ['submission_enabled'=>!empty($input['submission_enabled'])?1:0,'form_enabled'=>!empty($input['form_enabled'])?1:0,
            'form_fields'=>$this->sanitize_form_fields($input['form_fields']??[]),'submission_mode'=>(($input['submission_mode']??'')==='publish')?'publish':'review',
            'service_fee_type'=>(($input['service_fee_type']??'percent')==='fixed')?'fixed':'percent','service_fee_value'=>max(0,min(100,(float)($input['service_fee_value']??0)))];
    }
    public function render_form_field_row(array $field): void {
        static $i=0; $name='wpie_settings[form_fields]['.$i++.']';
        $types=['text'=>'Texto','textarea'=>'Texto longo','email'=>'E-mail','tel'=>'Telefone','url'=>'URL','date'=>'Data','time'=>'Hora','datetime-local'=>'Data e hora','number'=>'Número','select'=>'Lista de opções','checkbox'=>'Caixa de seleção','file'=>'Imagem']; ?>
        <tr><td><input data-name="section" name="<?php echo esc_attr($name); ?>[section]" value="<?php echo esc_attr($field['section']??''); ?>" placeholder="Seção"></td>
        <td><input data-name="key" name="<?php echo esc_attr($name); ?>[key]" value="<?php echo esc_attr($field['key']??''); ?>" placeholder="campo_personalizado"></td>
        <td><input data-name="label" name="<?php echo esc_attr($name); ?>[label]" value="<?php echo esc_attr($field['label']??''); ?>" required></td>
        <td><select data-name="type" name="<?php echo esc_attr($name); ?>[type]"><?php foreach($types as $v=>$l) echo '<option value="'.esc_attr($v).'" '.selected($field['type']??'text',$v,false).'>'.esc_html($l).'</option>'; ?></select></td>
        <td><textarea data-name="options" name="<?php echo esc_attr($name); ?>[options]" rows="2" placeholder="Uma opção por linha"><?php echo esc_textarea($field['options']??''); ?></textarea></td>
        <td><input data-name="required" type="checkbox" name="<?php echo esc_attr($name); ?>[required]" value="1" <?php checked(!empty($field['required'])); ?>></td>
        <td><button type="button" class="button-link wpie-up">↑</button> <button type="button" class="button-link wpie-down">↓</button> <button type="button" class="button-link-delete wpie-remove">Remover</button></td></tr>
    <?php }
    public function render_form_builder(array $fields): void { ?>
        <h2>Construtor do formulário do organizador</h2><p>Adicione campos personalizados, organize as seções, escolha o tipo de campo e marque os campos obrigatórios. Os campos essenciais do evento são mantidos.</p>
        <table class="widefat striped" id="wpie-fields"><thead><tr><th>Seção</th><th>Chave única</th><th>Rótulo</th><th>Tipo</th><th>Opções (uma por linha)</th><th>Obrigatório</th><th>Ações</th></tr></thead><tbody><?php foreach($fields as $field)$this->render_form_field_row($field); ?></tbody></table>
        <p><button type="button" class="button" id="wpie-add-field">Adicionar campo personalizado</button></p>
        <script type="text/template" id="wpie-field-template"><?php $this->render_form_field_row(['key'=>'','label'=>'','type'=>'text','section'=>'Informações adicionais','required'=>0,'options'=>'']); ?></script>
        <script>(function(){const body=document.querySelector('#wpie-fields tbody'),btn=document.querySelector('#wpie-add-field'),tpl=document.querySelector('#wpie-field-template');if(!body||!btn||!tpl)return;btn.addEventListener('click',()=>{const box=document.createElement('tbody');box.innerHTML=tpl.innerHTML.trim();const row=box.firstElementChild;const n=Date.now();row.querySelectorAll('[data-name]').forEach(el=>el.name='wpie_settings[form_fields]['+n+']['+el.dataset.name+']');body.appendChild(row);});body.addEventListener('click',e=>{const row=e.target.closest('tr');if(!row)return;if(e.target.matches('.wpie-remove'))row.remove();if(e.target.matches('.wpie-up')&&row.previousElementSibling)body.insertBefore(row,row.previousElementSibling);if(e.target.matches('.wpie-down')&&row.nextElementSibling)body.insertBefore(row.nextElementSibling,row);});})();</script>
    <?php }
    public function render_settings(): void {
        if (!current_user_can('manage_options')) { return; }
        $s = get_option('wpie_settings', ['submission_enabled' => 0, 'submission_mode' => 'review', 'service_fee_type' => 'percent', 'service_fee_value' => 0]); ?>
        <div class="wrap"><h1><?php esc_html_e('WP Ingresso Eventos', 'wp-ingresso-evento'); ?></h1>
        <form method="post" action="options.php"><?php settings_fields('wpie_settings_group'); ?><table class="form-table">
        <tr><th>Cadastro de eventos</th><td><label><input type="checkbox" name="wpie_settings[submission_enabled]" value="1" <?php checked(!empty($s['submission_enabled'])); ?>> Habilitar cadastro pelos organizadores</label></td></tr>
        <tr><th>Formulário personalizado</th><td><label><input type="checkbox" name="wpie_settings[form_enabled]" value="1" <?php checked(!isset($s['form_enabled']) || !empty($s['form_enabled'])); ?>> Exibir o formulário configurado abaixo</label></td></tr>
        <tr><th>Publicação dos eventos</th><td><select name="wpie_settings[submission_mode]"><option value="review" <?php selected($s['submission_mode']??'review', 'review'); ?>>Revisar antes de publicar</option><option value="publish" <?php selected($s['submission_mode']??'review', 'publish'); ?>>Publicar automaticamente</option></select></td></tr>
        </table><?php $this->render_form_builder($s['form_fields'] ?? $this->default_form_fields()); ?>
        <hr><h2>Integração com editores visuais</h2><p>Configure os campos acima uma única vez e insira o formulário em Gutenberg, Elementor, Beaver Builder ou Divi usando o bloco, widget ou módulo próprio do plugin. No SeedProd, use o bloco Shortcode.</p><p><strong>Shortcode:</strong> <code>[wpie_cadastro_evento]</code></p><p>Também é possível configurar título e texto introdutório pelo shortcode: <code>[wpie_cadastro_evento heading="Divulgue seu evento" intro="Preencha os dados abaixo." show_heading="yes"]</code></p>
        <hr><h2>Taxa de serviço</h2><table class="form-table"><tr><th><?php esc_html_e('Taxa de serviço', 'wp-ingresso-evento'); ?></th><td><input type="number" min="0" max="100" step="0.01" name="wpie_settings[service_fee_value]" value="<?php echo esc_attr($s['service_fee_value'] ?? 0); ?>"> <select name="wpie_settings[service_fee_type]"><option value="percent" <?php selected(($s['service_fee_type'] ?? 'percent'), 'percent'); ?>>% sobre o ingresso</option><option value="fixed" <?php selected(($s['service_fee_type'] ?? 'percent'), 'fixed'); ?>>Valor fixo em reais</option></select></td></tr></table>
        <?php submit_button(); ?></form><p><?php esc_html_e('Shortcodes: [wpie_eventos], [wpie_cadastro_evento] e [wpie_area_usuario].', 'wp-ingresso-evento'); ?></p></div><?php
    }
    public function render_submission_form($atts = []): string {
        $atts = shortcode_atts(['heading' => '', 'intro' => '', 'show_heading' => 'yes', 'show_form' => 'yes', 'collapsible' => 'no', 'collapsed' => 'no'], is_array($atts) ? $atts : [], 'wpie_cadastro_evento');
        $heading = sanitize_text_field($atts['heading']);
        $intro = sanitize_textarea_field($atts['intro']);
        $show_heading = $atts['show_heading'] !== 'no';
        $show_form = $atts['show_form'] !== 'no';
        $collapsible = $atts['collapsible'] === 'yes';
        $collapsed = $atts['collapsed'] === 'yes';
        if (!$show_form) return '';
        $settings = get_option('wpie_settings', []);
        if (empty($settings['submission_enabled']) || (isset($settings['form_enabled']) && empty($settings['form_enabled']))) {
            return current_user_can('manage_options') ? '<p>O cadastro de eventos ou o formulário está desabilitado nas configurações do plugin.</p>' : '';
        }

        $fields = $this->get_form_fields();
        $has_address = false;
        $has_venue = false;
        foreach ($fields as $configured_field) {
            if (($configured_field['key'] ?? '') === 'address' && ($configured_field['type'] ?? '') === 'text') $has_address = true;
            if (($configured_field['key'] ?? '') === 'venue' && ($configured_field['type'] ?? '') === 'text') $has_venue = true;
        }
        wp_enqueue_style('wpie-public');
        if ($has_address || $has_venue) wp_enqueue_style('wpie-map-picker');
        if ($has_address) wp_enqueue_script('wpie-map-picker');
        if ($has_venue) wp_enqueue_script('wpie-venue-directory');

        $html = '';
        if ($collapsible) {
            $html .= '<details class="wpie-form-disclosure"' . ($collapsed ? '' : ' open') . '><summary>' . esc_html($heading !== '' ? $heading : __('Cadastrar evento', 'wp-ingresso-evento')) . '</summary><div class="wpie-form-disclosure-content">';
            if ($intro !== '') $html .= '<p class="wpie-builder-form-intro">' . esc_html($intro) . '</p>';
        } elseif ($heading !== '' || $intro !== '') {
            $html .= '<div class="wpie-builder-form">';
            if ($show_heading && $heading !== '') $html .= '<h2 class="wpie-builder-form-title">' . esc_html($heading) . '</h2>';
            if ($intro !== '') $html .= '<p class="wpie-builder-form-intro">' . esc_html($intro) . '</p>';
        }

        $html .= '<form class="wpie-submission" data-venue-ajax="' . esc_url(admin_url('admin-ajax.php')) . '" data-venue-nonce="' . esc_attr(wp_create_nonce('wpie_venue_directory')) . '" method="post" enctype="multipart/form-data" action="' . esc_url(admin_url('admin-post.php')) . '">';
        $html .= '<input type="hidden" name="action" value="wpie_submit_event">' . wp_nonce_field('wpie_submit_event', 'wpie_nonce', true, false);
        $section = '';
        foreach ($fields as $field) {
            $key = $field['key'] ?? '';
            $type = $field['type'] ?? 'text';
            $label = $field['label'] ?? '';
            $required = !empty($field['required']);
            $name = 'wpie_fields[' . $key . ']';
            if (($field['section'] ?? '') !== $section) {
                $section = (string) ($field['section'] ?? '');
                if ($section !== '') $html .= '<h3>' . esc_html($section) . '</h3>';
            }
            $html .= '<div class="wpie-field wpie-field-' . esc_attr($type) . '">';
            if ($type === 'checkbox') {
                $html .= '<label><input type="checkbox" name="' . esc_attr($name) . '" value="1"' . ($required ? ' required' : '') . '> ' . esc_html($label) . '</label>';
            } elseif ($key === 'venue' && $type === 'text') {
                $html .= '<label for="wpie-event-venue">' . esc_html($label) . ($required ? ' *' : '') . '</label>';
                $html .= '<div class="wpie-venue-control"><input id="wpie-event-venue" name="' . esc_attr($name) . '" type="text" maxlength="255" autocomplete="off" list="wpie-venue-suggestions"' . ($required ? ' required' : '') . '><datalist id="wpie-venue-suggestions"></datalist><button type="button" class="wpie-venue-save-toggle" aria-expanded="false">Salvar local</button></div>';
                $html .= '<div class="wpie-venue-save-panel" hidden><label for="wpie-venue-address">Endereço do local</label><input id="wpie-venue-address" type="text" maxlength="255" placeholder="Endereço completo do local"><button type="button" class="wpie-venue-save">Salvar no banco de locais</button><p class="wpie-venue-feedback" role="status" aria-live="polite"></p></div>';
            } elseif ($key === 'address' && $type === 'text') {
                $html .= '<div class="wpie-address-picker"><label for="wpie-event-address">' . esc_html($label) . ($required ? ' *' : '') . '</label>';
                $html .= '<div class="wpie-address-control"><input id="wpie-event-address" name="' . esc_attr($name) . '" type="text" maxlength="255"' . ($required ? ' required' : '') . ' autocomplete="street-address" value=""><button type="button" class="wpie-map-open" aria-label="Selecionar endereço no mapa" title="Selecionar endereço no mapa"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M20 10c0 5-8 12-8 12S4 15 4 10a8 8 0 1 1 16 0Z"></path><circle cx="12" cy="10" r="2.5"></circle></svg><span>Mapa</span></button></div>';
                $html .= '<dialog class="wpie-map-dialog" aria-labelledby="wpie-map-title"><div class="wpie-map-dialog-inner"><h3 id="wpie-map-title">Selecione o endereço no mapa</h3><p class="wpie-map-instructions">Pesquise um endereço ou local, escolha um resultado ou clique diretamente no mapa.</p><div class="wpie-map-search" role="search"><label class="screen-reader-text" for="wpie-map-search-input">Consultar endereço ou local</label><input id="wpie-map-search-input" class="wpie-map-search-input" type="search" placeholder="Digite rua, número, bairro, cidade ou local..." autocomplete="off"><button type="button" class="button button-primary wpie-map-search-submit">Consultar</button></div><div class="wpie-map-results" role="listbox" aria-label="Resultados da consulta" hidden></div><div class="wpie-map-canvas" role="application" aria-label="Mapa interativo para selecionar endereço"></div><div class="wpie-map-dialog-actions"><div class="wpie-map-status" role="status">Clique no mapa para selecionar o endereço.</div><div class="wpie-map-buttons"><button type="button" class="button wpie-map-locate">Minha localização</button><button type="button" class="button wpie-map-close">Fechar mapa</button></div></div></div></dialog></div>';
            } else {
                $html .= '<label>' . esc_html($label) . ($required ? ' *' : '');
                if ($type === 'textarea') {
                    $html .= '<textarea name="' . esc_attr($name) . '" rows="5"' . ($required ? ' required' : '') . '></textarea>';
                } elseif ($type === 'select') {
                    $html .= '<select name="' . esc_attr($name) . '"' . ($required ? ' required' : '') . '><option value="">Selecione</option>';
                    $options = preg_split('/\\r?\\n/', (string) ($field['options'] ?? ''));
                    foreach ($options as $option) {
                        $option = trim($option);
                        if ($option !== '') $html .= '<option value="' . esc_attr($option) . '">' . esc_html($option) . '</option>';
                    }
                    $html .= '</select>';
                } else {
                    $accept = $type === 'file' ? ' accept="image/jpeg,image/png,image/webp"' : '';
                    $max = in_array($type, ['text','email','tel','url'], true) ? ' maxlength="255"' : '';
                    $html .= '<input name="' . esc_attr($name) . '" type="' . esc_attr($type) . '"' . $accept . $max . ($required ? ' required' : '') . '>';
                }
                $html .= '</label>';
            }
            $html .= '</div>';
        }
        $html .= '<p><button type="submit">' . esc_html__('Enviar evento para cadastro', 'wp-ingresso-evento') . '</button></p></form>';
        if ($collapsible) $html .= '</div></details>';
        elseif ($heading !== '' || $intro !== '') $html .= '</div>';
        return $html;
    }

    public function add_venue_meta_box(): void {
        add_meta_box('wpie_venue_address', __('Endereço do local', 'wp-ingresso-evento'), function($post) {
            wp_nonce_field('wpie_save_venue_meta', 'wpie_venue_meta_nonce');
            echo '<p><label for="wpie_venue_address_field">' . esc_html__('Endereço completo', 'wp-ingresso-evento') . '</label></p>';
            echo '<input class="widefat" id="wpie_venue_address_field" name="wpie_venue_address" value="' . esc_attr($post->post_content) . '" />';
        }, 'wpie_venue', 'normal', 'high');
    }
    public function save_venue_meta(int $post_id, $post): void {
        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) return;
        if (!isset($_POST['wpie_venue_meta_nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['wpie_venue_meta_nonce'])), 'wpie_save_venue_meta')) return;
        if (!current_user_can('edit_post', $post_id)) return;
        $address = isset($_POST['wpie_venue_address']) ? sanitize_text_field(wp_unslash($_POST['wpie_venue_address'])) : '';
        remove_action('save_post_wpie_venue', [$this, 'save_venue_meta'], 10);
        wp_update_post(['ID' => $post_id, 'post_content' => $address]);
        add_action('save_post_wpie_venue', [$this, 'save_venue_meta'], 10, 2);
    }
    private function venue_request_allowed(string $scope, int $limit): bool {
        $ip = isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])) : 'unknown';
        $key = 'wpie_venue_' . $scope . '_' . hash('sha256', $ip);
        $count = (int) get_transient($key);
        if ($count >= $limit) return false;
        set_transient($key, $count + 1, HOUR_IN_SECONDS);
        return true;
    }
    public function ajax_venue_search(): void {
        check_ajax_referer('wpie_venue_directory', 'nonce');
        if (!$this->venue_request_allowed('search', 90)) wp_send_json_error(['message' => __('Muitas consultas. Tente novamente em alguns minutos.', 'wp-ingresso-evento')], 429);
        $term = isset($_REQUEST['term']) ? sanitize_text_field(wp_unslash($_REQUEST['term'])) : '';
        if (strlen($term) < 2) wp_send_json_success([]);
        $statuses = ['publish'];
        if (is_user_logged_in()) $statuses[] = 'pending';
        $query = new WP_Query(['post_type' => 'wpie_venue', 'post_status' => $statuses, 'posts_per_page' => 10, 's' => $term, 'orderby' => 'title', 'order' => 'ASC', 'no_found_rows' => true]);
        $items = [];
        foreach ($query->posts as $venue) {
            if ($venue->post_status === 'pending' && (int) $venue->post_author !== get_current_user_id()) continue;
            $items[] = ['name' => get_the_title($venue), 'address' => $venue->post_content];
        }
        wp_send_json_success($items);
    }
    public function ajax_venue_save(): void {
        check_ajax_referer('wpie_venue_directory', 'nonce');
        if (!$this->venue_request_allowed('save', 10)) wp_send_json_error(['message' => __('Limite de cadastros atingido. Tente novamente mais tarde.', 'wp-ingresso-evento')], 429);
        $name = isset($_POST['name']) ? sanitize_text_field(wp_unslash($_POST['name'])) : '';
        $address = isset($_POST['address']) ? sanitize_text_field(wp_unslash($_POST['address'])) : '';
        if (strlen($name) < 2 || strlen($address) < 5) wp_send_json_error(['message' => __('Informe o nome e o endereço completo do local.', 'wp-ingresso-evento')], 400);
        $existing = get_posts(['post_type' => 'wpie_venue', 'post_status' => ['publish','pending'], 'title' => $name, 'posts_per_page' => 20]);
        foreach ($existing as $venue) {
            if (strtolower(trim($venue->post_content)) === strtolower(trim($address))) wp_send_json_success(['message' => __('Este local já está cadastrado.', 'wp-ingresso-evento'), 'name' => get_the_title($venue), 'address' => $venue->post_content, 'existing' => true]);
        }
        $id = wp_insert_post(['post_type' => 'wpie_venue', 'post_status' => 'pending', 'post_title' => $name, 'post_content' => $address, 'post_author' => get_current_user_id()], true);
        if (is_wp_error($id)) wp_send_json_error(['message' => __('Não foi possível salvar o local.', 'wp-ingresso-evento')], 500);
        wp_send_json_success(['message' => __('Local salvo e enviado para aprovação. Após aprovado, ficará disponível para futuras pesquisas.', 'wp-ingresso-evento'), 'name' => $name, 'address' => $address]);
    }

    public function handle_event_submission(): void {
        if(!isset($_POST['wpie_nonce'])||!wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['wpie_nonce'])),'wpie_submit_event'))wp_die(esc_html__('Solicitação inválida.','wp-ingresso-evento'),403);
        $settings=get_option('wpie_settings',[]);
        if(empty($settings['submission_enabled'])||(isset($settings['form_enabled'])&&empty($settings['form_enabled'])))wp_die(esc_html__('Cadastro de eventos desabilitado.','wp-ingresso-evento'),403);
        $fields=$this->get_form_fields();$posted=isset($_POST['wpie_fields'])&&is_array($_POST['wpie_fields'])?wp_unslash($_POST['wpie_fields']):[];$values=[];$uploads=[];
        foreach($fields as $field){$key=$field['key'];$type=$field['type'];$required=!empty($field['required']);
            if($type==='file'){if(!empty($_FILES['wpie_fields']['name'][$key])){$file=['name'=>$_FILES['wpie_fields']['name'][$key],'type'=>$_FILES['wpie_fields']['type'][$key],'tmp_name'=>$_FILES['wpie_fields']['tmp_name'][$key],'error'=>$_FILES['wpie_fields']['error'][$key],'size'=>$_FILES['wpie_fields']['size'][$key]];$check=wp_check_filetype_and_ext($file['tmp_name'],$file['name']);if(!in_array($check['type']??'', ['image/jpeg','image/png','image/webp'],true)||$file['size']>8*1024*1024)wp_die(esc_html__('Envie JPG, PNG ou WEBP de até 8 MB.','wp-ingresso-evento'),400);$uploads[$key]=$file;}elseif($required)wp_die(esc_html__('Preencha todos os campos obrigatórios.','wp-ingresso-evento'),400);continue;}
            $v=$posted[$key]??'';if($type==='checkbox')$v=!empty($v)?'1':'';elseif($type==='textarea')$v=sanitize_textarea_field((string)$v);elseif($type==='email')$v=sanitize_email((string)$v);elseif($type==='url')$v=esc_url_raw((string)$v);else $v=sanitize_text_field((string)$v);
            if($required&&$v==='')wp_die(esc_html__('Preencha todos os campos obrigatórios.','wp-ingresso-evento'),400);
            if($type==='select'&&$v!==''&&!in_array($v,array_map('trim',preg_split('/\r?\n/',(string)($field['options']??''))),true))wp_die(esc_html__('Selecione uma opção válida.','wp-ingresso-evento'),400);
            if($type==='email'&&$v!==''&&!is_email($v))wp_die(esc_html__('Informe um e-mail válido.','wp-ingresso-evento'),400);
            if($type==='url'&&$v!==''&&!wp_http_validate_url($v))wp_die(esc_html__('Informe uma URL válida.','wp-ingresso-evento'),400);$values[$key]=$v;
        }
        $title=$values['event_title']??'';$description=$values['event_description']??'';$date=$values['event_date']??'';$time=$values['event_time']??'';$start=$date?($date.' '.($time?:'00:00')):'';$venue=$values['venue']??'';$email=$values['organizer_email']??'';
        if(!$title)wp_die(esc_html__('Informe o nome do evento.','wp-ingresso-evento'),400);
        $status=(($settings['submission_mode']??'review')==='publish')?'publish':'pending';
        $id=wp_insert_post(['post_type'=>'wpie_event','post_status'=>$status,'post_title'=>$title,'post_content'=>$description,'post_author'=>get_current_user_id()],true);
        if(is_wp_error($id))wp_die(esc_html($id->get_error_message()),500);
        update_post_meta($id,'_wpie_start_at',sanitize_text_field($start));update_post_meta($id,'_wpie_venue',$venue);update_post_meta($id,'_wpie_address',$values['address']??'');update_post_meta($id,'_wpie_organizer_email',$email);update_post_meta($id,'_wpie_submission_data',$values);update_post_meta($id,'_wpie_submission_schema',$fields);
        if(!empty($values['event_end_date']))update_post_meta($id,'_wpie_end_at',sanitize_text_field($values['event_end_date']));
        foreach($uploads as $key=>$file){require_once ABSPATH.'wp-admin/includes/file.php';$upload=wp_handle_upload($file,['test_form'=>false,'mimes'=>['jpg|jpeg'=>'image/jpeg','png'=>'image/png','webp'=>'image/webp']]);if(!empty($upload['error'])){wp_delete_post($id,true);wp_die(esc_html($upload['error']),400);}
            $attachment=wp_insert_attachment(['post_mime_type'=>$upload['type'],'post_title'=>sanitize_file_name($file['name']),'post_status'=>'inherit'],$upload['file'],$id);if(!is_wp_error($attachment)){require_once ABSPATH.'wp-admin/includes/image.php';wp_update_attachment_metadata($attachment,wp_generate_attachment_metadata($attachment,$upload['file']));update_post_meta($id,'_wpie_field_file_'.sanitize_key($key),$attachment);if($key==='event_image')set_post_thumbnail($id,$attachment);}}
        wp_safe_redirect(add_query_arg('wpie_submission','received',wp_get_referer()?:home_url('/')));exit;
    }
}
