<?php

/**
 * Enqueue styles & scripts SolaSun
 */

add_action('wp_enqueue_scripts', function () {

    // Charger le style du parent GeneratePress
    wp_enqueue_style(
        'gp-parent-style',
        get_template_directory_uri() . '/style.css'
    );

    // Charger le style du thème enfant
    wp_enqueue_style(
        'solasun-style',
        get_stylesheet_directory_uri() . '/style.css',
        array('gp-parent-style')
    );

    // Charger le script du menu burger
    wp_enqueue_script(
        'solasun-burger',
        get_stylesheet_directory_uri() . '/assets/js/burger.js',
        array(),
        null,
        true
    );
});
