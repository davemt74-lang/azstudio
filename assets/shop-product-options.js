/** Progressive size/color choices; SKU identity remains server-validated. */
for (const form of document.querySelectorAll('[data-variant-picker]')) {
  const select = form.elements.variantId;
  const options = [...select.options].filter(option => option.value);
  if (!options.length) continue;
  const product = form.closest('[data-variant-product]');
  const quantity = form.elements.quantity, add = form.querySelector('[data-variant-add]');
  const status = form.querySelector('[data-variant-status]');
  const choices = form.querySelector('[data-variant-choices]');
  const price = product?.querySelector('[data-variant-price]');
  const sale = product?.querySelector('[data-variant-sale]');
  const checkout = product?.querySelector('[data-variant-checkout-link]');
  const galleryImage = product?.querySelector('#azh-shop-current-image');
  const autoBadge = product?.querySelector('[data-product-badge="automatic-sale"]');
  const initial = {price: price?.textContent, sale: sale?.innerHTML, photo: galleryImage?.getAttribute('src'), alt: galleryImage?.alt, badge: autoBadge?.textContent, href: checkout?.getAttribute('href')};
  const labels = dimension => [...new Set(options.map(option => option.dataset[dimension]))];
  let selectedSize = labels('size').length === 1 ? labels('size')[0] : null;
  let selectedColor = labels('color').length === 1 ? labels('color')[0] : null;
  let fromSelect = false;
  const money = cents => new Intl.NumberFormat('en-US', {style:'currency', currency:'USD'}).format(Number(cents) / 100);
  function setImage(src, alt) {
    if (!galleryImage || !src) return;
    galleryImage.src = src; galleryImage.alt = alt || '';
    for (const thumb of product.querySelectorAll('[data-gallery-src]')) thumb.setAttribute('aria-pressed', new URL(thumb.dataset.gallerySrc, document.baseURI).href === galleryImage.src ? 'true' : 'false');
  }
  function update() {
    const selected = options.find(option => option.dataset.size === selectedSize && option.dataset.color === selectedColor);
    select.value = selected?.value || '';
    const available = selected ? Number(selected.dataset.available) : 0;
    const ready = !!selected && available > 0;
    add.disabled = !ready; quantity.disabled = !ready;
    quantity.max = String(Math.max(1, Math.min(99, available || 99)));
    if (Number(quantity.value) > Number(quantity.max)) quantity.value = quantity.max;
    for (const button of choices.querySelectorAll('[data-variant-size]')) {
      const matches = options.filter(option => option.dataset.size === button.dataset.variantSize && (selectedColor === null || option.dataset.color === selectedColor));
      button.disabled = matches.length === 0;
      const sold = matches.length > 0 && matches.every(option => Number(option.dataset.available) === 0);
      button.classList.toggle('is-sold-out', sold);
      button.querySelector('[data-choice-stock]').textContent = sold ? 'Sold out' : (matches.length ? '' : 'Unavailable');
      button.setAttribute('aria-pressed', button.dataset.variantSize === selectedSize ? 'true' : 'false');
    }
    for (const button of choices.querySelectorAll('[data-variant-color]')) {
      const matches = options.filter(option => option.dataset.color === button.dataset.variantColor);
      const sold = matches.every(option => Number(option.dataset.available) === 0);
      button.classList.toggle('is-sold-out', sold);
      button.querySelector('[data-choice-stock]').textContent = sold ? 'Sold out' : '';
      button.setAttribute('aria-pressed', button.dataset.variantColor === selectedColor ? 'true' : 'false');
    }
    if (price) price.textContent = selected ? money(selected.dataset.cents) + ' USD' : initial.price;
    if (sale) {
      sale.replaceChildren();
      if (selected?.dataset.saleTitle) {
        const old = document.createElement('s'); old.textContent = 'Was ' + money(selected.dataset.regularCents);
        sale.append(old, document.createTextNode(' · ' + selected.dataset.saleTitle));
      } else if (!selected) sale.innerHTML = initial.sale;
    }
    if (autoBadge) {
      autoBadge.hidden = selected ? !selected.dataset.saleTitle : false;
      autoBadge.textContent = selected ? (product.dataset.saleBadgeMode === 'sale' ? 'On Sale' : selected.dataset.saving) : initial.badge;
    }
    if (selected) {
      status.textContent = (ready ? (selected.dataset.unlimited === '1' ? (selected.dataset.stockMode === 'made_to_order' ? 'Made to order' : 'Available') : (available <= 3 ? 'Only ' + available + ' left' : 'In stock')) : 'This option is sold out') + ' · SKU ' + selected.dataset.sku;
      setImage(selected.dataset.photo || initial.photo, selected.dataset.photo ? selected.dataset.photoAlt : initial.alt);
    } else { status.textContent = 'Choose a size and color to see its price and availability.'; setImage(initial.photo, initial.alt); }
    if (checkout) {
      const url = new URL(initial.href, document.baseURI);
      if (selected) url.searchParams.set('variantId', selected.value);
      url.searchParams.set('quantity', String(Math.max(1, Math.min(10, Number(quantity.value) || 1))));
      checkout.href = url.href; checkout.dataset.optionReady = ready ? '1' : '0';
      checkout.setAttribute('aria-disabled', ready && quantity.validity.valid && Number(quantity.value) <= 10 ? 'false' : 'true');
    }
    for (const input of product?.querySelectorAll('[data-wishlist-variant-input]') || []) {
      const next = selected?.value || '';
      if (input.value !== next) {
        const button=input.form.querySelector('button');button.classList.remove('is-saved');button.removeAttribute('aria-label');
        input.form.closest('[data-wishlist-save]').querySelector('[data-wishlist-status]').replaceChildren();
      }
      input.value = next;
    }
    for (const link of product?.querySelectorAll('[data-wishlist-signin]') || []) {
      const target = new URL('shop-product.php', document.baseURI); target.searchParams.set('id', form.elements.productId.value);
      if (selected) target.searchParams.set('variantId', selected.value);
      const login = new URL('login.php', document.baseURI); login.searchParams.set('return', target.pathname.split('/').pop() + target.search); link.href = login.href;
    }
    if (!fromSelect) { fromSelect = true; select.dispatchEvent(new Event('change', {bubbles:true})); fromSelect = false; }
  }
  for (const button of choices.querySelectorAll('[data-variant-size]')) button.addEventListener('click', () => { selectedSize = button.dataset.variantSize; update(); });
  for (const button of choices.querySelectorAll('[data-variant-color]')) button.addEventListener('click', () => {
    selectedColor = button.dataset.variantColor;
    if (!options.some(option => option.dataset.color === selectedColor && option.dataset.size === selectedSize)) selectedSize = labels('size').length === 1 ? labels('size')[0] : null;
    update();
  });
  select.addEventListener('change', () => { if (fromSelect) return; const option = options.find(option => option.value === select.value); selectedSize = option ? option.dataset.size : null; selectedColor = option ? option.dataset.color : null; fromSelect = true; update(); fromSelect = false; });
  quantity.addEventListener('input', () => {
    if (checkout) {
      const url = new URL(checkout.href); url.searchParams.set('quantity', String(Math.max(1, Math.min(10, Number(quantity.value) || 1)))); checkout.href = url.href;
      checkout.setAttribute('aria-disabled', checkout.dataset.optionReady === '1' && quantity.validity.valid && Number(quantity.value) <= 10 ? 'false' : 'true');
    }
  });
  checkout?.addEventListener('click', event => {
    if (!quantity.disabled && !quantity.reportValidity()) { event.preventDefault(); return; }
    if (checkout.getAttribute('aria-disabled') === 'true') {
      event.preventDefault();
      status.textContent = checkout.dataset.optionReady === '1' && Number(quantity.value) > 10 ? 'Add this quantity to your cart to check out.' : 'Choose an available size and color first.';
      if (checkout.dataset.optionReady !== '1') choices.querySelector('button:not(:disabled)')?.focus();
    }
  });
  const initialOption = options.find(option => option.value === select.value);
  if (initialOption) { selectedSize = initialOption.dataset.size; selectedColor = initialOption.dataset.color; }
  choices.hidden = false; select.required = false; select.closest('label').hidden = true; form.classList.add('is-enhanced'); update();
}
