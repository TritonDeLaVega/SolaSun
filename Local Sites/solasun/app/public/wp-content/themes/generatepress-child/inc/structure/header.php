<?php
if (! defined('ABSPATH')) exit;
?>

<header class="site-header">
    <div class="site-logo">
        <a href="<?php echo esc_url(home_url('/')); ?>">
            <img src="<?php echo get_stylesheet_directory_uri(); ?>/SolaSunLogo.png" alt="SolaSun">
        </a>
    </div>

    <div class="site-header-actions">
        <a class="header-cart-link" href="<?php echo esc_url(solasun_get_cart_url()); ?>" aria-label="<?php esc_attr_e('View your cart', 'generatepress-child'); ?>">
            <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false">
                <path d="M3 3h2l2.2 11.1a2 2 0 0 0 2 1.6h8.9a2 2 0 0 0 1.9-1.4L22 8H6" />
                <circle cx="10" cy="20" r="1.4" />
                <circle cx="18" cy="20" r="1.4" />
            </svg>
            <?php echo solasun_get_cart_count_markup('solasun-header-cart-count'); ?>
        </a>

        <button class="burger" aria-expanded="false" aria-label="<?php esc_attr_e('Open menu', 'generatepress-child'); ?>">
            <span></span>
            <span></span>
            <span></span>
        </button>
    </div>
</header>

<nav class="main-nav" aria-hidden="true">
    <a href="/">Home</a>
    <a href="<?php echo esc_url(solasun_get_rentals_url()); ?>">Rentals</a>
    <a href="<?php echo esc_url(solasun_get_shop_url()); ?>">Shop</a>
    <a class="main-nav-cart" href="<?php echo esc_url(solasun_get_cart_url()); ?>">
        <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false">
            <path d="M3 3h2l2.2 11.1a2 2 0 0 0 2 1.6h8.9a2 2 0 0 0 1.9-1.4L22 8H6" />
            <circle cx="10" cy="20" r="1.4" />
            <circle cx="18" cy="20" r="1.4" />
        </svg>
        <?php esc_html_e('Cart', 'generatepress-child'); ?>
        <?php echo solasun_get_cart_count_markup('solasun-menu-cart-count'); ?>
    </a>
    <a href="#">Contact</a>
</nav>