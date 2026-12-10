<?php
if (! defined('ABSPATH')) exit;
get_header();
?>

<div class="shop-container">
    <div class="shop-header">
        <h1>Our Shop</h1>
        <p style="color: #666; font-size: 1.1rem;">Discover our carefully selected products</p>
    </div>

    <a href="#" class="add-product-btn" onclick="alert('Product management needs to be configured.'); return false;">+ Add a Product</a>

    <div class="shop-grid" id="productsGrid">
        <!-- Sample products (edit these details) -->
        <div class="product-card">
            <div class="product-image">
                <span>Product image</span>
            </div>
            <div class="product-info">
                <h3 class="product-name">Product Name 1</h3>
                <p class="product-description">A short product description. Edit this text to describe your offer.</p>
                <div class="product-price">₱29.99</div>
                <div class="product-actions">
                    <button class="product-edit" onclick="alert('Edit product'); ">✏️ Edit</button>
                    <button class="product-delete" onclick="if(confirm('Delete this product?')) this.closest('.product-card').remove();">🗑️ Delete</button>
                </div>
            </div>
        </div>

        <div class="product-card">
            <div class="product-image">
                <span>Product image</span>
            </div>
            <div class="product-info">
                <h3 class="product-name">Product Name 2</h3>
                <p class="product-description">A short product description. Edit this text to describe your offer.</p>
                <div class="product-price">₱49.99</div>
                <div class="product-actions">
                    <button class="product-edit" onclick="alert('Edit product'); ">✏️ Edit</button>
                    <button class="product-delete" onclick="if(confirm('Delete this product?')) this.closest('.product-card').remove();">🗑️ Delete</button>
                </div>
            </div>
        </div>

        <div class="product-card">
            <div class="product-image">
                <span>Product image</span>
            </div>
            <div class="product-info">
                <h3 class="product-name">Product Name 3</h3>
                <p class="product-description">A short product description. Edit this text to describe your offer.</p>
                <div class="product-price">₱39.99</div>
                <div class="product-actions">
                    <button class="product-edit" onclick="alert('Edit product'); ">✏️ Edit</button>
                    <button class="product-delete" onclick="if(confirm('Delete this product?')) this.closest('.product-card').remove();">🗑️ Delete</button>
                </div>
            </div>
        </div>

        <div class="product-card">
            <div class="product-image">
                <span>Product image</span>
            </div>
            <div class="product-info">
                <h3 class="product-name">Product Name 4</h3>
                <p class="product-description">A short product description. Edit this text to describe your offer.</p>
                <div class="product-price">₱59.99</div>
                <div class="product-actions">
                    <button class="product-edit" onclick="alert('Edit product'); ">✏️ Edit</button>
                    <button class="product-delete" onclick="if(confirm('Delete this product?')) this.closest('.product-card').remove();">🗑️ Delete</button>
                </div>
            </div>
        </div>

        <div class="product-card">
            <div class="product-image">
                <span>Product image</span>
            </div>
            <div class="product-info">
                <h3 class="product-name">Product Name 5</h3>
                <p class="product-description">A short product description. Edit this text to describe your offer.</p>
                <div class="product-price">₱34.99</div>
                <div class="product-actions">
                    <button class="product-edit" onclick="alert('Edit product'); ">✏️ Edit</button>
                    <button class="product-delete" onclick="if(confirm('Delete this product?')) this.closest('.product-card').remove();">🗑️ Delete</button>
                </div>
            </div>
        </div>

        <div class="product-card">
            <div class="product-image">
                <span>Product image</span>
            </div>
            <div class="product-info">
                <h3 class="product-name">Product Name 6</h3>
                <p class="product-description">A short product description. Edit this text to describe your offer.</p>
                <div class="product-price">₱44.99</div>
                <div class="product-actions">
                    <button class="product-edit" onclick="alert('Edit product'); ">✏️ Edit</button>
                    <button class="product-delete" onclick="if(confirm('Delete this product?')) this.closest('.product-card').remove();">🗑️ Delete</button>
                </div>
            </div>
        </div>
    </div>
</div>

<?php get_footer(); ?>