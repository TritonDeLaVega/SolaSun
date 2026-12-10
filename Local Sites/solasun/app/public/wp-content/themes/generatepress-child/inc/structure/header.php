<?php
if (! defined('ABSPATH')) exit;
?>

<header class="site-header">
    <div class="site-logo">
        <a href="<?php echo esc_url(home_url('/')); ?>">
            <img src="<?php echo get_stylesheet_directory_uri(); ?>/SolaSunLogo.png" alt="SolaSun">
        </a>
    </div>

    <button class="burger" aria-expanded="false">
        <span></span>
        <span></span>
        <span></span>
    </button>
</header>

<nav class="main-nav" aria-hidden="true">
    <a href="/">Accueil</a>
    <a href="#">Locations</a>
    <a href="<?php echo esc_url(solasun_get_shop_url()); ?>">Achats</a>
    <a href="#">Contact</a>
</nav>