<?php
if (!defined('ABSPATH')) { exit; }
class WPIE_Divi_Form_Module extends ET_Builder_Module {
    public $slug = 'wpie_event_submission_form';
    public $vb_support = 'on';

    public function init() {
        $this->name = __('Cadastro de evento', 'wp-ingresso-evento');
        $this->icon = 'd';
    }

    public function get_fields() {
        return [
            'heading' => ['label' => __('Título', 'wp-ingresso-evento'), 'type' => 'text', 'toggle_slug' => 'main_content'],
            'intro' => ['label' => __('Texto introdutório', 'wp-ingresso-evento'), 'type' => 'textarea', 'toggle_slug' => 'main_content'],
            'show_heading' => ['label' => __('Exibir título', 'wp-ingresso-evento'), 'type' => 'yes_no_button', 'options' => ['on' => __('Sim', 'wp-ingresso-evento'), 'off' => __('Não', 'wp-ingresso-evento')], 'default' => 'on', 'toggle_slug' => 'main_content'],
        ];
    }

    public function render($attrs, $content = null, $render_slug = '') {
        $heading = sanitize_text_field($this->props['heading'] ?? '');
        $intro = sanitize_textarea_field($this->props['intro'] ?? '');
        $html = '<div class="wpie-builder-form">';
        if (($this->props['show_heading'] ?? 'on') === 'on' && $heading !== '') {
            $html .= '<h2 class="wpie-builder-form-title">' . esc_html($heading) . '</h2>';
        }
        if ($intro !== '') {
            $html .= '<p class="wpie-builder-form-intro">' . esc_html($intro) . '</p>';
        }
        $html .= do_shortcode('[wpie_cadastro_evento]') . '</div>';
        return $html;
    }
}
