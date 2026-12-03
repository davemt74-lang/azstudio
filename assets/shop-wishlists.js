// Delegation covers product cards appended through Load more.
const newToken = () => Array.from(crypto.getRandomValues(new Uint8Array(16)), byte => byte.toString(16).padStart(2, '0')).join('');

document.addEventListener('submit', async event => {
  const form = event.target.closest('[data-wishlist-save-form]');
  if (!form) return;
  event.preventDefault();
  if (form.dataset.saving === '1') return;

  const button = form.querySelector('button');
  const status = form.querySelector('[data-wishlist-status]');
  const data = new FormData(form);
  form.dataset.saving = '1';
  button.disabled = true;
  status.textContent = 'Saving…';

  try {
    const response = await fetch(form.getAttribute('action'), {
      method: 'POST',
      credentials: 'same-origin',
      cache: 'no-store',
      headers: {'X-Requested-With': 'fetch'},
      body: data
    });
    const result = await response.json();
    if (!response.ok || !result.ok) {
      if (result.error?.code === 'request_conflict') form.elements.requestToken.value = newToken();
      status.textContent = result.error?.message || 'Your wishlist could not be saved. Try again.';
      return;
    }

    const isModelList = result.data.list === 'model';
    const link = document.createElement('a');
    link.href = isModelList ? 'wishlist.php?list=model' : 'wishlist.php';
    link.textContent = isModelList ? 'View model wishlist' : 'View wishlist';
    const sameOption = (form.elements.variantId?.value || '') === (data.get('variantId') || '');
    const message = sameOption ? (result.data.alreadySaved ? 'Already saved. ' : 'Saved. ') : 'Your previous selection was saved. ';
    status.replaceChildren(message, link);
    button.classList.toggle('is-saved', sameOption);
    form.elements.requestToken.value = newToken();
  } catch {
    status.textContent = 'Could not confirm this save. Try again.';
  } finally {
    delete form.dataset.saving;
    button.disabled = false;
  }
});
