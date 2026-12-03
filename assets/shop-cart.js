const form = document.getElementById('cart-checkout');
if (form) {
  const address = form.querySelector('[data-cart-address]');
  const quoteButton = form.querySelector('[data-cart-quote]');
  const pay = form.querySelector('[data-cart-pay]');
  const status = form.querySelector('[data-cart-quote-status]');
  const rows = [...form.querySelectorAll('[data-cart-shipping-item]')];
  const tokens = new Map();
  let busy = false, version = 0, expires = 0, timer = 0;
  const nonce = () => [...crypto.getRandomValues(new Uint8Array(16))].map(x => x.toString(16).padStart(2, '0')).join('');
  const money = value => new Intl.NumberFormat('en-US', {style: 'currency', currency: 'USD'}).format(value / 100);
  function reset() {
    version++; expires = 0; clearTimeout(timer); tokens.clear(); pay.disabled = rows.length > 0;
    for (const row of rows) { const select = row.querySelector('select'); select.replaceChildren(new Option('Get shipping rates first', '')); select.disabled = true; row.querySelector('input').value = ''; }
  }
  address?.addEventListener('input', () => { reset(); status.textContent = 'Destination changed. Get fresh shipping rates.'; });
  function totals() {
    let total = Number(form.dataset.subtotal) + Number(form.dataset.fixedShipping);
    for (const row of rows) total += Number(row.querySelector('select').selectedOptions[0]?.dataset.cents || 0);
    status.textContent = money(total) + ' before tax. Review the final total on Stripe.';
  }
  for (const row of rows) row.querySelector('select').addEventListener('change', totals);
  quoteButton?.addEventListener('click', async () => {
    if (busy) return;
    const inputs = [...address.querySelectorAll('[data-address-field]')];
    if (inputs.some(input => !input.reportValidity())) return;
    busy = true; quoteButton.disabled = true; pay.disabled = true;
    const current = version; const details = Object.fromEntries(inputs.map(input => [input.dataset.addressField, input.value]));
    status.textContent = 'Requesting shipping rates for your items…';
    try {
      for (const row of rows) {
        if (current !== version) return;
        if (!tokens.has(row)) tokens.set(row, nonce());
        const response = await fetch(new URL('commerce-shipping-quote-api.php?action=quote', document.baseURI), {method: 'POST', credentials: 'same-origin', cache: 'no-store', headers: {'Content-Type': 'application/json', 'X-CSRF-Token': form.dataset.csrf}, body: JSON.stringify({...details, productId: row.dataset.productId, variantId: row.dataset.variantId, quantity: Number(row.dataset.quantity), country: 'US', quoteToken: tokens.get(row)})});
        const data = await response.json();
        if (current !== version) return;
        if (!response.ok || !data.ok || !data.data?.rates?.length) throw new Error(data.error?.message || 'No shipping rates available.');
        const quote = data.data, select = row.querySelector('select');
        const expiry = Date.parse(quote.expiresAt); if (!Number.isFinite(expiry) || expiry <= Date.now()) throw new Error('Shipping quote expired. Request fresh rates.');
        expires = expires ? Math.min(expires, expiry) : expiry;
        row.querySelector('input').value = quote.quoteId; select.replaceChildren();
        for (const rate of quote.rates) { const option = new Option(`${rate.carrier} · ${rate.service} · ${money(rate.rateCents)}`, rate.id); option.dataset.cents = rate.rateCents; select.add(option); }
        select.disabled = false;
      }
      if (current !== version) return;
      pay.disabled = false; totals();
      clearTimeout(timer); timer = setTimeout(() => { reset(); status.textContent = 'Shipping rates expired. Request fresh rates.'; }, Math.max(0, expires - Date.now()));
    } catch (error) { if (current === version) { pay.disabled = true; status.textContent = error.message || 'Shipping unavailable. Retry the same request.'; } }
    finally { busy = false; quoteButton.disabled = false; }
  });
  form.addEventListener('submit', event => {
    if (rows.length && (!expires || Date.now() >= expires || rows.some(row => row.querySelector('select').disabled))) { event.preventDefault(); reset(); status.textContent = 'Get current shipping rates before payment.'; return; }
    pay.disabled = true; pay.textContent = 'Preparing secure checkout…';
  });
  window.addEventListener('pageshow', () => { pay.textContent = 'Continue to Stripe'; pay.disabled = rows.length > 0 && (!expires || Date.now() >= expires); });
}
