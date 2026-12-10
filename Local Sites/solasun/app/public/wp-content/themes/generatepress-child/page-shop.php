<?php
if (! defined('ABSPATH')) exit;
get_header();
?>

<div class="shop-container">
    <div class="shop-header">
        <h1><?php esc_html_e('Our Shop', 'generatepress-child'); ?></h1>
        <p style="color: #666; font-size: 1.1rem;"><?php esc_html_e('Discover our carefully selected rentals', 'generatepress-child'); ?></p>
    </div>

    <div class="shop-grid" id="productsGrid">
        <?php
        if (function_exists('wc_get_products')) {
            $products = wc_get_products(array(
                'status' => 'publish',
                'limit' => -1,
                'orderby' => 'menu_order title',
                'order' => 'ASC',
                'visible' => true,
            ));

            if ($products) {
                foreach ($products as $product) {
                    $product_url = get_permalink($product->get_id());
                    $thumbnail_id = $product->get_image_id();
                    $thumbnail = $thumbnail_id
                        ? wp_get_attachment_image_url($thumbnail_id, 'woocommerce_thumbnail')
                        : wc_placeholder_img_src('woocommerce_thumbnail');
                    ?>
                    <article class="product-card">
                        <a class="product-image" href="<?php echo esc_url($product_url); ?>">
                            <img src="<?php echo esc_url($thumbnail); ?>" alt="<?php echo esc_attr($product->get_name()); ?>">
                        </a>
                        <div class="product-info">
                            <h2 class="product-name">
                                <a href="<?php echo esc_url($product_url); ?>"><?php echo esc_html($product->get_name()); ?></a>
                            </h2>
                            <p class="product-description">
                                <?php echo esc_html(wp_trim_words(wp_strip_all_tags($product->get_short_description() ?: $product->get_description()), 24)); ?>
                            </p>
                            <div class="product-price"><?php echo wp_kses_post($product->get_price_html()); ?></div>
                            <div class="product-actions">
                                <a class="product-edit" href="<?php echo esc_url($product_url); ?>">
                                    <?php esc_html_e('View rental', 'generatepress-child'); ?>
                                </a>
                            </div>
                        </div>
                    </article>
                    <?php
                }
            } else {
                echo '<p>' . esc_html__('No rentals are available yet.', 'generatepress-child') . '</p>';
            }
        } else {
            echo '<p>' . esc_html__('WooCommerce is required to display rentals.', 'generatepress-child') . '</p>';
        }
        ?>
    </div>
</div>

<?php get_footer(); ?>