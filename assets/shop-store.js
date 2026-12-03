const list = document.querySelector('[data-store-append-list]');
const more = document.querySelector('[data-store-more]');
const status = document.querySelector('[data-store-load-status]');
if (list && more && status) {
  let busy = false;
  const seen = new Set(Array.from(list.querySelectorAll('[data-store-item]'), node => node.dataset.storeItem));
  more.addEventListener('click', async event => {
    event.preventDefault();
    if (busy) return;
    busy = true; more.setAttribute('aria-disabled', 'true'); list.setAttribute('aria-busy', 'true');
    status.textContent = 'Loading more…';
    try {
      const url = new URL(more.href, location.href);
      const response = await fetch(url, {credentials: 'same-origin', cache: 'no-store', headers: {Accept: 'text/html'}});
      if (!response.ok || new URL(response.url).pathname !== url.pathname) throw new Error('Unable to load more. Please retry or sign in again.');
      const page = new DOMParser().parseFromString(await response.text(), 'text/html');
      const incoming = page.querySelector('[data-store-append-list]');
      if (!incoming || page.querySelector('[role=alert]')) throw new Error('Unable to load more. Please retry.');
      for (const item of incoming.querySelectorAll('[data-store-item]')) {
        if (seen.has(item.dataset.storeItem)) continue;
        seen.add(item.dataset.storeItem); list.append(document.importNode(item, true));
      }
      const next = page.querySelector('[data-store-more]');
      if (next) more.href = new URL(next.getAttribute('href'), response.url).href;
      else more.hidden = true;
      status.textContent = next ? 'More items loaded.' : 'All items loaded.';
    } catch (error) { status.textContent = error.message; }
    finally { busy = false; more.removeAttribute('aria-disabled'); list.removeAttribute('aria-busy'); }
  });
}
document.querySelector('[data-store-sort]')?.addEventListener('change', event => event.target.form?.requestSubmit());

// Reveal the active category horizontally without changing the page position.
const categoryRow=document.querySelector('.azh-shop-header-categories .azh-shop-filters');
const selectedCategory=categoryRow?.querySelector('[aria-current="page"]');
if(selectedCategory&&categoryRow.scrollWidth>categoryRow.clientWidth){
  const rowBox=categoryRow.getBoundingClientRect(),itemBox=selectedCategory.getBoundingClientRect();
  categoryRow.scrollLeft+=itemBox.left-rowBox.left-(categoryRow.clientWidth-itemBox.width)/2;
}
