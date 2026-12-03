import {trackWatchPlayers} from './watch-engagement.js';
import {mountFeedEngagement} from './feed-engagement.js?v=1.62.0';

const more = document.querySelector('[data-feed-more]');
const posts = document.querySelector('.azh-feed-posts');
const status = document.getElementById('feed-load-status');
if (more && posts && status) {
  let loading = false;
  const seen = new Set(Array.from(posts.querySelectorAll('[data-post-key]'), post => post.dataset.postKey));
  more.addEventListener('click', async event => {
    event.preventDefault();
    if (loading) return;
    loading = true;
    more.setAttribute('aria-disabled', 'true');
    posts.setAttribute('aria-busy', 'true');
    status.textContent = 'Loading posts…';
    try {
      const url = new URL(more.href, location.href);
      const response = await fetch(url, {credentials: 'same-origin', cache: 'no-store', headers: {Accept: 'text/html'}});
      if (!response.ok || new URL(response.url).pathname !== url.pathname) throw new Error('The feed could not load more posts. Try again, or sign in if your session has expired.');
      const page = new DOMParser().parseFromString(await response.text(), 'text/html');
      const incoming = page.querySelector('.azh-feed-posts');
      if (page.body.dataset.page !== 'feed' || (!incoming && !page.querySelector('.azh-feed-empty'))) throw new Error('The feed could not load more posts. Please try again.');
      let added = 0;
      for (const post of incoming?.querySelectorAll('[data-post-key]') ?? []) {
        if (seen.has(post.dataset.postKey)) continue;
        seen.add(post.dataset.postKey);
        posts.append(document.importNode(post, true));
        added++;
      }
      trackWatchPlayers(posts);
      void mountFeedEngagement(posts);
      const next = page.querySelector('[data-feed-more]');
      if (next) more.href = new URL(next.getAttribute('href'), response.url).href;
      else more.hidden = true;
      status.textContent = next ? added + ' more posts loaded.' : 'All posts loaded.';
    } catch (error) {
      status.textContent = error.message;
    } finally {
      loading = false;
      more.removeAttribute('aria-disabled');
      posts.removeAttribute('aria-busy');
    }
  });
}
