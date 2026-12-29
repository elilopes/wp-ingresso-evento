<?php
if (!defined('ABSPATH')) { exit; }
$heading = sanitize_text_field($settings->heading ?? '');
$intro = sanitize_textarea_field($settings->intro ?? '');
echo '<div class="wpie-builder-form">';
if (($settings->show_heading ?? 'yes') === 'yes' && $heading !== '') {
    echo '<h2 class="wpie-builder-form-title">' . esc_html($heading) . '</h2>';
}
if ($intro !== '') {
    echo '<p class="wpie-builder-form-intro">' . esc_html($intro) . '</p>';
}
echo do_shortcode('[wpie_cadastro_evento]');
echo '</div>';
