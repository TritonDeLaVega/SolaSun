<?php
if (! defined('ABSPATH')) exit;

require_once get_stylesheet_directory() . '/inc/rentals-booking.php';

function solasun_get_shop_url() {
    if (function_exists('wc_get_page_permalink')) {
        $shop_url = wc_get_page_permalink('shop');

        if ($shop_url) {
            return $shop_url;
        }
    }

    return home_url('/shop/');
}

function solasun_get_rentals_url() {
    $rentals_category = get_term_by('slug', 'rentals', 'product_cat');

    if ($rentals_category && ! is_wp_error($rentals_category)) {
        $rentals_url = get_term_link($rentals_category, 'product_cat');

        if (! is_wp_error($rentals_url)) {
            return $rentals_url;
        }
    }

    return solasun_get_shop_url();
}

add_action('init', function () {
    if (! taxonomy_exists('product_cat') || get_option('solasun_rentals_category_initialized')) {
        return;
    }

    $rentals_category = term_exists('rentals', 'product_cat');

    if (! $rentals_category) {
        $rentals_category = wp_insert_term(
            'Rentals',
            'product_cat',
            array(
                'slug' => 'rentals',
                'description' => 'Properties and vehicles available to rent.',
            )
        );
    }

    if (is_wp_error($rentals_category)) {
        error_log('SolaSun could not initialize the Rentals product category: ' . $rentals_category->get_error_message());
        return;
    }

    update_option('solasun_rentals_category_initialized', 1, false);
}, 20);

add_action('admin_menu', function () {
    add_submenu_page(
        'edit.php?post_type=product',
        __('Rentals', 'generatepress-child'),
        __('Rentals', 'generatepress-child'),
        'edit_products',
        'solasun-rentals',
        function () {
            wp_safe_redirect(admin_url('edit.php?post_type=product&product_cat=rentals'));
            exit;
        }
    );
}, 99);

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
