'use strict';

const studioStore = (() => {
  let settingsRequest;
  const hex = bytes => Array.from(bytes, byte => byte.toString(16).padStart(2, '0')).join('');
  const id = () => hex(crypto.getRandomValues(new Uint8Array(16)));

  async function request(action, query = {}, body, csrf) {
    const url = new URL('creative-studio-api.php', document.baseURI);
    url.searchParams.set('action', action);
    for (const [key, value] of Object.entries(query)) url.searchParams.set(key, value);
    const headers = {Accept: 'application/json'};
    const init = {credentials: 'same-origin', cache: 'no-store', headers};
    if (body !== undefined) {
      init.method = 'POST';
      headers['X-CSRF-Token'] = csrf;
      if (body instanceof FormData) init.body = body;
      else {
        headers['Content-Type'] = 'application/json';
        init.body = JSON.stringify(body);
      }
    }
    const response = await fetch(url, init);
    const result = await response.json().catch(() => null);
    if (!response.ok || !result?.ok) {
      const error = new Error(result?.error?.message || 'Creative Studio is unavailable. Try again.');
      error.code = result?.error?.code;
      error.status = response.status;
      throw error;
    }
    return result.data;
  }

  function settings(refresh = false) {
    if (refresh || !settingsRequest) {
      settingsRequest = request('settings').catch(error => {
        settingsRequest = undefined;
        throw error;
      });
    }
    return settingsRequest;
  }

  async function mutate(action, body) {
    const config = await settings();
    return request(action, {}, body, config.csrf);
  }

  async function storeAsset(blob) {
    const config = await settings();
    const checksum = hex(new Uint8Array(await crypto.subtle.digest('SHA-256', await blob.arrayBuffer())));
    let upload = await request('begin', {}, {checksum, size: blob.size, mime: blob.type}, config.csrf);
    while (!upload.ready) {
      const start = upload.offset;
      const data = new FormData();
      data.append('id', upload.id);
      data.append('offset', String(start));
      data.append('chunk', blob.slice(start, start + config.chunkBytes), 'part.bin');
      upload = await request('chunk', {}, data, config.csrf);
      if (upload.offset <= start) throw new Error('This upload stopped advancing. Save again to resume.');
    }
    return {$asset: upload.id};
  }

  async function save(kind, project, revision, collectionId = "") {
    const assets = new WeakMap();
    async function encode(value) {
      if (value instanceof Blob) {
        if (!assets.has(value)) assets.set(value, storeAsset(value));
        return assets.get(value);
      }
      if (Array.isArray(value)) {
        const items = [];
        for (const item of value) items.push(await encode(item));
        return items;
      }
      if (value && typeof value === 'object') {
        const pairs = [];
        for (const [key, item] of Object.entries(value)) pairs.push([key, await encode(item)]);
        return Object.fromEntries(pairs);
      }
      return value;
    }
    const {id: projectId, name, ...data} = project;
    return mutate('save', {id: projectId, kind, name, revision, collectionId, data: await encode(data)});
  }

  async function loadAsset(assetId) {
    const response = await fetch('creative-media.php?id=' + encodeURIComponent(assetId), {credentials: 'same-origin', cache: 'no-store'});
    if (!response.ok) throw new Error('A saved media file is unavailable.');
    return response.blob();
  }

  async function read(projectId, view = 'full') {
    const result = await request('project', {id: projectId});
    const {data, ...project} = result;
    const assets = new Map();
    async function decode(value, field = '') {
      if (view === 'print' && field === 'video') return undefined;
      if (value?.$asset) {
        const assetId = value.$asset;
        if (!assets.has(assetId)) assets.set(assetId, loadAsset(assetId));
        const blob = await assets.get(assetId);
        if (field !== 'file') return blob;
        return new File([blob], blob.type === 'video/webm' ? 'Card video.webm' : 'Card video.mp4', {type: blob.type});
      }
      if (Array.isArray(value)) return Promise.all(value.map(item => decode(item)));
      if (value && typeof value === 'object') {
        return Object.fromEntries(await Promise.all(Object.entries(value).map(async ([key, item]) => [key, await decode(item, key)])));
      }
      return value;
    }
    if (view === 'image') return {...project, image: await decode(data.image)};
    if (view === 'cardPreview') return {...project, faces: await decode(data.faces), defaultView: data.defaultView, design: {size: data.design.size}};
    if (view === 'print') return {...project, design: await decode(data.design), defaultView: data.defaultView};
    return {...await decode(data), ...project};
  }

  const template = name => fetch('assets/stillroom/' + name, {credentials: 'same-origin', cache: 'no-cache'}).then(response => {
    if (!response.ok) throw new Error('This Creative Studio view could not be loaded.');
    return response.text();
  });

  async function submitPrintRequest(action, values, {outside, inside}) {
    const outsideAsset = await storeAsset(outside);
    const insideAsset = await storeAsset(inside);
    return mutate(action, {...values, outside: outsideAsset.$asset, inside: insideAsset.$asset});
  }

  return {id, save, read, template, settings, mutate, submitPrintRequest,
    fetch: (action, query = {}) => request(action, query),
    list: (kind, page, collection) => request('list', collection === undefined ? {kind, page} : {kind, page, collection})};
})();
