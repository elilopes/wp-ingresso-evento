<?php
if (!defined('ABSPATH')) { exit; }
final class WPIE_Elementor_Form_Widget extends \\Elementor\\Widget_Base {
    public function get_name() { return 'wpie_event_submission_form'; }
    public function get_title() { return __('Cadastro de evento', 'wp-ingresso-evento'); }
    public function get_icon() { return 'eicon-form-horizontal'; }
    public function get_categories() { return ['general']; }
    public function get_keywords() { return ['evento', 'ingresso', 'cadastro', 'wpie']; }

    protected function register_controls() {
        $this->start_controls_section('wpie_content', ['label' => __('Formulário', 'wp-ingresso-evento')]);
        $this->add_control('heading', ['label' => __('Título', 'wp-ingresso-evento'), 'type' => \\Elementor\\Controls_Manager::TEXT, 'default' => '']);
        $this->add_control('intro', ['label' => __('Texto introdutório', 'wp-ingresso-evento'), 'type' => \\Elementor\\Controls_Manager::TEXTAREA, 'default' => '']);
        $this->add_control('show_heading', ['label' => __('Exibir título', 'wp-ingresso-evento'), 'type' => \\Elementor\\Controls_Manager::SWITCHER, 'default' => 'yes']);
        $this->end_controls_section();
    }

    protected function render() {
        $settings = $this->get_settings_for_display();
        echo '<div class="wpie-builder-form">';
        if (($settings['show_heading'] ?? 'yes') === 'yes' && !empty($settings['heading'])) {
            echo '<h2 class="wpie-builder-form-title">' . esc_html($settings['heading']) . '</h2>';
        }
        if (!empty($settings['intro'])) {
            echo '<p class="wpie-builder-form-intro">' . esc_html($settings['intro']) . '</p>';
        }
        echo do_shortcode('[wpie_cadastro_evento]');
        echo '</div>';
    }
}
