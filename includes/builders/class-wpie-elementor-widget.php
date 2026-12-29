<?php
if (!defined('ABSPATH')) { exit; }
final class WPIE_Elementor_Form_Widget extends \Elementor\Widget_Base {
    public function get_name() { return 'wpie_event_submission_form'; }
    public function get_title() { return __('Cadastro de evento', 'wp-ingresso-evento'); }
    public function get_icon() { return 'eicon-form-horizontal'; }
    public function get_categories() { return ['general']; }
    public function get_keywords() { return ['evento', 'ingresso', 'cadastro', 'wpie']; }

    protected function register_controls() {
        $this->start_controls_section('wpie_content', ['label' => __('Formulário', 'wp-ingresso-evento')]);
        $this->add_control('heading', ['label' => __('Título', 'wp-ingresso-evento'), 'type' => \Elementor\Controls_Manager::TEXT, 'default' => '']);
        $this->add_control('intro', ['label' => __('Texto introdutório', 'wp-ingresso-evento'), 'type' => \Elementor\Controls_Manager::TEXTAREA, 'default' => '']);
        $this->add_control('show_heading', ['label' => __('Exibir título', 'wp-ingresso-evento'), 'type' => \Elementor\Controls_Manager::SWITCHER, 'default' => 'yes']);
        $this->add_control('show_form', ['label' => __('Exibir formulário completo', 'wp-ingresso-evento'), 'type' => \\Elementor\\Controls_Manager::SWITCHER, 'default' => 'yes']);
        $this->add_control('collapsible', ['label' => __('Formulário retrátil', 'wp-ingresso-evento'), 'type' => \\Elementor\\Controls_Manager::SWITCHER, 'default' => '']);
        $this->add_control('collapsed', ['label' => __('Iniciar recolhido', 'wp-ingresso-evento'), 'type' => \\Elementor\\Controls_Manager::SWITCHER, 'default' => '']);
        $this->end_controls_section();
    }

    protected function render() {
        $settings = $this->get_settings_for_display();
        $shortcode = sprintf('[wpie_cadastro_evento heading="%s" intro="%s" show_heading="%s" show_form="%s" collapsible="%s" collapsed="%s"]',
            esc_attr(sanitize_text_field($settings['heading'] ?? '')),
            esc_attr(sanitize_textarea_field($settings['intro'] ?? '')),
            ($settings['show_heading'] ?? 'yes') === 'yes' ? 'yes' : 'no',
            ($settings['show_form'] ?? 'yes') === 'yes' ? 'yes' : 'no',
            ($settings['collapsible'] ?? '') === 'yes' ? 'yes' : 'no',
            ($settings['collapsed'] ?? '') === 'yes' ? 'yes' : 'no'
        );
        echo do_shortcode($shortcode);
    }
}
