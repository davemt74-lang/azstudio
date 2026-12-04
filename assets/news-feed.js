import {trackWatchPlayers} from './watch-engagement.js';
import {mountFeedEngagement} from './feed-engagement.js?v=1.62.0';

const stream = document.querySelector('[data-post-stream]');
const more = stream?.querySelector('[data-feed-more]');
const posts = stream?.querySelector('.azh-feed-posts');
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
      const incomingStream = page.querySelector('[data-post-stream]');
      const incoming = incomingStream?.querySelector('.azh-feed-posts');
      if (incomingStream?.dataset.postStream !== stream.dataset.postStream ||
          incomingStream.querySelector('[role="alert"]') || (!incoming && !incomingStream.querySelector('.azh-feed-empty'))) {
        throw new Error('The feed could not load more posts. Please try again.');
      }
      let added = 0;
      for (const post of incoming?.querySelectorAll('[data-post-key]') ?? []) {
        if (seen.has(post.dataset.postKey)) continue;
        seen.add(post.dataset.postKey);
        posts.append(document.importNode(post, true));
        added++;
      }
      trackWatchPlayers(posts);
      void mountFeedEngagement(posts);
      const next = incomingStream.querySelector('[data-feed-more]');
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

const composer = document.getElementById('azh-feed-composer');
const create = document.querySelector('[data-open-feed-composer]');
if (composer && create && typeof composer.showModal === 'function') {
  create.addEventListener('click', event => {
    if (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
    event.preventDefault();
    composer.showModal();
  });
  composer.querySelector('[data-close-feed-composer]').addEventListener('click', () => composer.close());
  composer.addEventListener('close', () => create.focus());
  const destination = composer.querySelector('[data-feed-composer-destination]');
  destination?.addEventListener('change', () => {
    for (const pane of composer.querySelectorAll('[data-feed-composer-pane]')) {
      pane.hidden = pane.dataset.feedComposerPane !== destination.value;
    }
  });
}

const notice = document.querySelector('[data-feed-notice]');
if (notice) {
  const url = new URL(location.href);
  url.searchParams.delete('posted');
  history.replaceState(history.state, '', url);
  setTimeout(() => notice.remove(), 6500);
}
