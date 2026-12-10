<?php
if (! defined('ABSPATH')) exit;

function solasun_get_shop_url() {
    if (function_exists('wc_get_page_permalink')) {
        $shop_url = wc_get_page_permalink('shop');

        if ($shop_url) {
            return $shop_url;
        }
    }

    return home_url('/shop/');
}

function solasun_get_cart_url() {
    if (function_exists('wc_get_cart_url')) {
        return wc_get_cart_url();
    }

    return home_url('/cart/');
}

function solasun_get_cart_count_markup($id) {
    $count = function_exists('WC') && WC()->cart
        ? WC()->cart->get_cart_contents_count()
        : 0;

    return sprintf(
        '<span class="solasun-cart-count" id="%1$s" aria-hidden="true">%2$s</span>',
        esc_attr($id),
        $count > 0 ? esc_html((string) $count) : ''
    );
}

add_filter('woocommerce_add_to_cart_fragments', function ($fragments) {
    $fragments['#solasun-header-cart-count'] = solasun_get_cart_count_markup('solasun-header-cart-count');
    $fragments['#solasun-menu-cart-count'] = solasun_get_cart_count_markup('solasun-menu-cart-count');

    return $fragments;
});

/**
 * Enqueue styles & scripts SolaSun
 */
add_action('wp_enqueue_scripts', function () {

    wp_enqueue_style(
        'gp-parent-style',
        get_template_directory_uri() . '/style.css'
    );

    wp_enqueue_style(
        'solasun-style',
        get_stylesheet_directory_uri() . '/style.css',
        array('gp-parent-style'),
        filemtime(get_stylesheet_directory() . '/style.css')
    );

    wp_enqueue_script(
        'solasun-animations',
        get_stylesheet_directory_uri() . '/assets/js/animations.js',
        array(),
        filemtime(get_stylesheet_directory() . '/assets/js/animations.js'),
        true
    );

    wp_enqueue_script(
        'solasun-burger',
        get_stylesheet_directory_uri() . '/assets/js/burger.js',
        array(),
        filemtime(get_stylesheet_directory() . '/assets/js/burger.js'),
        true
    );

    if (function_exists('WC')) {
        wp_enqueue_script('wc-cart-fragments');

        if (function_exists('is_cart') && is_cart()) {
            wp_enqueue_script(
                'solasun-cart-count',
                get_stylesheet_directory_uri() . '/assets/js/cart-count.js',
                array('wc-cart-fragments'),
                filemtime(get_stylesheet_directory() . '/assets/js/cart-count.js'),
                true
            );
        }
    }
});


/**
 * Remplacer le header GeneratePress par ton header custom
 */
add_action('after_setup_theme', function () {

    // Désactiver le header du parent
    remove_action('generate_header', 'generate_construct_header');

    // Injecter ton header custom juste après <body>
    add_action('wp_body_open', function () {
        require get_stylesheet_directory() . '/inc/structure/header.php';
    });
});
