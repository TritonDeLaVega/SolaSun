<?php
if (! defined('ABSPATH')) exit;
$shop_url = solasun_get_shop_url();
get_header();
?>

<!-- Hero Section -->
<section class="home-hero">
    <div style="padding: 2rem 0;">
        <h1>Welcome to SolaSun</h1>
        <p>Discover our products and services</p>
        <a href="<?php echo esc_url($shop_url); ?>" class="cta-button">Visit the Shop</a>
    </div>
</section>

<!-- Features Section -->
<section class="home-section" style="background: #f9f9f9;">
    <h2>Why Choose Us?</h2>
    <div class="features-grid">
        <div class="feature-card">
            <h3>🌟 Premium Quality</h3>
            <p>Every product is carefully selected for its quality and durability.</p>
        </div>
        <div class="feature-card">
            <h3>💎 Great Value</h3>
            <p>We offer great prices without compromising on quality.</p>
        </div>
        <div class="feature-card">
            <h3>🚚 Fast Delivery</h3>
            <p>Receive your orders quickly and safely in the areas we serve.</p>
        </div>
    </div>
</section>

<!-- Call to Action -->
<section class="home-section" style="text-align: center; background: linear-gradient(135deg, rgba(245, 183, 0, 0.1) 0%, rgba(0, 168, 168, 0.1) 100%);">
    <h2>Ready to Get Started?</h2>
    <p style="font-size: 1.1rem; color: #666; margin-bottom: 2rem;">Explore our collection and find exactly what you need.</p>
    <a href="<?php echo esc_url($shop_url); ?>" class="cta-button">Browse Our Products</a>
</section>

<?php get_footer(); ?>