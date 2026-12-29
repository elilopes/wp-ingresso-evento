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
            'show_form' => ['label' => __('Exibir formulário completo', 'wp-ingresso-evento'), 'type' => 'yes_no_button', 'options' => ['on' => __('Sim', 'wp-ingresso-evento'), 'off' => __('Não', 'wp-ingresso-evento')], 'default' => 'on', 'toggle_slug' => 'main_content'],
            'collapsible' => ['label' => __('Formulário retrátil', 'wp-ingresso-evento'), 'type' => 'yes_no_button', 'options' => ['on' => __('Sim', 'wp-ingresso-evento'), 'off' => __('Não', 'wp-ingresso-evento')], 'default' => 'off', 'toggle_slug' => 'main_content'],
            'collapsed' => ['label' => __('Iniciar recolhido', 'wp-ingresso-evento'), 'type' => 'yes_no_button', 'options' => ['on' => __('Sim', 'wp-ingresso-evento'), 'off' => __('Não', 'wp-ingresso-evento')], 'default' => 'off', 'toggle_slug' => 'main_content'],
        ];
    }

    public function render($attrs, $content = null, $render_slug = '') {
        $shortcode = sprintf('[wpie_cadastro_evento heading="%s" intro="%s" show_heading="%s" show_form="%s" collapsible="%s" collapsed="%s"]',
            esc_attr(sanitize_text_field($this->props['heading'] ?? '')),
            esc_attr(sanitize_textarea_field($this->props['intro'] ?? '')),
            ($this->props['show_heading'] ?? 'on') === 'on' ? 'yes' : 'no',
            ($this->props['show_form'] ?? 'on') === 'on' ? 'yes' : 'no',
            ($this->props['collapsible'] ?? 'off') === 'on' ? 'yes' : 'no',
            ($this->props['collapsed'] ?? 'off') === 'on' ? 'yes' : 'no'
        );
        return do_shortcode($shortcode);
    }
}
