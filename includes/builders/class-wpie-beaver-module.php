<?php
if (!defined('ABSPATH')) { exit; }
class WPIE_Beaver_Form_Module extends FLBuilderModule {
    public function __construct() {
        parent::__construct([
            'name' => __('Cadastro de evento', 'wp-ingresso-evento'),
            'description' => __('Formulário de cadastro de eventos configurado no WP Ingresso Eventos.', 'wp-ingresso-evento'),
            'category' => __('WP Ingresso Eventos', 'wp-ingresso-evento'),
            'dir' => WPIE_PATH . 'includes/builders/beaver-form/',
            'url' => WPIE_URL . 'includes/builders/beaver-form/',
            'editor_export' => true,
            'enabled' => true,
        ]);
    }
}
