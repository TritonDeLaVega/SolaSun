<?php
if (! defined('ABSPATH')) exit;
get_header();
?>

<div class="shop-container">
    <div class="shop-header">
        <h1>Notre Boutique</h1>
        <p style="color: #666; font-size: 1.1rem;">Découvrez nos produits sélectionnés avec soin</p>
    </div>

    <a href="#" class="add-product-btn" onclick="alert('Fonction d\'ajout de produits à configurer'); return false;">+ Ajouter un produit</a>

    <div class="shop-grid" id="productsGrid">
        <!-- Exemple de produits (à éditer) -->
        <div class="product-card">
            <div class="product-image">
                <span>Image du produit</span>
            </div>
            <div class="product-info">
                <h3 class="product-name">Nom du produit 1</h3>
                <p class="product-description">Description courte de votre produit. Modifiez ce texte pour présenter vos offres.</p>
                <div class="product-price">29,99€</div>
                <div class="product-actions">
                    <button class="product-edit" onclick="alert('Édition du produit'); ">✏️ Éditer</button>
                    <button class="product-delete" onclick="if(confirm('Supprimer ?')) this.closest('.product-card').remove();">🗑️ Supprimer</button>
                </div>
            </div>
        </div>

        <div class="product-card">
            <div class="product-image">
                <span>Image du produit</span>
            </div>
            <div class="product-info">
                <h3 class="product-name">Nom du produit 2</h3>
                <p class="product-description">Description courte de votre produit. Modifiez ce texte pour présenter vos offres.</p>
                <div class="product-price">49,99€</div>
                <div class="product-actions">
                    <button class="product-edit" onclick="alert('Édition du produit'); ">✏️ Éditer</button>
                    <button class="product-delete" onclick="if(confirm('Supprimer ?')) this.closest('.product-card').remove();">🗑️ Supprimer</button>
                </div>
            </div>
        </div>

        <div class="product-card">
            <div class="product-image">
                <span>Image du produit</span>
            </div>
            <div class="product-info">
                <h3 class="product-name">Nom du produit 3</h3>
                <p class="product-description">Description courte de votre produit. Modifiez ce texte pour présenter vos offres.</p>
                <div class="product-price">39,99€</div>
                <div class="product-actions">
                    <button class="product-edit" onclick="alert('Édition du produit'); ">✏️ Éditer</button>
                    <button class="product-delete" onclick="if(confirm('Supprimer ?')) this.closest('.product-card').remove();">🗑️ Supprimer</button>
                </div>
            </div>
        </div>

        <div class="product-card">
            <div class="product-image">
                <span>Image du produit</span>
            </div>
            <div class="product-info">
                <h3 class="product-name">Nom du produit 4</h3>
                <p class="product-description">Description courte de votre produit. Modifiez ce texte pour présenter vos offres.</p>
                <div class="product-price">59,99€</div>
                <div class="product-actions">
                    <button class="product-edit" onclick="alert('Édition du produit'); ">✏️ Éditer</button>
                    <button class="product-delete" onclick="if(confirm('Supprimer ?')) this.closest('.product-card').remove();">🗑️ Supprimer</button>
                </div>
            </div>
        </div>

        <div class="product-card">
            <div class="product-image">
                <span>Image du produit</span>
            </div>
            <div class="product-info">
                <h3 class="product-name">Nom du produit 5</h3>
                <p class="product-description">Description courte de votre produit. Modifiez ce texte pour présenter vos offres.</p>
                <div class="product-price">34,99€</div>
                <div class="product-actions">
                    <button class="product-edit" onclick="alert('Édition du produit'); ">✏️ Éditer</button>
                    <button class="product-delete" onclick="if(confirm('Supprimer ?')) this.closest('.product-card').remove();">🗑️ Supprimer</button>
                </div>
            </div>
        </div>

        <div class="product-card">
            <div class="product-image">
                <span>Image du produit</span>
            </div>
            <div class="product-info">
                <h3 class="product-name">Nom du produit 6</h3>
                <p class="product-description">Description courte de votre produit. Modifiez ce texte pour présenter vos offres.</p>
                <div class="product-price">44,99€</div>
                <div class="product-actions">
                    <button class="product-edit" onclick="alert('Édition du produit'); ">✏️ Éditer</button>
                    <button class="product-delete" onclick="if(confirm('Supprimer ?')) this.closest('.product-card').remove();">🗑️ Supprimer</button>
                </div>
            </div>
        </div>
    </div>
</div>

<?php get_footer(); ?>