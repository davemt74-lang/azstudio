const list = document.querySelector('[data-moderation-list]');
const more = document.querySelector('[data-moderation-more]');
const status = document.querySelector('[data-moderation-status]');

if (list && more && status) {
  let loading = false;
  const seen = new Set(Array.from(list.querySelectorAll('[data-moderation-key]'), node => node.dataset.moderationKey));
  more.addEventListener('click', async event => {
    event.preventDefault();
    if (loading) return;
    loading = true;
    more.setAttribute('aria-disabled', 'true');
    list.setAttribute('aria-busy', 'true');
    status.textContent = 'Loading moderation items…';
    try {
      const url = new URL(more.href, location.href);
      const response = await fetch(url, {credentials: 'same-origin', cache: 'no-store', headers: {Accept: 'text/html'}});
      if (!response.ok || new URL(response.url).pathname !== url.pathname) throw new Error('The moderation queue could not load. Please retry or sign in again.');
      const page = new DOMParser().parseFromString(await response.text(), 'text/html');
      const incoming = page.querySelector('[data-moderation-list]');
      if (page.body.dataset.page !== 'feed-moderation' || !incoming || page.querySelector('.azh-news-error')) throw new Error('The moderation queue could not load. Please retry.');
      let added = 0;
      for (const item of incoming.querySelectorAll('[data-moderation-key]')) {
        if (seen.has(item.dataset.moderationKey)) continue;
        seen.add(item.dataset.moderationKey);
        list.append(document.importNode(item, true));
        added++;
      }
      const next = page.querySelector('[data-moderation-more]');
      if (next) more.href = new URL(next.getAttribute('href'), response.url).href;
      else more.hidden = true;
      status.textContent = next ? added + ' more items loaded.' : 'All moderation items loaded.';
    } catch (error) {
      status.textContent = error.message;
    } finally {
      loading = false;
      more.removeAttribute('aria-disabled');
      list.removeAttribute('aria-busy');
    }
  });
}
