(() => {
  const menu = document.getElementById('azh-header-cart');
  if (!menu || menu.dataset.initialized) return;
  menu.dataset.initialized = 'true';
  const header = document.getElementById('azh-global-header');
  const toggle = menu.querySelector('summary');
  const badge = menu.querySelector('[data-cart-badge]');
  const panel = menu.querySelector('.azh-cart-menu__panel');
  const status = menu.querySelector('[data-cart-status]');
  const preview = menu.querySelector('[data-cart-preview]');
  const subtotal = menu.querySelector('[data-cart-subtotal]');
  const total = menu.querySelector('[data-cart-total]');
  const note = menu.querySelector('[data-cart-note]');
  const checkout = menu.querySelector('[data-cart-checkout]');
  const retry = menu.querySelector('[data-cart-retry]');
  const closeButton = menu.querySelector('[data-cart-close]');
  const money = new Intl.NumberFormat('en-US', { style: 'currency', currency: 'USD' });
  let controller;
  let generation = 0;

  function reset() {
    preview.replaceChildren();
    for (const element of [preview, subtotal, note, checkout, retry]) element.hidden = true;
    status.hidden = false;
  }

  function showCart(cart, authenticated) {
    badge.textContent = cart.quantity > 99 ? '99+' : String(cart.quantity);
    badge.hidden = cart.quantity === 0;
    toggle.setAttribute('aria-label', `Shopping cart${cart.quantity ? `, ${cart.quantity} item${cart.quantity === 1 ? '' : 's'}` : ''}`);
    status.textContent = cart.quantity ? `${cart.quantity} item${cart.quantity === 1 ? '' : 's'} in your cart` : 'Your cart is empty. Find something you love in the shop.';
    for (const item of cart.items) {
      const row = document.createElement('li');
      row.className = 'azh-cart-menu__item';
      const photo = document.createElement('span');
      photo.className = 'azh-cart-menu__image';
      photo.setAttribute('aria-hidden', 'true');
      photo.textContent = 'AZ';
      if (item.image?.src) {
        const source = new URL(item.image.src, location.href);
        if (source.origin === location.origin && ['http:', 'https:'].includes(source.protocol)) {
          const image = document.createElement('img');
          image.src = source.href;
          image.alt = '';
          image.addEventListener('error', () => photo.replaceChildren(document.createTextNode('AZ')), { once: true });
          photo.replaceChildren(image);
        }
      }
      const description = document.createElement('div');
      const link = document.createElement('a');
      const url = new URL(menu.dataset.productUrl, location.href);
      url.searchParams.set('id', item.productId);
      link.href = url.href;
      link.textContent = item.title;
      const price = document.createElement('p');
      price.textContent = item.available && Number.isSafeInteger(item.unitCents)
        ? `Qty ${item.quantity} · ${money.format(item.unitCents / 100)} each`
        : `Qty ${item.quantity} · Review availability in cart`;
      description.append(link, price);
      row.append(photo, description);
      preview.append(row);
    }
    preview.hidden = cart.items.length === 0;
    if (!cart.quantity) return;
    if (cart.needsReview || !Number.isSafeInteger(cart.subtotalCents)) {
      note.textContent = 'Open your cart to review availability and the current total.';
    } else {
      total.textContent = `${money.format(cart.subtotalCents / 100)} USD`;
      subtotal.hidden = false;
      note.textContent = 'Discounts, shipping and tax are reviewed in your cart.';
    }
    note.hidden = false;
    checkout.textContent = authenticated ? 'Checkout' : 'Sign in to checkout';
    checkout.href = authenticated ? menu.dataset.checkoutUrl : menu.dataset.signinUrl;
    checkout.hidden = false;
  }

  async function load() {
    controller?.abort();
    controller = new AbortController();
    const requestController = controller;
    const current = ++generation;
    reset();
    status.textContent = 'Loading your cart…';
    panel.setAttribute('aria-busy', 'true');
    // A slow connection must leave a working retry and full-cart link.
    const timeout = setTimeout(() => requestController.abort(), 12000);
    try {
      const response = await fetch(menu.dataset.summaryUrl, { credentials: 'same-origin', cache: 'no-store', signal: requestController.signal, headers: { Accept: 'application/json' } });
      if (!response.ok) throw new Error('Cart unavailable');
      const data = await response.json();
      if (!data.ok || !data.cart || !Array.isArray(data.cart.items) || !Number.isSafeInteger(data.cart.quantity) || data.cart.quantity < 0) throw new Error('Invalid cart');
      if (current !== generation || !menu.open) return;
      showCart(data.cart, data.authenticated === true);
    } catch {
      if (current !== generation || !menu.open) return;
      reset();
      status.textContent = 'Your cart could not be loaded. Try again or open the cart page.';
      retry.hidden = false;
    } finally {
      clearTimeout(timeout);
      if (current === generation) panel.removeAttribute('aria-busy');
    }
  }

  function close(restoreFocus = false) {
    menu.open = false;
    toggle.setAttribute('aria-expanded', 'false');
    ++generation;
    controller?.abort();
    reset();
    if (restoreFocus) toggle.focus();
  }

  closeButton.hidden = false;
  toggle.setAttribute('aria-expanded', String(menu.open));
  function syncOpenState() {
    toggle.setAttribute('aria-expanded', String(menu.open));
    if (!menu.open) { ++generation; controller?.abort(); reset(); return; }
    const account = document.getElementById('azh-account-menu');
    if (account) account.open = false;
    if (header.dataset.menuOpen === 'true') {
      header.dataset.menuOpen = 'false';
      header.querySelector('[aria-controls="azh-global-navigation"]')?.setAttribute('aria-expanded', 'false');
    }
    load();
  }
  menu.addEventListener('toggle', syncOpenState);
  closeButton.addEventListener('click', () => close(true));
  retry.addEventListener('click', load);
  document.addEventListener('click', event => { if (menu.open && !menu.contains(event.target)) close(); });
  document.addEventListener('keydown', event => {
    if (event.key === 'Escape' && menu.open) { event.preventDefault(); close(true); }
  });
  window.addEventListener('pageshow', event => { if (event.persisted && menu.open) load(); });
  window.addEventListener('focus', () => { if (menu.open) load(); });
  document.addEventListener('visibilitychange', () => { if (menu.open && !document.hidden) load(); });
  // Native details can be opened before this deferred script finishes loading.
  if (menu.open) syncOpenState();
})();
