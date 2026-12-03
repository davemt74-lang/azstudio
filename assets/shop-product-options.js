const dollars = new Intl.NumberFormat('en-US', {style: 'currency', currency: 'USD'});
const money = cents => dollars.format(Number(cents) / 100);

function optionPriceDisplay(container, suffix) {
  const price = container.querySelector('[data-variant-price]');
  const sale = container.querySelector('[data-variant-sale]');
  const basePrice = price.textContent;
  const baseSale = [...sale.childNodes].map(node => node.cloneNode(true));

  return option => {
    price.textContent = option ? money(option.dataset.cents) + suffix : basePrice;
    if (!option) {
      sale.replaceChildren(...baseSale.map(node => node.cloneNode(true)));
    } else if (option.dataset.saleTitle) {
      const label = document.createElement('p');
      label.className = 'azh-sale-price';
      label.dataset.saleBadge = '';
      const regular = document.createElement('s');
      regular.textContent = money(option.dataset.regularCents);
      label.append(option.dataset.saleTitle + ' · Was ', regular);
      sale.replaceChildren(label);
    } else {
      sale.replaceChildren();
    }
  };
}

for (const form of document.querySelectorAll('[data-variant-picker]')) {
  const select = form.elements.variantId;
  const options = [...select.options].filter(option => option.value);
  const initialOption = options.find(option => option.value === select.value);
  const sizes = new Set(options.map(option => option.dataset.size));
  const colors = new Set(options.map(option => option.dataset.color));
  let size = initialOption?.dataset.size ?? (sizes.size === 1 ? sizes.values().next().value : null);
  let color = initialOption?.dataset.color ?? (colors.size === 1 ? colors.values().next().value : null);

  const product = form.closest('[data-variant-product]');
  const choices = form.querySelector('[data-variant-choices]');
  const sizeButtons = [...choices.querySelectorAll('[data-variant-size]')];
  const colorButtons = [...choices.querySelectorAll('[data-variant-color]')];
  const status = form.querySelector('[data-variant-status]');
  const add = form.querySelector('[data-variant-add]');
  const quantity = form.elements.quantity;
  const checkout = product.querySelector('[data-variant-checkout-link]');
  const checkoutUrl = checkout ? new URL(checkout.href) : null;
  const gallery = product.querySelector('#azh-shop-current-image');
  const galleryDefault = gallery ? {src: gallery.src, alt: gallery.alt} : null;
  const preferenceFields = product.querySelectorAll('[data-wishlist-variant-input]');
  const login = product.querySelector('[data-wishlist-signin]');
  const renderPrice = optionPriceDisplay(product, ' USD');
  let currentOption;

  function describeButton(button, optionsForChoice, pressed) {
    const soldOut = optionsForChoice.length > 0 && optionsForChoice.every(option => Number(option.dataset.available) === 0);
    button.disabled = optionsForChoice.length === 0;
    button.classList.toggle('is-sold-out', soldOut);
    button.querySelector('[data-choice-stock]').textContent = button.disabled ? 'Unavailable' : (soldOut ? 'Sold out' : '');
    button.setAttribute('aria-pressed', String(pressed));
  }

  function updateCheckout() {
    if (!checkout) return;
    const count = Number(quantity.value);
    const ready = !add.disabled && quantity.validity.valid && count <= 10;
    checkout.setAttribute('aria-disabled', String(!ready));
    if (ready) {
      checkoutUrl.searchParams.set('variantId', currentOption.value);
      checkoutUrl.searchParams.set('quantity', String(count));
      checkout.href = checkoutUrl.href;
    } else {
      checkout.removeAttribute('href');
    }
  }

  function update() {
    currentOption = options.find(option => option.dataset.size === size && option.dataset.color === color);
    const available = Number(currentOption?.dataset.available || 0);
    select.value = currentOption?.value || '';
    add.disabled = available === 0;
    quantity.disabled = add.disabled;
    quantity.max = String(available || 99);
    if (available && Number(quantity.value) > available) quantity.value = String(available);

    for (const button of sizeButtons) {
      const value = button.dataset.variantSize;
      describeButton(button, options.filter(option => option.dataset.size === value && (color === null || option.dataset.color === color)), value === size);
    }
    for (const button of colorButtons) {
      const value = button.dataset.variantColor;
      describeButton(button, options.filter(option => option.dataset.color === value), value === color);
    }

    renderPrice(currentOption);
    status.textContent = 'Choose an option to see its price and availability.';
    if (currentOption) {
      let availability = 'In stock';
      if (!available) availability = 'This option is sold out';
      else if (currentOption.dataset.stockMode === 'made_to_order') availability = 'Made to order';
      else if (currentOption.dataset.stockMode === 'tracked' && available <= 3) availability = 'Only ' + available + ' left';
      status.textContent = availability + ' · SKU ' + currentOption.dataset.sku;
    }
    if (galleryDefault) {
      gallery.src = currentOption?.dataset.photo || galleryDefault.src;
      gallery.alt = currentOption?.dataset.photo ? currentOption.dataset.photoAlt : galleryDefault.alt;
      for (const thumbnail of product.querySelectorAll('[data-gallery-src]')) {
        thumbnail.setAttribute('aria-pressed', String(new URL(thumbnail.dataset.gallerySrc, document.baseURI).href === gallery.src));
      }
    }

    for (const preference of preferenceFields) {
      if (preference.value === select.value) continue;
      preference.value = select.value;
      preference.form.querySelector('[data-wishlist-status]').replaceChildren();
      preference.form.querySelector('button').classList.remove('is-saved');
    }
    if (login) {
      const returnUrl = new URL('shop-product.php', document.baseURI);
      returnUrl.searchParams.set('id', form.elements.productId.value);
      if (currentOption) returnUrl.searchParams.set('variantId', currentOption.value);
      const signIn = new URL(login.href);
      signIn.searchParams.set('return', 'shop-product.php' + returnUrl.search);
      login.href = signIn.href;
    }
    updateCheckout();
  }

  for (const button of sizeButtons) button.addEventListener('click', () => {
    size = button.dataset.variantSize;
    update();
  });
  for (const button of colorButtons) button.addEventListener('click', () => {
    color = button.dataset.variantColor;
    if (!options.some(option => option.dataset.color === color && option.dataset.size === size)) size = null;
    update();
  });
  quantity.addEventListener('input', updateCheckout);
  if (checkout) {
    checkout.setAttribute('role', 'link');
    checkout.tabIndex = 0;
    checkout.addEventListener('click', event => {
      if (checkout.hasAttribute('href')) return;
      event.preventDefault();
      if (add.disabled) {
        status.textContent = 'Choose an available option before checkout.';
        choices.querySelector('button:not(:disabled)')?.focus();
      } else if (Number(quantity.value) > 10) {
        status.textContent = 'Add this quantity to your cart to check out.';
      } else {
        quantity.reportValidity();
      }
    });
  }

  update();
  choices.hidden = false;
  status.hidden = false;
  select.required = false;
  select.closest('label').hidden = true;
  for (const field of preferenceFields) field.closest('label').hidden = true;
}

const checkoutPage = document.querySelector('[data-variant-checkout]');
const checkoutSelect = checkoutPage?.querySelector('select[name=variantId]');
if (checkoutSelect) {
  const renderPrice = optionPriceDisplay(checkoutPage, ' USD each');
  const title = checkoutPage.querySelector('[data-variant-title]');
  const photo = checkoutPage.querySelector('[data-variant-checkout-photo]');
  checkoutSelect.addEventListener('change', () => {
    const option = checkoutSelect.selectedOptions[0];
    if (!option?.value) return;
    renderPrice(option);
    title.textContent = option.dataset.title;
    if (photo) {
      photo.src = option.dataset.photo || photo.dataset.defaultSrc;
      photo.alt = option.dataset.photo ? option.dataset.photoAlt : photo.dataset.defaultAlt;
    }
  });
}
