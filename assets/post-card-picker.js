const picker = document.querySelector('#azh-post-card-picker');
const list = picker.querySelector('[data-post-card-list]');
const status = picker.querySelector('[data-post-card-status]');
const more = picker.querySelector('[data-post-card-more]');
const library = picker.querySelector('[data-post-card-library]');
let selection;
let controller;
let page = 1;

function selectCard(card) {
  selection.querySelector('[name="card_id"]').value = card?.id ?? '';
  selection.querySelector('[name="card_revision"]').value = card?.revision ?? 0;
  selection.querySelector('[data-post-card-selected]').textContent = card?.name ?? '';
  selection.querySelector('[data-post-card-open]').textContent = card ? 'Change card' : 'Choose Card';
  selection.querySelector('[data-post-card-remove]').hidden = !card;
}

async function loadCards() {
  controller?.abort();
  const request = new AbortController();
  controller = request;
  more.disabled = true;
  status.textContent = 'Loading My Cards…';
  try {
    const url = new URL('creative-studio-api.php', document.baseURI);
    url.search = new URLSearchParams({action: 'list', kind: 'card', page});
    const response = await fetch(url, {credentials: 'same-origin', cache: 'no-store', signal: request.signal});
    const result = await response.json();
    if (!response.ok || !result.ok) throw new Error(result.error?.message || 'My Cards could not load.');
    if (request.signal.aborted) return;
    for (const card of result.data.items) {
      const button = document.createElement('button');
      button.type = 'button';
      const image = document.createElement('img');
      image.src = card.previewUrl;
      image.alt = '';
      image.loading = 'lazy';
      const name = document.createElement('span');
      name.textContent = card.name;
      button.append(image, name);
      button.addEventListener('click', () => {
        selectCard(card);
        picker.close();
      });
      list.append(button);
    }
    status.textContent = list.childElementCount ? '' : 'Save a card in Card Builder to use it in a post.';
    library.hidden = Boolean(list.childElementCount);
    more.hidden = !result.data.hasMore;
    more.textContent = 'Load more cards';
    page += 1;
  } catch (error) {
    if (request.signal.aborted) return;
    status.textContent = error.message || 'My Cards could not load.';
    more.textContent = 'Try again';
    more.hidden = false;
  } finally {
    if (!request.signal.aborted) more.disabled = false;
  }
}

function openPicker(field) {
  if (picker.open) return;
  selection = field;
  page = 1;
  list.replaceChildren();
  more.hidden = true;
  library.hidden = true;
  picker.showModal();
  void loadCards();
}

document.querySelectorAll('[data-post-card]').forEach(field => {
  field.querySelector('[data-post-card-open]').addEventListener('click', () => openPicker(field));
  field.querySelector('[data-post-card-remove]').addEventListener('click', () => {
    selection = field;
    selectCard(null);
    field.querySelector('[data-post-card-open]').focus();
  });
});

document.querySelector('#azh-post-composer input[name="kind"][value="card"]')?.addEventListener('change', event => {
  const field = event.target.form.querySelector('[data-post-card]');
  if (field && !field.querySelector('[name="card_id"]').value) openPicker(field);
});
picker.querySelector('[data-post-card-close]').addEventListener('click', () => picker.close());
more.addEventListener('click', () => void loadCards());
picker.addEventListener('close', () => {
  controller?.abort();
  selection?.querySelector('[data-post-card-open]').focus();
});
