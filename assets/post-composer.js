import {personalMediaMime, uploadIdentity} from './personal-media-core.js';

const form = document.getElementById('azh-post-composer');
if (form) {
  const fileInput = document.getElementById('post-video-upload');
  const select = document.getElementById('post-media');
  const status = document.getElementById('post-upload-status');
  const retry = document.getElementById('post-upload-retry');
  let upload = null;
  let busy = false;
  let submitting = false;

  async function request(action, body = null, query = {}) {
    const url = new URL('personal-media-api.php', document.baseURI);
    url.searchParams.set('action', action);
    for (const [name, value] of Object.entries(query)) url.searchParams.set(name, value);
    const multipart = body instanceof FormData;
    const response = await fetch(url, {
      method: body === null ? 'GET' : 'POST',
      credentials: 'same-origin',
      cache: 'no-store',
      headers: body === null ? {} : {'X-CSRF-Token': form.dataset.csrf, ...(multipart ? {} : {'Content-Type': 'application/json'})},
      ...(body === null ? {} : {body: multipart ? body : JSON.stringify(body)}),
    });
    const answer = await response.json().catch(() => null);
    if (!response.ok || !answer?.ok) throw new Error(answer?.error?.message || 'The video upload could not finish. Retry the upload.');
    return answer.data;
  }

  function setBusy(value) {
    busy = value;
    for (const button of form.querySelectorAll('button[type="submit"]')) button.disabled = value;
    fileInput.disabled = value;
    select.disabled = value;
    form.setAttribute('aria-busy', String(value));
  }

  async function uploadVideo() {
    if (busy || !upload) return;
    setBusy(true);
    retry.hidden = true;
    try {
      const {file, token} = upload;
      if (!personalMediaMime(file.type) || !uploadIdentity(token, file.size, file.name)) throw new Error('Choose an MP4, MOV, WebM, or Ogg video.');
      status.textContent = 'Preparing video upload…';
      let checkpoint = await request('beginUpload', {
        clientToken: token, fileName: file.name, title: file.name.replace(/\.[^.]+$/, ''),
        totalBytes: file.size, mimeType: file.type || 'application/octet-stream',
      });
      while (checkpoint.status !== 'completed' && checkpoint.receivedBytes < file.size) {
        const offset = Number(checkpoint.receivedBytes);
        const chunkBytes = Number(checkpoint.chunkBytes);
        if (!Number.isSafeInteger(offset) || offset < 0 || !Number.isSafeInteger(chunkBytes) || chunkBytes < 1) throw new Error('The upload checkpoint is invalid. Retry the upload.');
        const chunk = new FormData();
        chunk.append('uploadId', checkpoint.uploadId);
        chunk.append('index', String(checkpoint.nextIndex));
        chunk.append('chunk', file.slice(offset, Math.min(file.size, offset + chunkBytes)), 'chunk.bin');
        try {
          checkpoint = await request('uploadChunk', chunk);
        } catch (error) {
          const latest = await request('status', null, {uploadId: checkpoint.uploadId}).catch(() => null);
          if (!latest || latest.receivedBytes <= offset) throw error;
          checkpoint = latest;
        }
        status.textContent = 'Uploading video · ' + Math.round(checkpoint.receivedBytes / file.size * 100) + '%';
      }
      const video = await request('finishUpload', {uploadId: checkpoint.uploadId});
      let option = Array.from(select.options).find(item => item.value === video.id);
      if (!option) {
        option = new Option(video.title, video.id);
        select.add(option);
      }
      select.value = video.id;
      status.textContent = 'Video ready to post.';
      fileInput.value = '';
      upload = null;
    } catch (error) {
      status.textContent = error.message;
      retry.hidden = false;
    } finally {
      setBusy(false);
    }
  }

  fileInput.addEventListener('change', () => {
    const file = fileInput.files?.[0];
    if (!file) return;
    const token = crypto.randomUUID().replaceAll('-', '');
    upload = {file, token};
    void uploadVideo();
  });
  retry.addEventListener('click', () => void uploadVideo());
  form.addEventListener('submit', async event => {
    if (busy || submitting) {
      event.preventDefault();
      return;
    }
    submitting = true;
    form.setAttribute('aria-busy', 'true');
    if (!form.hasAttribute('data-feed-news-composer')) return;
    event.preventDefault();
    const error = form.querySelector('[data-feed-composer-error]');
    error.hidden = true;
    const data = new FormData(form);
    data.set('action', event.submitter?.value || 'publish');
    setBusy(true);
    try {
      const response = await fetch(form.getAttribute('action'), {
        method: 'POST', body: data, credentials: 'same-origin', headers: {Accept: 'application/json'},
      });
      const result = await response.json().catch(() => null);
      if (!response.ok || !result?.ok) throw new Error(result?.error?.message || 'The post could not be saved. Your entries are still here.');
      const target = new URL(result.redirect, location.href);
      if (target.origin !== location.origin || !result.redirect) throw new Error('The post was saved. Reload your feed to see it.');
      location.assign(target.href);
    } catch (failure) {
      error.textContent = failure.message;
      error.hidden = false;
      error.tabIndex = -1;
      error.focus();
    } finally {
      submitting = false;
      setBusy(false);
    }
  });
}
