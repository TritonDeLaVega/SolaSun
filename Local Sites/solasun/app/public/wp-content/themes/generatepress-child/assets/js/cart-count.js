document.addEventListener('DOMContentLoaded', () => {
  const container = document.querySelector('.entry-content');
  if (!container) return;

  let updateScheduled = false;

  const updateCartCount = () => {
    updateScheduled = false;

    const cart = container.querySelector('.wp-block-woocommerce-cart');
    if (!cart) return;
    if (cart.querySelector('.wc-block-cart-items__row[aria-label*="Loading"]')) return;

    const quantityInputs = cart.querySelectorAll('.wc-block-components-quantity-selector__input');
    let count = 0;

    if (quantityInputs.length) {
      quantityInputs.forEach((input) => {
        const quantity = Number.parseInt(input.value, 10);
        if (Number.isFinite(quantity) && quantity > 0) count += quantity;
      });
    } else {
      count = cart.querySelectorAll('.wc-block-cart-items__row[data-cart-item-key]').length;
    }

    [
      document.getElementById('solasun-header-cart-count'),
      document.getElementById('solasun-menu-cart-count'),
    ].filter(Boolean).forEach((element) => {
      const newCount = count > 0 ? String(count) : '';
      if (element.textContent !== newCount) element.textContent = newCount;
    });
  };

  const scheduleUpdate = () => {
    if (updateScheduled) return;
    updateScheduled = true;
    window.requestAnimationFrame(updateCartCount);
  };

  new MutationObserver(scheduleUpdate).observe(container, {
    attributes: true,
    attributeFilter: ['aria-label', 'value'],
    childList: true,
    subtree: true,
  });

  container.addEventListener('input', scheduleUpdate);
  container.addEventListener('change', scheduleUpdate);
  container.addEventListener('click', scheduleUpdate);

  if (window.jQuery) {
    window.jQuery(document.body).on('wc_fragments_loaded wc_fragments_refreshed', scheduleUpdate);
  }

  updateCartCount();
});
