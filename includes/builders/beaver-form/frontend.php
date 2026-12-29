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
$shortcode = sprintf('[wpie_cadastro_evento heading="%s" intro="%s" show_heading="%s" show_form="%s" collapsible="%s" collapsed="%s"]', esc_attr($heading), esc_attr($intro), ($settings->show_heading ?? 'yes') === 'yes' ? 'yes' : 'no', ($settings->show_form ?? 'yes') === 'yes' ? 'yes' : 'no', ($settings->collapsible ?? 'no') === 'yes' ? 'yes' : 'no', ($settings->collapsed ?? 'no') === 'yes' ? 'yes' : 'no');
echo do_shortcode($shortcode);
echo '</div>';
