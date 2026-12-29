<?php
if (!defined('ABSPATH')) { exit; }

/**
 * Editor integrations. All editors render the same server-side form and schema,
 * so submissions, validation, uploads, nonce and map behavior stay centralized.
 */
final class WPIE_Editor_Integrations {
    public function __construct() {
        add_action('init', [$this, 'register_gutenberg_block']);
        add_action('elementor/widgets/register', [$this, 'register_elementor_widget']);
        add_action('init', [$this, 'register_beaver_builder_module'], 20);
        add_action('et_builder_ready', [$this, 'register_divi_module']);
    }

    public function register_gutenberg_block(): void {
        wp_register_script(
            'wpie-gutenberg-form',
            WPIE_URL . 'assets/js/gutenberg-form-block.js',
            ['wp-blocks', 'wp-element', 'wp-components', 'wp-block-editor', 'wp-i18n', 'wp-server-side-render'],
            WPIE_VERSION,
            true
        );
        register_block_type('wpie/cadastro-evento', [
            'api_version' => 3,
            'title' => __('Formulário de cadastro de evento', 'wp-ingresso-evento'),
            'description' => __('Insere o formulário configurado em Eventos → Configurações.', 'wp-ingresso-evento'),
            'category' => 'widgets',
            'icon' => 'tickets-alt',
            'editor_script' => 'wpie-gutenberg-form',
            'attributes' => [
                'heading' => ['type' => 'string', 'default' => ''],
                'intro' => ['type' => 'string', 'default' => ''],
                'showHeading' => ['type' => 'boolean', 'default' => true],
                'showForm' => ['type' => 'boolean', 'default' => true],
                'collapsible' => ['type' => 'boolean', 'default' => false],
                'collapsed' => ['type' => 'boolean', 'default' => false],
            ],
            'render_callback' => [$this, 'render_builder_form'],
            'supports' => ['html' => false, 'align' => ['wide', 'full']],
        ]);
    }

    public function render_builder_form(array $attributes = []): string {
        $shortcode = sprintf('[wpie_cadastro_evento heading="%s" intro="%s" show_heading="%s" show_form="%s" collapsible="%s" collapsed="%s"]',
            esc_attr(sanitize_text_field($attributes['heading'] ?? '')),
            esc_attr(sanitize_textarea_field($attributes['intro'] ?? '')),
            !array_key_exists('showHeading', $attributes) || !empty($attributes['showHeading']) ? 'yes' : 'no',
            !array_key_exists('showForm', $attributes) || !empty($attributes['showForm']) ? 'yes' : 'no',
            !empty($attributes['collapsible']) ? 'yes' : 'no',
            !empty($attributes['collapsed']) ? 'yes' : 'no'
        );
        return do_shortcode($shortcode);
    }

    public function register_elementor_widget($widgets_manager): void {
        if (!class_exists('\\Elementor\\Widget_Base')) { return; }
        require_once WPIE_PATH . 'includes/builders/class-wpie-elementor-widget.php';
        $widgets_manager->register(new WPIE_Elementor_Form_Widget());
    }

    public function register_beaver_builder_module(): void {
        if (!class_exists('FLBuilder')) { return; }
        require_once WPIE_PATH . 'includes/builders/class-wpie-beaver-module.php';
        if (method_exists('FLBuilder', 'register_module')) {
            FLBuilder::register_module('WPIE_Beaver_Form_Module', [
                'general' => [
                    'title' => __('Conteúdo', 'wp-ingresso-evento'),
                    'sections' => [
                        'content' => [
                            'title' => __('Formulário de eventos', 'wp-ingresso-evento'),
                            'fields' => [
                                'heading' => ['type' => 'text', 'label' => __('Título', 'wp-ingresso-evento'), 'default' => ''],
                                'intro' => ['type' => 'textarea', 'label' => __('Texto introdutório', 'wp-ingresso-evento'), 'default' => ''],
                                'show_heading' => ['type' => 'select', 'label' => __('Exibir título', 'wp-ingresso-evento'), 'default' => 'yes', 'options' => ['yes' => __('Sim', 'wp-ingresso-evento'), 'no' => __('Não', 'wp-ingresso-evento')]],
                                'show_form' => ['type' => 'select', 'label' => __('Exibir formulário completo', 'wp-ingresso-evento'), 'default' => 'yes', 'options' => ['yes' => __('Sim', 'wp-ingresso-evento'), 'no' => __('Não', 'wp-ingresso-evento')]],
                                'collapsible' => ['type' => 'select', 'label' => __('Permitir recolher/expandir', 'wp-ingresso-evento'), 'default' => 'no', 'options' => ['yes' => __('Sim', 'wp-ingresso-evento'), 'no' => __('Não', 'wp-ingresso-evento')]],
                                'collapsed' => ['type' => 'select', 'label' => __('Iniciar recolhido', 'wp-ingresso-evento'), 'default' => 'no', 'options' => ['yes' => __('Sim', 'wp-ingresso-evento'), 'no' => __('Não', 'wp-ingresso-evento')]],
                            ],
                        ],
                    ],
                ],
            ]);
        }
    }

    public function register_divi_module(): void {
        if (!class_exists('ET_Builder_Module') || class_exists('WPIE_Divi_Form_Module')) { return; }
        require_once WPIE_PATH . 'includes/builders/class-wpie-divi-module.php';
        if (class_exists('WPIE_Divi_Form_Module')) {
            new WPIE_Divi_Form_Module();
        }
    }
}
