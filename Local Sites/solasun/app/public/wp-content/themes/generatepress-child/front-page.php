<?php
if (! defined('ABSPATH')) exit;
$shop_url = solasun_get_shop_url();
get_header();
?>

<!-- Hero Section -->
<section class="home-hero">
    <div style="padding: 2rem 0;">
        <h1>Bienvenue chez SolaSun</h1>
        <p>Découvrez nos produits et services exceptionnels</p>
        <a href="<?php echo esc_url($shop_url); ?>" class="cta-button">Visiter la boutique</a>
    </div>
</section>

<!-- Features Section -->
<section class="home-section" style="background: #f9f9f9;">
    <h2>Pourquoi nous choisir ?</h2>
    <div class="features-grid">
        <div class="feature-card">
            <h3>🌟 Qualité Premium</h3>
            <p>Tous nos produits sont sélectionnés pour leur qualité exceptionnelle et leur durabilité.</p>
        </div>
        <div class="feature-card">
            <h3>💎 Prix Compétitifs</h3>
            <p>Nous vous proposons les meilleurs prix du marché sans compromis sur la qualité.</p>
        </div>
        <div class="feature-card">
            <h3>🚚 Livraison Rapide</h3>
            <p>Recevez vos commandes rapidement et en toute sécurité dans les zones desservies.</p>
        </div>
    </div>
</section>

<!-- Call to Action -->
<section class="home-section" style="text-align: center; background: linear-gradient(135deg, rgba(245, 183, 0, 0.1) 0%, rgba(0, 168, 168, 0.1) 100%);">
    <h2>Prêt à commencer ?</h2>
    <p style="font-size: 1.1rem; color: #666; margin-bottom: 2rem;">Explorez notre collection complète et trouvez exactement ce qu'il vous faut.</p>
    <a href="<?php echo esc_url($shop_url); ?>" class="cta-button">Parcourir nos produits</a>
</section>

<?php get_footer(); ?>