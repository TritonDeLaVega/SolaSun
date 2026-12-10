<?php
/**
 * Custom SolaSun product archive.
 */

defined('ABSPATH') || exit;

get_header('shop');
$is_rentals_archive = is_product_category('rentals');
?>

<main class="solasun-shop" id="main">
    <header class="solasun-shop-hero">
        <p class="solasun-shop-eyebrow">
            <?php
            if ($is_rentals_archive) {
                esc_html_e('SolaSun Rentals', 'generatepress-child');
            } else {
                esc_html_e('SolaSun Marketplace', 'generatepress-child');
            }
            ?>
        </p>
        <h1><?php woocommerce_page_title(); ?></h1>
        <p class="solasun-shop-intro">
            <?php
            if ($is_rentals_archive) {
                esc_html_e('Explore our available properties and vehicles for rent.', 'generatepress-child');
            } else {
                esc_html_e('Discover quality products selected for everyday life.', 'generatepress-child');
            }
            ?>
        </p>
    </header>

    <section class="solasun-shop-content" aria-label="<?php esc_attr_e('Product catalogue', 'generatepress-child'); ?>">
        <?php do_action('woocommerce_output_all_notices'); ?>

        <?php if (woocommerce_product_loop()) : ?>
            <div class="solasun-shop-toolbar">
                <?php woocommerce_result_count(); ?>
                <?php woocommerce_catalog_ordering(); ?>
            </div>

            <div class="solasun-product-grid">
                <?php
                if (wc_get_loop_prop('total')) {
                    while (have_posts()) {
                        the_post();
                        global $product;

                        $product_url = get_permalink();
                        $short_description = $product->get_short_description();
                        if (!$short_description) {
                            $short_description = wp_trim_words(wp_strip_all_tags($product->get_description()), 18);
                        }
                        ?>
                        <article <?php wc_product_class('solasun-product-card', $product); ?>>
                            <a class="solasun-product-media" href="<?php echo esc_url($product_url); ?>" aria-label="<?php echo esc_attr($product->get_name()); ?>">
                                <?php if ($product->is_on_sale()) : ?>
                                    <span class="solasun-product-badge"><?php esc_html_e('Sale', 'generatepress-child'); ?></span>
                                <?php endif; ?>
                                <?php echo $product->get_image('woocommerce_thumbnail', array('loading' => 'lazy')); ?>
                            </a>

                            <div class="solasun-product-body">
                                <h2 class="solasun-product-title">
                                    <a href="<?php echo esc_url($product_url); ?>">
                                        <?php echo esc_html($product->get_name()); ?>
                                    </a>
                                </h2>

                                <?php if ($short_description) : ?>
                                    <p class="solasun-product-description">
                                        <?php echo esc_html(wp_trim_words(wp_strip_all_tags($short_description), 20)); ?>
                                    </p>
                                <?php endif; ?>

                                <div class="solasun-product-footer">
                                    <div class="solasun-product-price">
                                        <?php echo wp_kses_post($product->get_price_html()); ?>
                                    </div>
                                    <div class="solasun-product-action">
                                        <?php if (function_exists('solasun_rentals_is_product') && solasun_rentals_is_product($product->get_id())) : ?>
                                            <a class="button" href="<?php echo esc_url($product_url); ?>">
                                                <?php esc_html_e('Choose rental weeks', 'generatepress-child'); ?>
                                            </a>
                                        <?php else : ?>
                                            <?php woocommerce_template_loop_add_to_cart(); ?>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </div>
                        </article>
                        <?php
                    }
                }
                ?>
            </div>

            <?php woocommerce_pagination(); ?>
        <?php else : ?>
            <div class="solasun-shop-empty">
                <?php do_action('woocommerce_no_products_found'); ?>
            </div>
        <?php endif; ?>
    </section>
</main>

<?php
get_footer('shop');
