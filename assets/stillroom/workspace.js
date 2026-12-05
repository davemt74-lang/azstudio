"use strict";

let activeCard = null;
let activeCardDirty = false;
let cardSaveRequest = null;
let cardLoadRequest = null;
let cardRequestId = 0;
let cardLibraryRun = 0;
let cardLibraryPage = 1;
let galleryPage = 1;
let cardPicker = null;
let currentProfile = null;

function syncCardProjectActions() {
  $("save-card").disabled = !cardMakerReady || Boolean(cardLoadRequest || cardSaveRequest);
  $("card-maker-size").disabled = !cardMakerReady || Boolean(cardLoadRequest);
  $("card-maker-print").disabled = !cardMakerReady || Boolean(cardLoadRequest || cardSaveRequest);
  $("card-maker-download").disabled = !cardMakerReady || Boolean(cardLoadRequest);
  $("confirm-save-card").disabled = Boolean(cardSaveRequest);
  $("cancel-save-card").disabled = Boolean(cardSaveRequest);
}

function localCardSize(size) {
  return size === "4x6" ? "4 × 6 in" : "5 × 7 in";
}

function showCardSaveError(message) {
  $("save-card-error").textContent = message;
  $("save-card-error").hidden = false;
}

async function storeCardSnapshot(message) {
  if (message.requestId !== cardSaveRequest?.requestId) return;
  const { id, name } = cardSaveRequest;
  try {
    if (message.error) throw new Error(message.error);
    if (message.design?.version !== 1 || !["front", "back", "left", "right"].every(face => message.faces?.[face] instanceof Blob)) {
      throw new Error("The card could not be captured. Try saving again.");
    }
    const card = { id, name, design: message.design, faces: message.faces, defaultView: message.defaultView,
      media: message.media, updated: Date.now() };
    const saved = await studioStore.save("card", card, cardSaveRequest.revision, cardSaveRequest.folder);
    activeCard = { id, name, revision: saved.revision };
    activeCardDirty = false;
    sendToCardMaker({ type: "stillroom:card-saved", revision: message.revision });
    $("save-card-dialog").close();
    notify("Card saved to My Cards");
  } catch (error) {
    if (error.code === "creative_collection_missing") creativeLibrary.resetSelection("card");
    showCardSaveError(error.name === "QuotaExceededError" ? "Browser storage is full. Free some space and try again." :
      error.message || "AZHottie could not save this card.");
  } finally {
    cardSaveRequest = null;
    syncCardProjectActions();
  }
}

function openEditableCard(card, asNew = false) {
  if (cardLoadRequest || cardSaveRequest) return;
  if (!asNew && card && card.id === activeCard?.id) {
    location.hash = "#card-maker";
    return;
  }
  if (activeCardDirty && !confirm("Discard unsaved edits to the current card?")) return;
  cardLoadRequest = { requestId: ++cardRequestId, card, asNew, sent: false };
  syncCardProjectActions();
  if (location.hash === "#card-maker") deliverCardLoad();
  else location.hash = "#card-maker";
}

function deliverCardLoad() {
  if (!cardMakerReady || !cardLoadRequest || cardLoadRequest.sent || $("card-maker").hidden) return;
  const { requestId, card } = cardLoadRequest;
  cardLoadRequest.sent = true;
  sendToCardMaker({ type: "stillroom:restore-card", requestId, design: card?.design, defaultView: card?.defaultView });
}

function finishCardLoad(message) {
  if (message.requestId !== cardLoadRequest?.requestId) return;
  if (message.error) {
    notify(message.error, true);
  } else {
    const { card, asNew } = cardLoadRequest;
    activeCard = card && !asNew ? { id: card.id, name: card.name, revision: card.revision } : null;
    activeCardDirty = asNew;
    $("card-maker-size").value = message.size;
  }
  cardLoadRequest = null;
  syncCardProjectActions();
}

function handleCardProjectEvent(message) {
  if (message?.type === "stillroom:card-snapshot") {
    storeCardSnapshot(message);
    return true;
  }
  if (message?.type === "stillroom:card-loaded") {
    finishCardLoad(message);
    return true;
  }
  if (message?.type === "stillroom:card-dirty") {
    activeCardDirty = true;
    return true;
  }
  return false;
}

function clearCardRoute() {
  cardLibraryRun++;
  cardLibraryPage = 1;
  $("my-cards-list").replaceChildren();
  $("template-list").replaceChildren();
  $("card-profile-frame").hidden = true;
  $("card-profile-frame").removeAttribute("srcdoc");
  currentProfile = null;
}

function cardProfileHref(id) {
  return "#card-profile/" + encodeURIComponent(id);
}

const batchSelection = new Map();
let activePrintBatch = null;

function updateBatchControls() {
  const count = batchSelection.size;
  const button = $("print-selected-cards");
  button.disabled = !count;
  button.textContent = count ? "Print selected (" + count + ")" : "Print selected";
}

function printCardChoice(card) {
  const label = document.createElement("label");
  label.className = "card-print-choice";
  const select = document.createElement("input");
  select.type = "checkbox";
  select.setAttribute("aria-label", "Include " + card.name + " in print batch");
  const data = { id: card.id, name: card.name, size: card.design?.size ?? card.printSize,
    revision: card.revision ?? card.updated };
  select.checked = batchSelection.has(card.id);
  if (select.checked) batchSelection.set(card.id, data);
  select.addEventListener("change", () => {
    if (select.checked) batchSelection.set(card.id, data);
    else batchSelection.delete(card.id);
    updateBatchControls();
  });
  label.append(select, "Include in print batch");
  return label;
}

async function openBatchPrinting() {
  if (!batchSelection.size || activePrintBatch) return;
  const frame = document.createElement("iframe");
  frame.title = "Batch print setup";
  frame.className = "card-batch-frame";
  frame.setAttribute("sandbox", "allow-scripts allow-forms");
  frame.hidden = true;
  const job = { frame, cards: new Map(batchSelection), ready: false };
  activePrintBatch = job;
  $("print-batch-stage").replaceChildren(frame);
  $("print-batch-status").hidden = false;
  $("print-batch-status").textContent = "Opening print setup…";
  $("print-batch-dialog").showModal();
  try {
    const markup = await batchPrintTemplate();
    if (activePrintBatch !== job) return;
    job.timeout = setTimeout(() => {
      if (activePrintBatch === job && !job.ready) $("print-batch-status").textContent = "Print setup did not load. Close and try again.";
    }, 18000);
    frame.srcdoc = markup;
  } catch (error) {
    if (activePrintBatch === job) $("print-batch-status").textContent = error.message || "Print setup could not be opened.";
  }
}

function connectBatchPrinting() {
  $("print-selected-cards").addEventListener("click", openBatchPrinting);
  $("print-batch-close").addEventListener("click", () => $("print-batch-dialog").close());
  $("print-batch-dialog").addEventListener("close", () => {
    clearTimeout(activePrintBatch?.timeout);
    activePrintBatch = null;
    $("print-batch-stage").replaceChildren();
  });
  updateBatchControls();
  window.addEventListener("message", async event => {
    if (event.origin !== "null" || !event.source) return;
    const from = event.source;
    const job = activePrintBatch;
    const inBatch = job && from === job.frame.contentWindow;
    if (!inBatch && from !== $("card-maker-frame").contentWindow) return;
    const message = event.data;
    if (inBatch && message?.type === "stillroom:card-ready" && !job.ready) {
      job.ready = true;
      clearTimeout(job.timeout);
      const cards = [...job.cards.values()].map(({ id, name, size }) => ({ id, name, size }));
      from.postMessage({ type: "stillroom:open-batch-print", cards }, "*");
      job.frame.hidden = false;
      $("print-batch-status").hidden = true;
    } else if (inBatch && message?.type === "stillroom:close-batch-print") {
      $("print-batch-dialog").close();
    } else if (inBatch && message?.type === "stillroom:print-pdf" && message.pdf instanceof Blob &&
        message.pdf.type === "application/pdf") {
      if (message.kind === "calibration") download(message.pdf, "Stillroom-Duplex-Calibration", "pdf");
      else if (message.kind === "batch") {
        download(message.pdf, "Stillroom-Card-Batch", "pdf");
        $("print-batch-dialog").close();
      }
    } else if (message?.type === "stillroom:print-request" && Number.isSafeInteger(message.requestId)) {
      const { action, requestId, name, settings } = message;
      const respond = value => {
        if (!inBatch || job === activePrintBatch) from.postMessage({ type: "stillroom:print-response", requestId, ...value }, "*");
      };
      try {
        let result;
        if (["presets", "save-preset", "delete-preset"].includes(action)) result = printerPresetStorage(action, name, settings);
        else if (action === "card" && inBatch && job.cards.has(message.id)) {
          const entry = job.cards.get(message.id);
          const card = await loadBatchPrintCard(entry.id);
          if (!card || (card.revision ?? card.updated) !== entry.revision || card.design?.size !== entry.size) {
            throw new Error("The saved card changed. Reopen My Cards and select it again.");
          }
          result = { design: card.design, defaultView: card.defaultView };
        } else throw new Error("This print request is unavailable.");
        respond({ result });
      } catch (error) {
        respond({ error: error?.name === "QuotaExceededError" || error?.name === "SecurityError" ?
          "This browser could not save the printer presets." : error.message || "Stillroom could not prepare the print request." });
      }
    }
  });
}


function printerPresetStorage(action, name, settings) {
  const key = "stillroom-printer-presets-v1";
  const stored = JSON.parse(localStorage.getItem(key) || "[]");
  const items = Array.isArray(stored) ? stored.filter(item => item && typeof item.name === "string" && item.settings) : [];
  if (action === "presets") return items;
  if (typeof name !== "string" || !name.trim() || name.trim().length > 50) throw new Error("Enter a preset name of up to 50 characters.");
  name = name.trim();
  const same = item => item.name.toLowerCase() === name.toLowerCase();
  const existing = items.findIndex(same);
  if (action === "save-preset") {
    if (!settings || Array.isArray(settings) || typeof settings !== "object" ||
        Object.values(settings).some(value => !["string", "number"].includes(typeof value)) ||
        JSON.stringify(settings).length > 1500) throw new Error("The printer settings are invalid.");
    const item = { name, settings };
    if (existing < 0) items.push(item);
    else items[existing] = item;
  } else if (action === "delete-preset") {
    if (existing >= 0) items.splice(existing, 1);
  } else throw new Error("The printer preset request is invalid.");
  items.sort((a, b) => a.name.localeCompare(b.name));
  localStorage.setItem(key, JSON.stringify(items));
  return items;
}


function batchPrintTemplate() { return studioStore.template("card-builder.html"); }
function loadBatchPrintCard(id) { return studioStore.read(id, "print"); }

function savedCardTile(card) {
  const tile = document.createElement("article");
  tile.className = "gallery-card";
  const picture = document.createElement("a");
  picture.className = "gallery-photo my-card-preview";
  picture.href = cardProfileHref(card.id);
  picture.setAttribute("aria-label", "View " + card.name);
  const image = document.createElement("img");
  image.alt = "";
  image.loading = "lazy";
  image.src = card.previewUrl;
  picture.append(image);
  const bottom = document.createElement("div");
  bottom.className = "card-bottom";
  const text = document.createElement("div");
  text.className = "card-text";
  const title = document.createElement("h2");
  title.textContent = card.name;
  title.title = card.name;
  const size = document.createElement("p");
  size.textContent = localCardSize(card.printSize);
  text.append(title, size);
  const actions = document.createElement("div");
  actions.className = "my-card-actions";
  const profile = document.createElement("a");
  profile.href = cardProfileHref(card.id);
  profile.className = "button";
  profile.textContent = "Profile";
  profile.setAttribute("aria-label", "View profile for " + card.name);
  const edit = document.createElement("button");
  edit.className = "button";
  edit.textContent = "Edit";
  edit.setAttribute("aria-label", "Edit " + card.name);
  edit.addEventListener("click", () => editSavedCard(card.id));
  actions.append(profile, edit);
  creativeLibrary.attachTemplate(actions, card);
  attachPublishButtons(actions, card);
  creativeLibrary.attachDigital(actions, card);
  attachShopListing(actions, text, card);
  const print = document.createElement("button");
  print.type = "button";
  print.className = "button";
  print.textContent = "Create print job";
  print.addEventListener("click", () => openPrintJob(card));
  actions.append(print);
  const remove = document.createElement("button");
  remove.className = "button";
  remove.textContent = "Delete";
  remove.setAttribute("aria-label", "Delete " + card.name);
  remove.addEventListener("click", async () => {
    if (!confirm("Delete this card and its published link?")) return;
    try {
      await studioStore.mutate("delete", {id: card.id, revision: card.revision});
      batchSelection.delete(card.id);
      updateBatchControls();
      if (activeCard?.id === card.id) activeCard = null;
      loadMyCards();
    } catch (error) { notify(error.message, true); }
  });
  actions.append(remove);
  bottom.append(text, printCardChoice(card), actions);
  tile.append(picture, bottom);
  creativeLibrary.attachMove(tile, "card", card);
  return tile;
}

async function editSavedCard(id) {
  if (activeCard?.id === id) { location.hash = "#card-maker"; return; }
  try { openEditableCard(await studioStore.read(id)); }
  catch (error) { notify(error.message, true); }
}

function attachShopListing(actions, details, card) {
  const listing = card.shopListing;
  if (listing?.state === "declined") {
    const note = document.createElement("p");
    note.textContent = "Shop review · " + listing.note;
    details.append(note);
  }
  if (listing?.productUrl) {
    const shop = document.createElement("a");
    shop.className = "button";
    shop.textContent = "View in Shop";
    shop.href = listing.productUrl;
    actions.append(shop);
  } else if (listing?.approvedRevision) {
    const status = document.createElement("p");
    status.textContent = "Approved for Shop";
    details.append(status);
  }
  if (listing?.approvedListing || listing?.state === "pending") {
    const printer = document.createElement("p");
    const method = listing.approvedListing?.printMethod ?? listing.printMethod;
    printer.textContent = method === "self" ? "Self print" : "AZHottie printing";
    details.append(printer);
  }
  const button = document.createElement("button");
  button.type = "button";
  button.className = "button";
  if (listing?.state === "pending") {
    const status = document.createElement("p");
    status.textContent = "Awaiting Shop review";
    details.append(status);
    button.textContent = "Withdraw listing request";
    button.addEventListener("click", async () => {
      button.disabled = true;
      try {
        await studioStore.mutate("withdraw-listing", { id: listing.id });
        await loadMyCards();
        notify("Shop listing request withdrawn");
      } catch (error) {
        notify(error.message, true);
      } finally {
        button.disabled = false;
      }
    });
  } else {
    const changingPrinter = card.revision === listing?.approvedRevision;
    button.textContent = changingPrinter ? "Change Shop printer" : listing?.approvedRevision ? "Submit Shop update" : "List in Shop";
    button.addEventListener("click", () => openShopListing(card, {title: card.name, ...listing?.approvedListing}));
  }
  actions.append(button);
}

async function renderPrintSheets(card) {
  const project = await studioStore.read(card.id, "print");
  if (project.revision !== card.revision) throw new Error("Reopen the latest saved card before submitting it.");
  const markup = await studioStore.template("card-builder.html");
  const frame = document.createElement("iframe");
  frame.title = "Card print renderer";
  frame.hidden = true;
  frame.setAttribute("sandbox", "allow-scripts allow-forms");
  document.body.append(frame);
  const listening = new AbortController();
  const requestId = ++cardRequestId;
  let timeout;
  try {
    return await new Promise((resolve, reject) => {
      const send = message => frame.contentWindow.postMessage(message, "*");
      window.addEventListener("message", event => {
        if (event.source !== frame.contentWindow || event.origin !== "null") return;
        const message = event.data;
        if (message?.type === "stillroom:card-ready") {
          send({ type: "stillroom:restore-card", requestId, design: project.design, defaultView: project.defaultView });
        } else if (message?.requestId === requestId && message.type === "stillroom:card-loaded") {
          if (message.error) reject(new Error(message.error));
          else send({ type: "stillroom:capture-print", requestId });
        } else if (message?.requestId === requestId && message.type === "stillroom:print-sheets") {
          if (message.error) reject(new Error(message.error));
          else if ([message.outside, message.inside].every(sheet => sheet instanceof Blob && sheet.type === "image/jpeg")) {
            resolve({ outside: message.outside, inside: message.inside });
          } else reject(new Error("Card Builder did not return both print sheets."));
        }
      }, { signal: listening.signal });
      timeout = setTimeout(() => reject(new Error("The print sheets could not be rendered. Try again.")), 45000);
      frame.srcdoc = markup;
    });
  } finally {
    clearTimeout(timeout);
    listening.abort();
    frame.remove();
  }
}

function connectPrintRequest(name, action, sending, completed) {
  const dialog = $(name + "-dialog");
  const form = $(name + "-form");
  const status = $(name + "-status");
  let request;
  $(name + "-cancel").addEventListener("click", () => dialog.close());
  dialog.addEventListener("cancel", event => {
    if (request?.running) event.preventDefault();
  });
  form.addEventListener("submit", async event => {
    event.preventDefault();
    if (!request || request.running) return;
    const values = Object.fromEntries(new FormData(form));
    for (const input of form.elements) input.disabled = true;
    request.running = true;
    status.hidden = false;
    status.textContent = "Preparing the saved print design…";
    try {
      request.sheets ??= await renderPrintSheets(request.card);
      status.textContent = sending;
      const result = await studioStore.submitPrintRequest(action, {
        ...values, requestId: request.requestId, cardId: request.card.id, revision: request.card.revision,
      }, request.sheets);
      dialog.close();
      await completed(result);
    } catch (error) {
      status.textContent = error.message;
    } finally {
      request.running = false;
      for (const input of form.elements) input.disabled = false;
    }
  });
  return (card, defaults = {}) => {
    if (dialog.open || request?.running) return;
    request = { card, requestId: studioStore.id(), sheets: null, running: false };
    form.reset();
    for (const [field, value] of Object.entries(defaults)) form.elements[field].value = value;
    status.hidden = true;
    dialog.showModal();
  };
}

async function loadMyCards(page = 1) {
  const run = ++cardLibraryRun;
  const count = $("my-cards-count");
  $("cards-more").hidden = true;
  count.textContent = "Loading cards…";
  try {
    const result = await creativeLibrary.list("card", page);
    if (run !== cardLibraryRun) return;
    creativeLibrary.apply("card", result);
    const {items: cards, hasMore} = result;
    if (result.restart) page = 1;
    cardLibraryPage = page;
    const list = $("my-cards-list");
    if (page === 1) list.replaceChildren();
    list.append(...cards.map(savedCardTile));
    const total = list.childElementCount;
    count.textContent = total === 1 ? "1 card" : total + " cards";
    $("cards-more").hidden = !hasMore;
    if (!total) {
      const empty = document.createElement("div");
      empty.className = "gallery-empty";
      const title = document.createElement("h2");
      title.textContent = result.selected && result.selected !== "all" ? "No cards in this collection" : "No saved cards yet";
      const body = document.createElement("p");
      body.textContent = result.selected && result.selected !== "all" ? "Choose All cards and move a saved card here." : "Design a card and choose Save card to add it here.";
      empty.append(title, body);
      $("my-cards-list").append(empty);
    }
  } catch {
    if (run === cardLibraryRun) count.textContent = "AZHottie could not open My Cards.";
  }
}

async function makePublicProfile(card) {
  const pairs = await Promise.all(Object.entries(card.faces).map(async ([side, image]) => [side, await dataUrl(image)]));
  const { name, defaultView, design } = card;
  const faces = Object.fromEntries(pairs);
  const data = JSON.stringify({ name, defaultView, size: design.size, faces }).replace(/</g, "\\u003c");
  const template = await studioStore.template("card-viewer.html");
  return template.replace("__PROFILE_DATA__", () => data).replace("<!--CARD_LINKS-->", "");
}

async function loadCardProfile(rawId) {
  const run = cardLibraryRun;
  const status = $("profile-status");
  status.textContent = "Loading card profile…";
  status.hidden = false;
  $("profile-edit").disabled = true;
  $("profile-download").disabled = true;
  $("profile-gallery").hidden = true;
  $("profile-digital").hidden = true;
  $("profile-digital").removeAttribute("href");
  try {
    const id = decodeURIComponent(rawId);
    const card = await studioStore.read(id, "cardPreview");
    if (run !== cardLibraryRun) return;
    if (!card || card.kind !== "card") {
      status.textContent = "This card is unavailable.";
      return;
    }
    const html = await makePublicProfile(card);
    if (run !== cardLibraryRun) return;
    currentProfile = { card, html };
    $("card-profile-frame").srcdoc = html;
    $("card-profile-frame").hidden = false;
    $("profile-edit").disabled = false;
    $("profile-download").disabled = false;
    const digital = creativeLibrary.digitalLink(card);
    if (digital) { $("profile-gallery").hidden = false; $("profile-digital").href = digital; $("profile-digital").hidden = false; }
    status.hidden = true;
  } catch {
    if (run === cardLibraryRun) status.textContent = "This card profile could not be opened.";
  }
}

function connectCardLibrary() {
  creativeLibrary.connect();
  connectBatchPrinting();
  $("save-card").addEventListener("click", () => {
    if (!cardMakerReady || cardLoadRequest || cardSaveRequest) return;
    $("card-name").value = activeCard?.name ?? "";
    $("save-card-error").hidden = true;
    $("save-card-dialog").showModal();
    $("card-name").focus();
    $("card-name").select();
  });
  $("save-card-form").addEventListener("submit", event => {
    event.preventDefault();
    if (cardSaveRequest) return;
    const name = $("card-name").value.trim();
    if (!name) {
      showCardSaveError("Enter a card name.");
      return;
    }
    const requestId = ++cardRequestId;
    cardSaveRequest = { requestId, id: activeCard?.id ?? studioStore.id(), name, revision: activeCard?.revision ?? 0,
      folder: activeCard ? "" : creativeLibrary.folderForSave("card") };
    $("save-card-error").hidden = true;
    syncCardProjectActions();
    sendToCardMaker({ type: "stillroom:capture-card", requestId });
  });
  $("save-card-dialog").addEventListener("cancel", event => {
    if (cardSaveRequest) event.preventDefault();
  });
  $("cancel-save-card").addEventListener("click", () => $("save-card-dialog").close());
  $("new-card").addEventListener("click", () => openEditableCard(null));
  $("profile-edit").addEventListener("click", () => {
    if (currentProfile) editSavedCard(currentProfile.card.id);
  });
  $("profile-download").addEventListener("click", () => {
    if (!currentProfile) return;
    const { card, html } = currentProfile;
    download(new Blob([html], { type: "text/html;charset=utf-8" }), card.name + " - Card Profile", "html");
    notify("Public profile downloaded");
  });
}

"use strict";

let publishingCard = null;

async function beginCardPublish(card) {
  try {
    const {clubPosts, clubUrl} = await studioStore.settings(true);
    const clubDrafts = $("studio-club-drafts");
    clubDrafts.hidden = !clubUrl;
    if (clubUrl) clubDrafts.querySelector("a").href = clubUrl;
    const audience = $("studio-publish-post");
    audience.replaceChildren(new Option("Public card link", ""));
    for (const post of clubPosts) audience.append(new Option("Club · " + (post.title || "Untitled draft"), post.id));
    if (card.publication?.clubPostId) {
      if (![...audience.options].some(option => option.value === card.publication.clubPostId)) {
        audience.append(new Option("Current Club post", card.publication.clubPostId));
      }
      audience.value = card.publication.clubPostId;
    }
    publishingCard = card;
    $("studio-publish-error").hidden = true;
    $("studio-publish-audience").hidden = !audience.value;
    $("studio-publish-protect").checked = Boolean(card.publication?.protectedVideos);
    $("studio-publish-secret").hidden = !$("studio-publish-protect").checked;
    $("studio-publish-password").value = "";
    $("studio-publish-dialog").showModal();
  } catch (error) {
    notify(error.message, true);
  }
}

function connectPublisher() {
  $("studio-publish-post").addEventListener("change", event => {
    $("studio-publish-audience").hidden = !event.target.value;
  });
  $("studio-publish-protect").addEventListener("change", event => {
    $("studio-publish-secret").hidden = !event.target.checked;
  });
  $("studio-publish-cancel").addEventListener("click", () => $("studio-publish-dialog").close());
  $("studio-publish-form").addEventListener("submit", async event => {
    event.preventDefault();
    const card = publishingCard;
    const submit = $("studio-publish-confirm");
    if (!card || submit.disabled) return;
    submit.disabled = true;
    const postId = $("studio-publish-post").value;
    try {
      await studioStore.mutate("publish", {id: card.id, revision: card.revision, postId,
        protectVideos: $("studio-publish-protect").checked, password: $("studio-publish-password").value});
      $("studio-publish-dialog").close();
      $("studio-publish-password").value = "";
      notify(postId ? "Card attached. Submit the Club post for review." : "Card published. Copy the link to share it.");
      loadMyCards();
    } catch (error) {
      $("studio-publish-error").hidden = false;
      $("studio-publish-error").textContent = error.message;
    } finally {
      submit.disabled = false;
    }
  });
}

function publicCardLink(value) {
  if (!value) return null;
  const url = new URL(value, document.baseURI);
  return url.origin === location.origin && url.pathname.endsWith("/creator-card.php") ? url.href : null;
}

async function copyCardLink(url) {
  try {
    await navigator.clipboard.writeText(url);
    notify("Public card link copied");
  } catch {
    $("card-link-value").value = url;
    $("card-link-dialog").showModal();
    $("card-link-value").select();
  }
}

function attachPublishButtons(actions, card) {
  const publish = document.createElement("button");
  publish.className = "button primary";
  publish.textContent = card.publication ? "Republish" : "Publish";
  publish.setAttribute("aria-label", publish.textContent + " " + card.name);
  publish.addEventListener("click", () => beginCardPublish(card));
  actions.append(publish);
  const url = publicCardLink(card.publication?.url);
  if (!url) return;
  const copy = document.createElement("button");
  copy.className = "button";
  copy.textContent = "Copy link";
  copy.setAttribute("aria-label", "Copy card link for " + card.name);
  copy.addEventListener("click", () => copyCardLink(url));
  actions.append(copy);
  const unpublish = document.createElement("button");
  unpublish.className = "button";
  unpublish.textContent = "Unpublish";
  unpublish.setAttribute("aria-label", "Unpublish " + card.name);
  unpublish.addEventListener("click", async () => {
    if (!confirm("Remove this card’s shared link?")) return;
    try {
      await studioStore.mutate("unpublish", {id: card.id, revision: card.revision});
      loadMyCards();
    } catch (error) { notify(error.message, true); }
  });
  actions.append(unpublish);
}

"use strict";

const $ = id => document.getElementById(id);
const icons = {
  edit: '<path d="m13 6 5 5M4 20l4.5-1 11-11a2.8 2.8 0 0 0-4-4l-11 11L4 20Z"/>',
  albums: '<rect x="6" y="5" width="15" height="15" rx="2"/><path d="M3 16V5a2 2 0 0 1 2-2h11M6 16l4-4 3 3 2-2 6 6"/><circle cx="16.5" cy="9.5" r=".7"/>',
  upload: '<path d="M12 16V4m-4 4 4-4 4 4M4 15v4a1 1 0 0 0 1 1h14a1 1 0 0 0 1-1v-4"/>',
  save: '<path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h12l4 4v12a2 2 0 0 1-2 2Z"/><path d="M7 3v6h10V3M7 21v-8h10v8"/>',
  image: '<rect x="3" y="4" width="18" height="16" rx="2"/><path d="m3 16 5-5 4 4 3-3 6 6"/><circle cx="16" cy="8.5" r="1"/>',
  card: '<path d="M3 6h8a2 2 0 0 1 2 2v11H5a2 2 0 0 1-2-2V6Zm10 2a2 2 0 0 1 2-2h6v11a2 2 0 0 1-2 2h-6"/><path d="M6 10h4m-4 3h4"/>',
  project: '<path d="M6 3h8l4 4v14H6zM14 3v5h4m-9 4h6m-6 4h6"/>',
  text: '<path d="M4 8V5h16v3m-8-3v14m-4 0h8"/>',
  undo: '<path d="M9 5 4 10l5 5M4 10h10a5 5 0 0 1 5 5v3"/>',
  redo: '<path d="m15 5 5 5-5 5m5-5H10a5 5 0 0 0-5 5v3"/>',
  copy: '<rect x="8" y="8" width="12" height="12" rx="2"/><path d="M16 4H6a2 2 0 0 0-2 2v10"/>',
  paste: '<path d="M9 5H6a2 2 0 0 0-2 2v13h16V7a2 2 0 0 0-2-2h-3"/><rect x="8" y="3" width="8" height="5" rx="1"/><path d="M8 12h8m-8 4h6"/>',
  download: '<path d="M12 4v12m-4-4 4 4 4-4M4 16v4h16v-4"/>',
  move: '<path d="M12 3v18M3 12h18M9 6l3-3 3 3M9 18l3 3 3-3M6 9l-3 3 3 3m12-6 3 3-3 3"/>',
  select: '<rect x="4" y="4" width="16" height="16" rx="1" stroke-dasharray="2.4 3"/>',
  crop: '<path d="M7 3v12a2 2 0 0 0 2 2h12M3 7h12a2 2 0 0 1 2 2v12M17 7l4-4"/>',
  resize: '<path d="M4 9V4h5m6 0h5v5M4 15v5h5m6 0h5v-5M8 16l8-8m-5 0h5v5"/>',
  rotate: '<path d="M4 10a8 8 0 1 1 2 8M4 4v6h6"/>',
  eraser: '<path d="m14 4 6 6a2 2 0 0 1 0 2.8L13 20H8l-4-4a2 2 0 0 1 0-2.8L11.2 4a2 2 0 0 1 2.8 0Zm-6 5 9 9m-4 2h8"/>',
  hand: '<path d="M7.5 13V6a1.5 1.5 0 0 1 3 0v4-6a1.5 1.5 0 0 1 3 0v6-5a1.5 1.5 0 0 1 3 0v6-3a1.5 1.5 0 0 1 3 0v7a6 6 0 0 1-6 6h-1a5 5 0 0 1-4-2.2L4 14a1.6 1.6 0 0 1 2.4-2Z"/>',
  help: '<circle cx="12" cy="12" r="9"/><path d="M9 9a3 3 0 1 1 4.3 2.7c-.9.5-1.3 1-1.3 2.3m0 3h.01"/>',
  minus: '<path d="M5 12h14"/>',
  plus: '<path d="M5 12h14m-7-7v14"/>',
  fit: '<path d="M8 4H4v4m12-4h4v4M4 16v4h4m12-4v4h-4"/><rect x="8" y="8" width="8" height="8" rx="1"/>',
  layers: '<path d="m12 3 9 5-9 5-9-5 9-5Zm-9 9 9 5 9-5M3 16l9 5 9-5"/>',
  merge: '<path d="M5 4h14M8 9h8m-4 0v10m-4-4 4 4 4-4"/>',
  trash: '<path d="M4 6h16M9 6V4h6v2M6 6l1 14h10l1-14M10 10v6m4-6v6"/>',
  eye: '<path d="M2 12s3.5-6 10-6 10 6 10 6-3.5 6-10 6-10-6-10-6Z"/><circle cx="12" cy="12" r="2.5"/>',
  hidden: '<path d="M3 3l18 18M11 6h1c6.5 0 10 6 10 6a13 13 0 0 1-3 3.3M6.3 7.8A15 15 0 0 0 2 12s3.5 6 10 6c1.6 0 3-.4 4.2-1"/>',
  grip: '<path stroke-width="2.4" d="M9 6h.01m6 0h.01M9 12h.01m6 0h.01M9 18h.01m6 0h.01"/>',
  check: '<path d="m5 12 4 4L19 6"/>',
  close: '<path d="m6 6 12 12M18 6 6 18"/>'
};

function icon(name) {
  return `<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.65" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">${icons[name]}</svg>`;
}

for (const element of document.querySelectorAll("[data-icon]")) element.innerHTML = icon(element.dataset.icon);

const canvas = $("canvas");
const ctx = canvas.getContext("2d");
const stage = $("work-scroll");
const frame = $("canvas-frame");
const state = { width: 0, height: 0, layers: [], activeId: null, name: "", photoId: null, adjustments: null };
let tool = "move";
let zoom = 1;
let fit = true;
let selection = null;
let gesture = null;
let clipboard = null;
let propertyEdit = null;
let adjustmentScope = "layer";
let draggedId = null;
let dragDepth = 0;
let fileAction = "open";
let textLayerId = null;
let change = Symbol();
let savedChange = change;
let pendingPhotoSave = null;
let busy = false;
let cardMakerReady = false;
let lastEditorImageAvailability;
let cardPhotoRequestId = null;
let toastTimer;
const undo = [];
const redo = [];
const MAX_PIXELS = 32_000_000;
const MAX_HISTORY_BYTES = 144 * 1024 * 1024;
const MAX_HISTORY_STEPS = 26;
const MAX_PROJECT_BYTES = 192 * 1024 * 1024;
const MAX_PROJECT_PIXELS = 128_000_000;
const PROJECT_FORMAT = "stillroom-project";
const PROJECT_VERSION = 1;
const PNG_DATA_PREFIX = "data:image/png;base64,";
const DEFAULT_BORDER_COLOR = "#6139ca";
const PREVIEW_LAYER_EFFECT_SIDE = 1600;
const MAX_LAYER_EFFECT_PREVIEWS = 8;
const MAX_EFFECT_PREVIEW_PIXELS = 1_600_000;
const layerEffectPreviews = new Map();
const COLOR_ADJUSTMENTS = {
  hue: [-180, 180], saturation: [-100, 100], contrast: [-100, 100], brightness: [-100, 100], hdr: [0, 100]
};
const reducedMotion = matchMedia("(prefers-reduced-motion: reduce)");
const TEXT_FONTS = { sans: "Arial, sans-serif", serif: "Georgia, serif", mono: '"Courier New", monospace' };

const clamp = (value, min, max) => Math.min(max, Math.max(min, value));
const activeLayer = () => state.layers.find(layer => layer.id === state.activeId);
const makeId = () => crypto.randomUUID?.() ?? Date.now().toString(36) + Math.random().toString(36).slice(2);
const dimensionText = () => `${state.width} × ${state.height} px`;

function surface(width, height) {
  const layer = document.createElement("canvas");
  layer.width = width;
  layer.height = height;
  return layer;
}

function duplicate(source) {
  const result = surface(source.width, source.height);
  result.getContext("2d").drawImage(source, 0, 0);
  return result;
}

function layerRecord(bitmap, name, type = "Image layer", x = 0, y = 0) {
  return {
    id: makeId(), bitmap, name, type, x, y, opacity: 1, visible: true,
    feather: 0, pulseBorder: false, borderColor: DEFAULT_BORDER_COLOR
  };
}

function setActive(id) {
  if (gesture || id === state.activeId) return;
  finishPropertyEdit();
  state.activeId = id;
  renderLayers();
  updateControls();
}

function restoreFocus(callback) {
  const focused = document.activeElement;
  const row = focused.closest(".layer-row");
  if (!row) return;
  callback(row.dataset.id, focused.className);
}

function snapshot() {
  return {
    width: state.width, height: state.height, activeId: state.activeId,
    change, adjustments: state.adjustments, layers: state.layers.map(layer => ({ ...layer }))
  };
}

function trimHistory() {
  const canvases = new Set(state.layers.map(layer => layer.bitmap));
  let bytes = [...canvases].reduce((total, bitmap) => total + bitmap.width * bitmap.height * 4, 0);
  let keep = undo.length;
  while (keep > 0 && undo.length - keep < MAX_HISTORY_STEPS) {
    const previous = undo[keep - 1];
    let added = 0;
    for (const layer of previous.layers) {
      if (canvases.has(layer.bitmap)) continue;
      canvases.add(layer.bitmap);
      added += layer.bitmap.width * layer.bitmap.height * 4;
    }
    if (undo.length - keep > 0 && bytes + added > MAX_HISTORY_BYTES) break;
    bytes += added;
    keep--;
  }
  undo.splice(0, keep);
}

function commit(before, fullRender = true) {
  undo.push(before);
  redo.length = 0;
  change = Symbol();
  trimHistory();
  if (fullRender) render();
  else updateControls();
}

function restore(from, to) {
  if (gesture || busy) return;
  finishPropertyEdit();
  if (!from.length) return;
  to.push(snapshot());
  const next = from.pop();
  state.width = next.width;
  state.height = next.height;
  state.layers = next.layers;
  state.activeId = next.activeId;
  state.adjustments = next.adjustments;
  change = next.change;
  selection = null;
  render();
}

function layerSize(layer) {
  return {
    width: layer.viewWidth ?? layer.bitmap.width,
    height: layer.viewHeight ?? layer.bitmap.height,
    angle: layer.angle ?? 0
  };
}

function centerOf(layer, { width, height } = layerSize(layer)) {
  return { x: layer.x + width / 2, y: layer.y + height / 2 };
}

function rotateOffset(x, y, angle) {
  const radians = angle * Math.PI / 180;
  const cosine = Math.cos(radians);
  const sine = Math.sin(radians);
  return { x: x * cosine - y * sine, y: x * sine + y * cosine };
}

function layerBounds(layer, alignToPixels = true) {
  const size = layerSize(layer);
  const center = centerOf(layer, size);
  const offset = rotateOffset(size.width / 2, 0, size.angle);
  const cross = rotateOffset(0, size.height / 2, size.angle);
  const halfWidth = Math.abs(offset.x) + Math.abs(cross.x);
  const halfHeight = Math.abs(offset.y) + Math.abs(cross.y);
  const left = center.x - halfWidth;
  const top = center.y - halfHeight;
  const x = alignToPixels ? Math.floor(left + 1e-7) : left;
  const y = alignToPixels ? Math.floor(top + 1e-7) : top;
  return {
    x, y,
    width: Math.max(1, Math.ceil(center.x + halfWidth - x - 1e-7)),
    height: Math.max(1, Math.ceil(center.y + halfHeight - y - 1e-7))
  };
}

function layerMatrix(layer) {
  const size = layerSize(layer);
  const center = centerOf(layer, size);
  return new DOMMatrix()
    .translateSelf(center.x, center.y)
    .rotateSelf(size.angle)
    .scaleSelf(size.width / layer.bitmap.width, size.height / layer.bitmap.height)
    .translateSelf(-layer.bitmap.width / 2, -layer.bitmap.height / 2);
}

function normalizeAdjustments(value) {
  if (value === undefined || value === null) return null;
  if (typeof value !== "object" || Array.isArray(value)) throw new Error("Invalid color adjustment settings.");
  const result = {};
  for (const [name, [min, max]] of Object.entries(COLOR_ADJUSTMENTS)) {
    const amount = value[name] ?? 0;
    if (!Number.isInteger(amount) || amount < min || amount > max) throw new Error("Invalid color adjustment settings.");
    if (amount) result[name] = amount;
  }
  return Object.keys(result).length ? result : null;
}

function sameAdjustments(first, second) {
  return Object.keys(COLOR_ADJUSTMENTS).every(name => (first?.[name] ?? 0) === (second?.[name] ?? 0));
}

function applyColorAdjustments(target, width, height, adjustments) {
  const hue = (adjustments.hue ?? 0) * Math.PI / 180;
  const saturation = 1 + (adjustments.saturation ?? 0) / 100;
  const brightness = 1 + (adjustments.brightness ?? 0) / 100;
  const contrast = 1 + (adjustments.contrast ?? 0) / 100;
  const hdr = (adjustments.hdr ?? 0) / 100;
  const tone = new Uint8ClampedArray(256);
  for (let input = 0; input < tone.length; input++) {
    const value = clamp((input / 255 * brightness - .5) * contrast + .5, 0, 1);
    // Compress the tonal range while anchoring black, middle gray, and white.
    const lift = 1.6 * hdr * value * (1 - value) * (1 - 2 * value);
    tone[input] = 255 * (value + lift);
  }
  const colorMix = hue !== 0 || saturation !== 1;
  const cosine = Math.cos(hue);
  const sine = Math.sin(hue);
  const rr = .213 + .787 * cosine - .213 * sine;
  const rg = .715 - .715 * cosine - .715 * sine;
  const rb = .072 - .072 * cosine + .928 * sine;
  const gr = .213 - .213 * cosine + .143 * sine;
  const gg = .715 + .285 * cosine + .140 * sine;
  const gb = .072 - .072 * cosine - .283 * sine;
  const br = .213 - .213 * cosine - .787 * sine;
  const bg = .715 - .715 * cosine + .715 * sine;
  const bb = .072 + .928 * cosine + .072 * sine;
  const image = target.getImageData(0, 0, width, height);
  const data = image.data;
  for (let index = 0; index < data.length; index += 4) {
    if (!data[index + 3]) continue;
    const r = data[index];
    const g = data[index + 1];
    const b = data[index + 2];
    if (colorMix) {
      const red = rr * r + rg * g + rb * b;
      const green = gr * r + gg * g + gb * b;
      const blue = br * r + bg * g + bb * b;
      const gray = .213 * red + .715 * green + .072 * blue;
      data[index] = tone[clamp(Math.round(gray + saturation * (red - gray)), 0, 255)];
      data[index + 1] = tone[clamp(Math.round(gray + saturation * (green - gray)), 0, 255)];
      data[index + 2] = tone[clamp(Math.round(gray + saturation * (blue - gray)), 0, 255)];
    } else {
      data[index] = tone[r];
      data[index + 1] = tone[g];
      data[index + 2] = tone[b];
    }
  }
  target.putImageData(image, 0, 0);
}

function layerEffectsBitmap(layer, preview) {
  const { bitmap, feather, adjustments } = layer;
  if (!feather && !adjustments) return bitmap;
  const cached = preview && layerEffectPreviews.get(layer.id);
  if (cached?.bitmap === bitmap && cached.feather === feather && cached.adjustments === adjustments) return cached.canvas;
  const scale = preview ? Math.min(1, PREVIEW_LAYER_EFFECT_SIDE / Math.max(bitmap.width, bitmap.height)) : 1;
  const width = Math.max(1, Math.round(bitmap.width * scale));
  const height = Math.max(1, Math.round(bitmap.height * scale));
  const result = cached?.canvas ?? surface(width, height);
  if (result.width !== width) result.width = width;
  if (result.height !== height) result.height = height;
  const target = result.getContext("2d");
  target.clearRect(0, 0, width, height);
  target.drawImage(bitmap, 0, 0, width, height);
  if (adjustments) applyColorAdjustments(target, width, height, adjustments);
  if (feather) {
    // Both ramps have the same pixel width, even on a non-square layer.
    const radius = Math.min(width, height) * feather / 200;
    target.globalCompositeOperation = "destination-in";
    for (const [x, y] of [[width, 0], [0, height]]) {
      const stop = radius / (x || y);
      const mask = target.createLinearGradient(0, 0, x, y);
      mask.addColorStop(0, "transparent");
      mask.addColorStop(stop, "#000");
      mask.addColorStop(1 - stop, "#000");
      mask.addColorStop(1, "transparent");
      target.fillStyle = mask;
      target.fillRect(0, 0, width, height);
    }
    target.globalCompositeOperation = "source-over";
  }
  if (preview) {
    layerEffectPreviews.delete(layer.id);
    layerEffectPreviews.set(layer.id, { bitmap, feather, adjustments, canvas: result });
    if (layerEffectPreviews.size > MAX_LAYER_EFFECT_PREVIEWS) layerEffectPreviews.delete(layerEffectPreviews.keys().next().value);
  }
  return result;
}

function borderWidth(bitmap) {
  return Math.min(bitmap.width, bitmap.height) * .025;
}

function drawLayer(target, layer, offsetX = 0, offsetY = 0, pulse = 1, preview = false) {
  const { bitmap } = layer;
  const matrix = layerMatrix(layer);
  target.save();
  target.transform(matrix.a, matrix.b, matrix.c, matrix.d, matrix.e + offsetX, matrix.f + offsetY);
  target.drawImage(layerEffectsBitmap(layer, preview), 0, 0, bitmap.width, bitmap.height);
  if (layer.pulseBorder) {
    const border = borderWidth(bitmap);
    target.globalAlpha *= pulse;
    target.fillStyle = layer.borderColor ?? DEFAULT_BORDER_COLOR;
    target.beginPath();
    target.rect(0, 0, bitmap.width, bitmap.height);
    target.rect(border, border, bitmap.width - 2 * border, bitmap.height - 2 * border);
    target.fill("evenodd");
  }
  target.restore();
}

function layerAt(pos) {
  for (let index = state.layers.length - 1; index >= 0; index--) {
    const layer = state.layers[index];
    if (!layer.visible || layer.opacity <= 0) continue;
    const { bitmap } = layer;
    const { x, y } = layerMatrix(layer).invertSelf().transformPoint(pos);
    if (x < 0 || y < 0 || x >= bitmap.width || y >= bitmap.height) continue;
    const dx = Math.min(x, bitmap.width - x);
    const dy = Math.min(y, bitmap.height - y);
    if (layer.pulseBorder && Math.min(dx, dy) <= borderWidth(bitmap)) return layer;
    const radius = Math.min(bitmap.width, bitmap.height) * (layer.feather ?? 0) / 200;
    const fade = radius ? Math.min(1, dx / radius) * Math.min(1, dy / radius) : 1;
    const alpha = bitmap.getContext("2d").getImageData(Math.floor(x), Math.floor(y), 1, 1).data[3];
    if (alpha * fade * layer.opacity >= 1) return layer;
  }
  return null;
}

function renderLayerArea(layer, bounds) {
  const result = surface(bounds.width, bounds.height);
  drawLayer(result.getContext("2d"), layer, -bounds.x, -bounds.y);
  return result;
}

function renderComposite(target, source = state, white = false, pulse = 1, preview = false) {
  target.clearRect(0, 0, source.width, source.height);
  for (const layer of source.layers) {
    if (!layer.visible || layer.opacity <= 0) continue;
    target.globalAlpha = layer.opacity;
    drawLayer(target, layer, 0, 0, pulse, preview);
  }
  target.globalAlpha = 1;
  if (source.adjustments) applyColorAdjustments(target, target.canvas.width, target.canvas.height, source.adjustments);
  if (white) {
    target.save();
    target.globalCompositeOperation = "destination-over";
    target.fillStyle = "#fff";
    target.fillRect(0, 0, source.width, source.height);
    target.restore();
  }
}

function paint(time = performance.now()) {
  if (!state.width) return;
  const animate = !reducedMotion.matches && !document.hidden && !$("editor").hidden &&
    state.layers.some(layer => layer.visible && layer.opacity > 0 && layer.pulseBorder);
  const scale = animate || state.adjustments ? Math.min(1, Math.sqrt(MAX_EFFECT_PREVIEW_PIXELS / (state.width * state.height))) : 1;
  const width = Math.max(1, Math.round(state.width * scale));
  const height = Math.max(1, Math.round(state.height * scale));
  if (canvas.width !== width || canvas.height !== height) {
    canvas.width = width;
    canvas.height = height;
  }
  const pulse = animate ? .65 + .35 * Math.cos(time * 2 * Math.PI / 1600) : 1;
  ctx.setTransform(width / state.width, 0, 0, height / state.height, 0, 0);
  renderComposite(ctx, state, false, pulse, true);
  if (animate) schedulePaint();
}

let paintFrame = 0;
function schedulePaint() {
  if (paintFrame) return;
  paintFrame = requestAnimationFrame(time => {
    paintFrame = 0;
    paint(time);
  });
}

function redrawSelection() {
  const box = $("selection");
  box.hidden = !selection || !selection.width || !selection.height;
  box.classList.toggle("crop", tool === "crop");
  if (!box.hidden) {
    Object.assign(box.style, {
      left: `${selection.x * zoom}px`, top: `${selection.y * zoom}px`,
      width: `${selection.width * zoom}px`, height: `${selection.height * zoom}px`
    });
  }
  $("crop-apply").disabled = box.hidden;
  $("crop-detail").textContent = box.hidden ? "Drag to choose a crop" : `${selection.width} × ${selection.height} px`;
}

function sizeCanvas() {
  if (!state.width || !stage.clientWidth || !stage.clientHeight) return;
  if (fit) {
    const space = getComputedStyle($("canvas-space"));
    const horizontal = parseFloat(space.paddingLeft) + parseFloat(space.paddingRight);
    const vertical = parseFloat(space.paddingTop) + parseFloat(space.paddingBottom);
    zoom = Math.max(.005, Math.min(
      1, Math.max(1, stage.clientWidth - horizontal) / state.width,
      Math.max(1, stage.clientHeight - vertical) / state.height
    ));
  }
  frame.style.width = `${state.width * zoom}px`;
  frame.style.height = `${state.height * zoom}px`;
  $("zoom-value").textContent = `${Math.max(1, Math.round(zoom * 100))}%`;
  redrawSelection();
  redrawTransform();
}

function zoomBy(multiplier) {
  if (!state.width) return;
  const bounds = frame.getBoundingClientRect();
  const viewport = stage.getBoundingClientRect();
  const centerX = (viewport.left + stage.clientWidth / 2 - bounds.left) / zoom;
  const centerY = (viewport.top + stage.clientHeight / 2 - bounds.top) / zoom;
  fit = false;
  zoom = clamp(zoom * multiplier, .005, 5);
  sizeCanvas();
  const next = frame.getBoundingClientRect();
  stage.scrollLeft += next.left - viewport.left + centerX * zoom - stage.clientWidth / 2;
  stage.scrollTop += next.top - viewport.top + centerY * zoom - stage.clientHeight / 2;
}

function adjustmentTarget(layer = activeLayer()) {
  return adjustmentScope === "layer" && layer ? layer : state;
}

function updateAdjustmentControls(layer) {
  const target = adjustmentTarget(layer);
  const layerScope = target !== state;
  $("layer-effects").hidden = !state.width;
  $("effect-layer-controls").hidden = !layerScope;
  $("adjust-layer").setAttribute("aria-pressed", String(layerScope));
  $("adjust-image").setAttribute("aria-pressed", String(!layerScope));
  $("adjust-layer").disabled = !layer || busy;
  $("adjust-image").disabled = !state.width || busy;
  $("reset-adjustments").disabled = !target.adjustments || busy;
  for (const name of Object.keys(COLOR_ADJUSTMENTS)) {
    const amount = target.adjustments?.[name] ?? 0;
    const control = $("adjust-" + name);
    control.value = amount;
    control.disabled = !state.width || busy;
    $("adjust-" + name + "-value").textContent = amount + (name === "hue" ? "°" : "%");
  }
}

function updateControls() {
  const layer = activeLayer();
  const index = state.layers.indexOf(layer);
  const lower = state.layers[index - 1];
  const name = currentName();
  const saveCopy = state.photoId && state.name !== name;
  const saved = state.photoId && change === savedChange && !saveCopy;
  $("document-detail").textContent = !state.width ? "No photo open" :
    saved ? "Saved to your account" :
    state.photoId || state.name !== name ? "Unsaved changes" : dimensionText();
  $("status-detail").textContent = state.width ?
    `${dimensionText()} · ${state.layers.length} ${state.layers.length === 1 ? "layer" : "layers"}` : "";
  $("undo").disabled = !undo.length || busy;
  $("redo").disabled = !redo.length || busy;
  const saveButton = $("save");
  const saveLabel = saveCopy ? "Save copy" : "Save image";
  saveButton.disabled = !state.width || busy;
  saveButton.setAttribute("aria-label", saveLabel);
  saveButton.title = saveCopy ? "Save as a new image" : saveLabel;
  $("save-label").textContent = saveLabel;
  $("export").disabled = !state.width || busy;
  $("copy").disabled = !layer || busy;
  $("blank-layer").disabled = !state.width || busy;
  $("text-tool").disabled = !state.width || busy;
  $("add-text").disabled = !state.width || busy;
  $("edit-text").hidden = !layer?.text;
  $("edit-text").disabled = busy;
  $("merge").disabled = !lower || layer.visible !== lower.visible || busy;
  $("merge").title = lower && layer.visible !== lower.visible ? "Set both layers to the same visibility before merging" : "Merge layer down";
  $("photo-name").disabled = !state.width || busy;
  $("open").disabled = busy;
  const upload = state.width ? "Add image layer" : "Upload image";
  $("open").setAttribute("aria-label", upload);
  $("open").title = upload;
  $("open-label").textContent = state.width ? "Add image" : upload;
  updateAdjustmentControls(layer);
  $("feather").disabled = !layer || busy;
  $("feather").value = layer?.feather ?? 0;
  $("feather-value").textContent = `${$("feather").value}%`;
  $("pulse-border").checked = Boolean(layer?.pulseBorder);
  $("pulse-border").disabled = !layer || busy;
  $("border-color").value = layer?.borderColor ?? DEFAULT_BORDER_COLOR;
  $("border-color").disabled = !layer?.pulseBorder || busy;
  $("erase-strength").disabled = busy;
  $("brush-size").disabled = busy;
  $("gallery-upload").disabled = busy;
  $("gallery-project").disabled = busy;
  $("empty-project").disabled = busy;
  $("add-layer").disabled = busy;
  $("paste").disabled = busy;
  $("zoom-in").disabled = !state.width;
  $("zoom-out").disabled = !state.width;
  $("fit").disabled = !state.width;
  for (const input of $("layer-list").querySelectorAll(".layer-edit")) input.disabled = busy;
  redrawTransform(true);
  syncCardImageAvailability();
}

function actionButton(className, label, image) {
  const button = document.createElement("button");
  button.type = "button";
  button.className = className;
  button.title = label;
  button.setAttribute("aria-label", label);
  button.innerHTML = icon(image);
  return button;
}

function renameLayer(layer, button) {
  const input = document.createElement("input");
  input.className = "rename";
  input.value = layer.name;
  input.maxLength = 100;
  input.setAttribute("aria-label", "Layer name");
  button.replaceWith(input);
  let cancelled = false;
  input.addEventListener("keydown", event => {
    if (event.key === "Escape") cancelled = true;
    if (event.key === "Enter" || cancelled) input.blur();
  });
  input.addEventListener("blur", () => {
    const name = input.value.trim();
    if (!cancelled && name && name !== layer.name) {
      const before = snapshot();
      layer.name = name;
      commit(before);
    } else {
      input.replaceWith(button);
      if (cancelled) button.focus();
    }
  }, { once: true });
  input.focus();
  input.select();
}

function reorder(id, targetId, after) {
  if (gesture || busy) return;
  finishPropertyEdit();
  const layers = [...state.layers].reverse();
  const source = layers.findIndex(layer => layer.id === id);
  if (source < 0 || id === targetId) return;
  const [layer] = layers.splice(source, 1);
  const target = layers.findIndex(item => item.id === targetId);
  if (target < 0 || target + Number(after) === source) return;
  const before = snapshot();
  layers.splice(target + Number(after), 0, layer);
  state.layers = layers.reverse();
  state.activeId = id;
  commit(before);
}

function renderLayers() {
  const list = $("layer-list");
  let focusId, focusClass;
  restoreFocus((id, className) => { focusId = id; focusClass = className; });
  const fragment = document.createDocumentFragment();
  for (const layer of [...state.layers].reverse()) {
    const row = document.createElement("div");
    row.className = `layer-row${layer.id === state.activeId ? " active" : ""}`;
    row.dataset.id = layer.id;
    const visibility = actionButton("icon-button visibility", layer.visible ? `Hide ${layer.name}` : `Show ${layer.name}`, layer.visible ? "eye" : "hidden");
    visibility.addEventListener("click", () => {
      if (busy || gesture) return;
      finishPropertyEdit();
      const before = snapshot();
      layer.visible = !layer.visible;
      commit(before);
    });
    const thumbnail = surface(84, 72);
    thumbnail.className = "thumbnail";
    thumbnail.setAttribute("aria-hidden", "true");
    const bounds = layerBounds(layer);
    const scale = Math.min(84 / bounds.width, 72 / bounds.height);
    const thumbContext = thumbnail.getContext("2d");
    thumbContext.scale(scale, scale);
    drawLayer(thumbContext, layer, (84 / scale - bounds.width) / 2 - bounds.x, (72 / scale - bounds.height) / 2 - bounds.y, 1, true);
    const details = document.createElement("div");
    const name = document.createElement("button");
    name.className = "layer-name";
    name.textContent = layer.name;
    name.title = `${layer.name} (double-click to ${layer.text ? "edit text" : "rename"})`;
    name.setAttribute("aria-pressed", String(layer.id === state.activeId));
    const type = document.createElement("span");
    type.className = "layer-type";
    type.textContent = layer.visible ? layer.type : "Hidden";
    const actions = document.createElement("div");
    actions.className = "layer-row-actions";
    const copy = actionButton("icon-button layer-edit duplicate-layer", `Duplicate layer ${layer.name}`, "copy");
    const remove = actionButton("icon-button layer-edit delete-layer", `Delete layer ${layer.name}`, "trash");
    copy.addEventListener("click", () => duplicateLayer(layer));
    remove.addEventListener("click", () => removeLayer(layer));
    const grip = actionButton("layer-grip layer-edit", `Actions for ${layer.name}`, "grip");
    grip.draggable = true;
    grip.setAttribute("aria-haspopup", "true");
    grip.addEventListener("click", event => {
      event.stopPropagation();
      showLayerActions(layer, grip);
    });
    const opacity = document.createElement("label");
    opacity.className = "row-opacity";
    const opacitySlider = document.createElement("input");
    opacitySlider.type = "range";
    opacitySlider.className = "layer-edit";
    opacitySlider.min = "0";
    opacitySlider.max = "100";
    opacitySlider.value = Math.round(layer.opacity * 100);
    opacitySlider.setAttribute("aria-label", `Opacity for ${layer.name}`);
    const opacityValue = document.createElement("output");
    opacityValue.textContent = `${opacitySlider.value}%`;
    opacitySlider.addEventListener("input", () => {
      setPhotoProperty(layer, "opacity", opacitySlider.valueAsNumber / 100);
      opacityValue.textContent = `${Math.round(layer.opacity * 100)}%`;
    });
    opacitySlider.addEventListener("change", finishPropertyEdit);
    opacitySlider.addEventListener("blur", finishPropertyEdit);
    opacity.append("Opacity", opacitySlider, opacityValue);
    row.addEventListener("click", event => {
      if (event.target.closest(".visibility, .row-opacity, .layer-row-actions, input") || busy || layer.id === state.activeId) return;
      setActive(layer.id);
    });
    row.addEventListener("dblclick", event => {
      if (!event.target.closest(".layer-name") || busy) return;
      if (layer.text) showTextDialog(layer);
      else renameLayer(layer, name);
    });
    row.addEventListener("keydown", event => {
      if (!event.altKey || !["ArrowUp", "ArrowDown"].includes(event.key) || busy) return;
      event.preventDefault();
      const down = event.key === "ArrowDown";
      const target = state.layers[state.layers.indexOf(layer) + (down ? -1 : 1)];
      if (target) reorder(layer.id, target.id, down);
    });
    grip.addEventListener("dragstart", event => {
      if (busy || gesture) { event.preventDefault(); return; }
      draggedId = layer.id;
      event.dataTransfer.setData("application/x-stillroom-layer", layer.id);
      event.dataTransfer.effectAllowed = "move";
      closeLayerActions();
    });
    row.addEventListener("dragover", event => {
      if (!draggedId) return;
      event.preventDefault();
      const after = event.clientY > row.getBoundingClientRect().top + row.offsetHeight / 2;
      row.classList.toggle("drop-before", !after);
      row.classList.toggle("drop-after", after);
    });
    row.addEventListener("dragleave", event => {
      if (!row.contains(event.relatedTarget)) row.classList.remove("drop-before", "drop-after");
    });
    row.addEventListener("drop", event => {
      if (!draggedId) return;
      event.preventDefault();
      const after = row.classList.contains("drop-after");
      const id = draggedId;
      clearDrag();
      reorder(id, layer.id, after);
    });
    details.append(name, type);
    actions.append(copy, remove, grip);
    row.append(visibility, thumbnail, details, actions, opacity);
    fragment.append(row);
  }
  list.replaceChildren(fragment);
  if (focusId && focusClass) {
    const row = [...list.children].find(item => item.dataset.id === focusId);
    [...(row?.querySelectorAll("button, input") ?? [])].find(item => item.className === focusClass)?.focus({ preventScroll: true });
  }
}

let layerActions = null;
function closeLayerActions() {
  if (layerActions) layerActions.remove();
  layerActions = null;
}
function showLayerActions(layer, grip) {
  const open = layerActions?.dataset.layerId === layer.id;
  closeLayerActions();
  if (open || busy || gesture) return;
  const menu = document.createElement("div");
  menu.className = "popup layer-actions";
  menu.dataset.layerId = layer.id;
  const index = state.layers.indexOf(layer);
  const options = [
    ["Rename layer", () => renameLayer(layer, grip.closest(".layer-row").querySelector(".layer-name")), true],
    ["Move up", () => reorder(layer.id, state.layers[index + 1].id, false), index < state.layers.length - 1],
    ["Move down", () => reorder(layer.id, state.layers[index - 1].id, true), index > 0]
  ];
  if (layer.text) options.unshift(["Edit text", () => showTextDialog(layer), true]);
  for (const [label, run, enabled] of options) {
    const item = document.createElement("button");
    item.textContent = label;
    item.disabled = !enabled;
    item.addEventListener("click", () => { closeLayerActions(); run(); });
    menu.append(item);
  }
  const box = grip.getBoundingClientRect();
  menu.style.top = `${Math.max(4, Math.min(box.bottom + 4, window.innerHeight - options.length * 36 - 12))}px`;
  menu.style.right = `${Math.max(5, window.innerWidth - box.right)}px`;
  layerActions = menu;
  document.body.append(menu);
  menu.firstElementChild.focus();
}

function render() {
  frame.classList.toggle("ready", !!state.width);
  $("empty-document").hidden = !!state.width;
  paint();
  sizeCanvas();
  renderLayers();
  updateControls();
}

function setTool(next) {
  if (gesture) return;
  if (tool !== next) selection = null;
  tool = next;
  canvas.dataset.tool = tool;
  canvas.closest(".work-area").classList.toggle("transforming", tool === "transform");
  canvas.closest(".work-area").classList.toggle("erasing", tool === "erase");
  $("brush-ring").hidden = true;
  for (const button of document.querySelectorAll("[data-tool].tool")) {
    const selected = button.dataset.tool === tool;
    button.classList.toggle("active", selected);
    button.setAttribute("aria-pressed", String(selected));
  }
  $("tool-options").hidden = !["crop", "erase", "transform"].includes(tool);
  $("crop-options").hidden = tool !== "crop";
  $("erase-options").hidden = tool !== "erase";
  const hints = {
    move: "Click to select a layer. Drag to move the selected layer.",
    select: "Drag to select an area to copy",
    crop: "Drag to choose a crop",
    transform: "Drag a corner to resize, or the round handle to rotate. Hold Shift to constrain.",
    erase: "Drag to erase from the selected layer",
    pan: "Drag to pan the workspace"
  };
  $("status-text").textContent = hints[tool];
  sizeCanvas();
  redrawTransform(true);
  redrawSelection();
}

function notify(message, error = false) {
  $("toast-text").textContent = message;
  $("toast").firstElementChild.innerHTML = icon(error ? "help" : "check");
  $("toast").hidden = false;
  clearTimeout(toastTimer);
  toastTimer = setTimeout(() => { $("toast").hidden = true; }, error ? 5500 : 2700);
}

function point(event) {
  const bounds = canvas.getBoundingClientRect();
  return {
    x: (event.clientX - bounds.left) * state.width / bounds.width,
    y: (event.clientY - bounds.top) * state.height / bounds.height
  };
}

function redrawTransform(syncFields = false) {
  const layer = activeLayer();
  const visible = tool === "transform" && !!layer && !busy;
  const box = $("transform-box");
  box.hidden = !visible || !layer.visible;
  $("transform-options").hidden = !visible;
  if (tool === "transform") $("tool-options").hidden = !visible;
  if (!visible) return;
  const { width, height, angle } = layerSize(layer);
  if (syncFields) {
    $("layer-width").value = Math.round(width);
    $("layer-height").value = Math.round(height);
    $("layer-angle").value = Math.round(angle);
  }
  if (box.hidden) return;
  Object.assign(box.style, {
    left: `${layer.x * zoom}px`, top: `${layer.y * zoom}px`,
    width: `${width * zoom}px`, height: `${height * zoom}px`,
    transform: `rotate(${angle}deg)`
  });
}

function normalizeAngle(angle) {
  return ((Math.round(angle) + 180) % 360 + 360) % 360 - 180;
}

function transformLayer(layer, width, height, angle, center) {
  layer.viewWidth = width;
  layer.viewHeight = height;
  layer.angle = normalizeAngle(angle);
  layer.x = center.x - width / 2;
  layer.y = center.y - height / 2;
}

function applyLayerTransform(width, height, angle) {
  const layer = activeLayer();
  if (!layer || gesture || busy) return;
  const old = layerSize(layer);
  if (width === old.width && height === old.height && normalizeAngle(angle) === old.angle) return;
  finishPropertyEdit();
  const before = snapshot();
  transformLayer(layer, width, height, angle, centerOf(layer, old));
  commit(before);
}

function applyTransformField(event) {
  const layer = activeLayer();
  if (!layer || gesture || busy) return;
  const { width, height, angle } = layerSize(layer);
  const value = event.target.valueAsNumber;
  if (!Number.isFinite(value)) {
    redrawTransform(true);
    return;
  }
  const dimension = clamp(Math.round(value), 1, 8192);
  applyLayerTransform(
    event.target.id === "layer-width" ? dimension : width,
    event.target.id === "layer-height" ? dimension : height,
    event.target.id === "layer-angle" ? value : angle
  );
  redrawTransform(true);
}

function fitCanvasToLayer() {
  const layer = activeLayer();
  if (!layer || gesture || busy) return;
  const bounds = layerBounds(layer, false);
  try { safeSize(bounds.width, bounds.height); }
  catch (error) { notify(error.message, true); return; }
  if (!bounds.x && !bounds.y && state.width === bounds.width && state.height === bounds.height) return;
  finishPropertyEdit();
  const before = snapshot();
  state.width = bounds.width;
  state.height = bounds.height;
  for (const item of state.layers) {
    item.x -= bounds.x;
    item.y -= bounds.y;
  }
  fit = true;
  commit(before);
  notify("Canvas resized to layer");
}

function startTransform(event) {
  const layer = activeLayer();
  if (!layer?.visible || busy || gesture || event.button !== 0) return;
  finishPropertyEdit();
  event.preventDefault();
  const target = event.currentTarget;
  target.setPointerCapture(event.pointerId);
  const start = point(event);
  const size = layerSize(layer);
  gesture = {
    pointerId: event.pointerId, tool: "transform", layer, start,
    handle: target.dataset.handle, size, center: centerOf(layer, size), before: snapshot()
  };
}

function moveTransform(event, pos) {
  const { start, layer, handle, size, center } = gesture;
  let { width, height, angle } = size;
  let nextCenter = center;
  if (handle === "rotate") {
    const fromAngle = Math.atan2(start.y - center.y, start.x - center.x);
    const toAngle = Math.atan2(pos.y - center.y, pos.x - center.x);
    angle = normalizeAngle(angle + (toAngle - fromAngle) * 180 / Math.PI);
    if (event.shiftKey) angle = normalizeAngle(Math.round(angle / 15) * 15);
  } else {
    const horizontal = handle.endsWith("e") ? 1 : -1;
    const vertical = handle.startsWith("s") ? 1 : -1;
    const offset = rotateOffset(pos.x - start.x, pos.y - start.y, -angle);
    width = clamp(Math.round(width + horizontal * offset.x), 1, 8192);
    height = clamp(Math.round(height + vertical * offset.y), 1, 8192);
    if (event.shiftKey) {
      const useWidth = Math.abs(width / size.width - 1) >= Math.abs(height / size.height - 1);
      const ratio = clamp(useWidth ? width / size.width : height / size.height,
        1 / Math.min(size.width, size.height), 8192 / Math.max(size.width, size.height));
      width = Math.round(size.width * ratio);
      height = Math.round(size.height * ratio);
    }
    const shift = rotateOffset(horizontal * (width - size.width) / 2, vertical * (height - size.height) / 2, angle);
    nextCenter = { x: center.x + shift.x, y: center.y + shift.y };
  }
  transformLayer(layer, width, height, angle, nextCenter);
  gesture.changed = width !== size.width || height !== size.height || Math.abs(angle - size.angle) > 1e-6;
  redrawTransform(true);
  schedulePaint();
}

function area(start, end) {
  const x = clamp(Math.floor(Math.min(start.x, end.x)), 0, state.width);
  const y = clamp(Math.floor(Math.min(start.y, end.y)), 0, state.height);
  return {
    x, y,
    width: clamp(Math.ceil(Math.max(start.x, end.x)), x, state.width) - x,
    height: clamp(Math.ceil(Math.max(start.y, end.y)), y, state.height) - y
  };
}

function drawEraser(stroke, from, to) {
  const { layer, brush, strength, inverse, source, path } = stroke;
  if (from.x !== to.x || from.y !== to.y) {
    path.lineTo(to.x, to.y);
    stroke.hasLine = true;
  }
  const radius = brush / 2;
  const left = Math.min(from.x, to.x) - radius;
  const right = Math.max(from.x, to.x) + radius;
  const top = Math.min(from.y, to.y) - radius;
  const bottom = Math.max(from.y, to.y) + radius;
  const corners = [
    inverse.transformPoint({ x: left, y: top }), inverse.transformPoint({ x: right, y: top }),
    inverse.transformPoint({ x: left, y: bottom }), inverse.transformPoint({ x: right, y: bottom })
  ];
  const x = Math.max(0, Math.floor(Math.min(...corners.map(point => point.x))) - 1);
  const y = Math.max(0, Math.floor(Math.min(...corners.map(point => point.y))) - 1);
  const width = Math.min(source.width, Math.ceil(Math.max(...corners.map(point => point.x))) + 1) - x;
  const height = Math.min(source.height, Math.ceil(Math.max(...corners.map(point => point.y))) + 1) - y;
  if (width <= 0 || height <= 0) return;
  if (!stroke.changed) layer.bitmap = duplicate(source);
  stroke.changed = true;
  const mask = stroke.mask ??= surface(width, height);
  if (mask.width < width) mask.width = width;
  if (mask.height < height) mask.height = height;
  const maskContext = mask.getContext("2d");
  maskContext.clearRect(0, 0, width, height);
  maskContext.save();
  maskContext.setTransform(inverse.a, inverse.b, inverse.c, inverse.d, inverse.e - x, inverse.f - y);
  maskContext.globalAlpha = strength;
  maskContext.lineWidth = brush;
  maskContext.lineCap = "round";
  maskContext.lineJoin = "round";
  if (stroke.hasLine) {
    maskContext.stroke(path);
  } else {
    const dot = new Path2D();
    dot.arc(to.x, to.y, radius, 0, Math.PI * 2);
    maskContext.fill(dot);
  }
  maskContext.restore();
  // Reapply the stroke mask to the original pixels in this region, so a
  // crossing uses the chosen strength once during the stroke.
  const target = layer.bitmap.getContext("2d");
  target.save();
  target.clearRect(x, y, width, height);
  target.drawImage(source, x, y, width, height, x, y, width, height);
  target.globalCompositeOperation = "destination-out";
  target.drawImage(mask, 0, 0, width, height, x, y, width, height);
  target.restore();
  const preview = layerEffectPreviews.get(layer.id);
  if (preview) preview.bitmap = null;
  schedulePaint();
}

function positionBrush(pos) {
  const ring = $("brush-ring");
  ring.hidden = tool !== "erase";
  if (ring.hidden) return;
  const size = Math.max(4, Number($("brush-size").value) * zoom);
  Object.assign(ring.style, {
    left: `${pos.x * zoom}px`, top: `${pos.y * zoom}px`,
    width: `${size}px`, height: `${size}px`
  });
}

function startGesture(event) {
  if (busy || !state.width || event.button !== 0 || gesture) return;
  let layer = activeLayer();
  const canvasTool = tool === "transform" ? "move" : tool;
  const pos = point(event);
  if (canvasTool === "move" && !layer?.visible) {
    layer = layerAt(pos);
    if (!layer) return;
    setActive(layer.id);
  }
  if (canvasTool === "erase" && !layer?.visible) {
    notify("Choose a visible layer first.", true);
    return;
  }
  if (canvasTool === "erase" && layer.text) {
    notify("Select an image layer to erase, or use Edit text.", true);
    return;
  }
  const strength = $("erase-strength").valueAsNumber / 100;
  if (canvasTool === "erase" && strength === 0) return;
  finishPropertyEdit();
  event.preventDefault();
  canvas.setPointerCapture(event.pointerId);
  gesture = { pointerId: event.pointerId, tool: canvasTool, layer, start: pos, last: pos };
  if (tool === "pan") {
    gesture.scroll = { x: stage.scrollLeft, y: stage.scrollTop, clientX: event.clientX, clientY: event.clientY };
  } else if (tool === "crop" || tool === "select") {
    gesture.selection = selection;
    selection = null;
    redrawSelection();
  } else {
    gesture.before = snapshot();
    gesture.layerX = layer.x;
    gesture.layerY = layer.y;
    gesture.bounds = layerBounds(layer);
    if (tool === "erase") {
      gesture.source = layer.bitmap;
      gesture.brush = $("brush-size").valueAsNumber;
      gesture.strength = strength;
      gesture.inverse = layerMatrix(layer).invertSelf();
      gesture.path = new Path2D();
      gesture.path.moveTo(pos.x, pos.y);
      drawEraser(gesture, pos, pos);
    }
  }
}

function moveGesture(event) {
  const pos = point(event);
  positionBrush(pos);
  if (!gesture || event.pointerId !== gesture.pointerId) return;
  const { start, layer, scroll } = gesture;
  if (gesture.tool === "pan") {
    stage.scrollLeft = scroll.x + scroll.clientX - event.clientX;
    stage.scrollTop = scroll.y + scroll.clientY - event.clientY;
  } else if (gesture.tool === "crop" || gesture.tool === "select") {
    selection = area(start, pos);
    redrawSelection();
  } else if (gesture.tool === "erase") {
    if (gesture.last.x !== pos.x || gesture.last.y !== pos.y) drawEraser(gesture, gesture.last, pos);
    gesture.last = pos;
  } else if (gesture.tool === "transform") {
    moveTransform(event, pos);
  } else if (gesture.tool === "move") {
    if (!gesture.moved && Math.hypot(pos.x - start.x, pos.y - start.y) * zoom < 3) return;
    gesture.moved = true;
    const { bounds, layerX, layerY } = gesture;
    layer.x = layerX + clamp(Math.round(pos.x - start.x), Math.min(0, 1 - bounds.x - bounds.width), Math.max(0, state.width - 1 - bounds.x));
    layer.y = layerY + clamp(Math.round(pos.y - start.y), Math.min(0, 1 - bounds.y - bounds.height), Math.max(0, state.height - 1 - bounds.y));
    gesture.changed = layer.x !== gesture.layerX || layer.y !== gesture.layerY;
    redrawTransform();
    schedulePaint();
  }
}

function finishGesture(event, cancel = false) {
  if (!gesture || gesture.pointerId !== event.pointerId) return;
  if (!cancel) moveGesture(event);
  const ended = gesture;
  gesture = null;
  if (cancel) {
    if (ended.before) state.layers = ended.before.layers;
    if (ended.tool === "crop" || ended.tool === "select") selection = ended.selection;
    render();
  } else if (ended.changed) {
    commit(ended.before);
  } else if (ended.tool === "move" && !ended.moved) {
    const picked = layerAt(ended.start);
    if (picked) setActive(picked.id);
  }
  if (event.pointerType !== "mouse") $("brush-ring").hidden = true;
}

function crop() {
  if (!selection?.width || !selection?.height || gesture || busy) return;
  finishPropertyEdit();
  const before = snapshot();
  const bounds = selection;
  state.layers = state.layers.map(layer => {
    if (layer.text || layer.feather || layer.pulseBorder || layer.adjustments) return { ...layer, x: layer.x - bounds.x, y: layer.y - bounds.y };
    const image = layerBounds(layer);
    const x = Math.max(image.x, bounds.x);
    const y = Math.max(image.y, bounds.y);
    const width = Math.min(image.x + image.width, bounds.x + bounds.width) - x;
    const height = Math.min(image.y + image.height, bounds.y + bounds.height) - y;
    if (width <= 0 || height <= 0) {
      return { ...layer, bitmap: surface(1, 1), viewWidth: 1, viewHeight: 1, angle: 0, x: 0, y: 0 };
    }
    return {
      ...layer, bitmap: renderLayerArea(layer, { x, y, width, height }), viewWidth: width, viewHeight: height,
      angle: 0, x: x - bounds.x, y: y - bounds.y
    };
  });
  state.width = bounds.width;
  state.height = bounds.height;
  fit = true;
  setTool("move");
  commit(before);
  notify("Photo cropped");
}

function mergeDown() {
  const upper = activeLayer();
  const index = state.layers.indexOf(upper);
  const lower = state.layers[index - 1];
  if (!lower || upper.visible !== lower.visible || busy || gesture) return;
  finishPropertyEdit();
  const before = snapshot();
  const bitmap = surface(state.width, state.height);
  renderComposite(bitmap.getContext("2d"), {
    width: state.width, height: state.height,
    layers: [{ ...lower, visible: true }, { ...upper, visible: true }]
  });
  const merged = layerRecord(bitmap, lower.name, "Merged layer");
  merged.visible = lower.visible;
  state.layers.splice(index - 1, 2, merged);
  state.activeId = merged.id;
  commit(before);
  notify("Layers merged");
}

function duplicateLayer(layer) {
  const index = state.layers.indexOf(layer);
  if (index < 0 || busy || gesture) return;
  finishPropertyEdit();
  const before = snapshot();
  const copy = { ...layer, id: makeId(), name: `${layer.name.slice(0, 95)} copy` };
  state.layers.splice(index + 1, 0, copy);
  state.activeId = copy.id;
  commit(before);
  notify("Layer duplicated");
}

function removeLayer(layer) {
  const index = state.layers.indexOf(layer);
  if (index < 0 || busy || gesture) return;
  finishPropertyEdit();
  const before = snapshot();
  state.layers.splice(index, 1);
  if (state.activeId === layer.id) state.activeId = state.layers[Math.max(0, index - 1)]?.id ?? null;
  commit(before);
  notify("Layer deleted");
}

function encode(bitmap, type = "image/png") {
  return new Promise((resolve, reject) => {
    bitmap.toBlob(blob => blob ? resolve(blob) : reject(new Error("The browser could not encode this image.")), type, .92);
  });
}

function initialize(width, height, name, layers, photoId = null, activeId = layers.at(-1)?.id ?? null, adjustments = null) {
  undo.length = 0;
  redo.length = 0;
  change = Symbol();
  savedChange = change;
  pendingPhotoSave = null;
  selection = null;
  propertyEdit = null;
  adjustmentScope = "layer";
  layerEffectPreviews.clear();
  fit = true;
  Object.assign(state, { width, height, name, layers, activeId, photoId, adjustments });
  $("photo-name").value = name;
  setTool("move");
  render();
}

function loadImage(url) {
  return new Promise((resolve, reject) => {
    const image = new Image();
    image.onload = () => resolve(image);
    image.onerror = () => reject(new Error("This image format could not be opened."));
    image.src = url;
  });
}

function safeSize(width, height) {
  if (!Number.isInteger(width) || !Number.isInteger(height) || width < 1 || height < 1) {
    throw new Error("This image has invalid dimensions.");
  }
  if (width > 8192 || height > 8192 || width * height > MAX_PIXELS) {
    throw new Error("Choose an image below 32 megapixels and 8,192 pixels per side.");
  }
}

async function bitmapFrom(blob) {
  const url = URL.createObjectURL(blob);
  try {
    const image = await loadImage(url);
    safeSize(image.naturalWidth, image.naturalHeight);
    const result = surface(image.naturalWidth, image.naturalHeight);
    result.getContext("2d").drawImage(image, 0, 0);
    return result;
  } finally {
    URL.revokeObjectURL(url);
  }
}

function addBitmaps(items, replace = false) {
  if (!items.length) return;
  finishPropertyEdit();
  if (!state.width || replace) {
    const first = items[0];
    const initial = layerRecord(first.bitmap, first.name);
    initialize(first.bitmap.width, first.bitmap.height, first.name, [initial]);
    items = items.slice(1);
    if (!items.length) return;
  }
  const before = snapshot();
  for (const { bitmap, name, position } of items) {
    const x = position?.x ?? Math.round((state.width - bitmap.width) / 2);
    const y = position?.y ?? Math.round((state.height - bitmap.height) / 2);
    const layer = layerRecord(bitmap, name, "Image layer", x, y);
    state.layers.push(layer);
    state.activeId = layer.id;
  }
  setTool("move");
  commit(before);
}

function currentName() { return $("photo-name").value.trim() || "Untitled photo"; }
function canReplace() {
  return !state.width || (state.photoId && change === savedChange && state.name === currentName()) ||
    confirm("Replace the open photo? Unsaved edits will be lost.");
}

async function importFiles(files, replace = false) {
  if (busy || gesture || !files.length || (replace && !canReplace())) return;
  const adding = state.width && !replace;
  busy = true;
  updateControls();
  const imported = [];
  let issue;
  try {
    for (const file of files) {
      try {
        const bitmap = await bitmapFrom(file);
        imported.push({ bitmap, name: (file.name ?? "").replace(/\.[^.]+$/, "").slice(0, 100) || "Pasted image" });
      } catch (error) { issue = error.message; }
    }
    addBitmaps(imported, replace);
    if (imported.length) location.hash = "editor";
    if (issue) notify(issue, true);
    else if (imported.length) {
      if (adding) notify(imported.length === 1 ? "Image added as a layer" : `${imported.length} image layers added`);
      else notify(imported.length === 1 ? "Image opened" : `${imported.length} images opened`);
    }
  } finally {
    busy = false;
    updateControls();
  }
}

function addBlank() {
  if (busy || gesture || !state.width) return;
  finishPropertyEdit();
  const before = snapshot();
  const layer = layerRecord(surface(state.width, state.height), "Blank layer", "Blank layer");
  state.layers.push(layer);
  state.activeId = layer.id;
  commit(before);
}

function validateText(text) {
  if (!text || typeof text.value !== "string" || !text.value.trim() || text.value.length > 2000) {
    throw new Error("Enter text with 1 to 2,000 characters.");
  }
  if (!Object.hasOwn(TEXT_FONTS, text.font) || !Number.isInteger(text.size) ||
      text.size < 8 || text.size > 512 || typeof text.color !== "string" ||
      !/^#[0-9a-f]{6}$/i.test(text.color) || typeof text.bold !== "boolean" || typeof text.italic !== "boolean") {
    throw new Error("Choose a font, color, and size between 8 and 512 pixels.");
  }
  const { value, font, size, color, bold, italic } = text;
  return { value, font, size, color, bold, italic };
}

function textBitmap(text) {
  const font = `${text.italic ? "italic" : "normal"} ${text.bold ? "bold" : "normal"} ${text.size}px ${TEXT_FONTS[text.font]}`;
  const lines = text.value.split("\n");
  const measurer = surface(1, 1).getContext("2d");
  measurer.font = font;
  let left = 0, right = 0, ascent = text.size, descent = text.size / 4;
  for (const line of lines) {
    const metrics = measurer.measureText(line);
    left = Math.max(left, metrics.actualBoundingBoxLeft ?? 0);
    right = Math.max(right, metrics.width, metrics.actualBoundingBoxRight ?? 0);
    ascent = Math.max(ascent, metrics.actualBoundingBoxAscent ?? 0);
    descent = Math.max(descent, metrics.actualBoundingBoxDescent ?? 0);
  }
  const width = Math.ceil(left + right) + 2;
  const lineHeight = Math.ceil(ascent + descent);
  const height = lineHeight * lines.length + 2;
  try { safeSize(width, height); }
  catch { throw new Error("This text is too large. Use a smaller font or shorter lines."); }
  const bitmap = surface(width, height);
  const target = bitmap.getContext("2d");
  target.font = font;
  target.fillStyle = text.color;
  lines.forEach((line, index) => target.fillText(line, left + 1, ascent + 1 + index * lineHeight));
  return bitmap;
}

function textLayerName(text) {
  return text.value.trim().split("\n")[0].trim().slice(0, 60);
}

function showTextDialog(layer = activeLayer()) {
  if (!state.width || busy || gesture || $("text-dialog").open) return;
  finishPropertyEdit();
  closeLayerActions();
  const editing = layer?.text;
  textLayerId = editing ? layer.id : null;
  const text = editing || {
    value: "", font: "sans", size: clamp(Math.round(Math.min(state.width, state.height) / 10), 8, 64),
    color: "#151310", bold: false, italic: false
  };
  $("text-title").textContent = editing ? "Edit text" : "Add text";
  $("apply-text").textContent = editing ? "Apply" : "Add text";
  $("text-content").value = text.value;
  $("text-font").value = text.font;
  $("text-size").value = text.size;
  $("text-color").value = text.color;
  $("text-bold").checked = text.bold;
  $("text-italic").checked = text.italic;
  $("text-error").hidden = true;
  $("text-dialog").showModal();
  $("text-content").focus();
}

function applyText(event) {
  event.preventDefault();
  if (busy || gesture || !state.width) return;
  try {
    const text = validateText({
      value: $("text-content").value, font: $("text-font").value, size: $("text-size").valueAsNumber,
      color: $("text-color").value, bold: $("text-bold").checked, italic: $("text-italic").checked
    });
    const bitmap = textBitmap(text);
    const before = snapshot();
    let layer = state.layers.find(item => item.id === textLayerId);
    if (layer?.text) {
      const old = layerSize(layer);
      const center = centerOf(layer, old);
      const width = clamp(Math.round(bitmap.width * old.width / layer.bitmap.width), 1, 8192);
      const height = clamp(Math.round(bitmap.height * old.height / layer.bitmap.height), 1, 8192);
      if (layer.name === textLayerName(layer.text)) layer.name = textLayerName(text);
      layer.bitmap = bitmap;
      transformLayer(layer, width, height, old.angle, center);
    } else {
      layer = layerRecord(bitmap, textLayerName(text), "Text layer",
        Math.round((state.width - bitmap.width) / 2), Math.round((state.height - bitmap.height) / 2));
      state.layers.push(layer);
      setTool("move");
    }
    layer.text = text;
    state.activeId = layer.id;
    $("text-dialog").close();
    commit(before);
  } catch (error) {
    $("text-error").textContent = error.message;
    $("text-error").hidden = false;
  }
}

function copyImage() {
  const layer = activeLayer();
  if (!layer || busy || gesture) return;
  const bounds = selection && selection.width && selection.height ? selection : layerBounds(layer);
  try { safeSize(bounds.width, bounds.height); }
  catch (error) { notify(error.message, true); return; }
  clipboard = {
    bitmap: renderLayerArea(layer, bounds), name: `${layer.name} copy`, position: { x: bounds.x, y: bounds.y }
  };
  const report = system => notify(system ? "Image copied" : "Image copied within Stillroom");
  if (!navigator.clipboard?.write || !window.ClipboardItem) { report(false); return; }
  try {
    navigator.clipboard.write([new ClipboardItem({ "image/png": encode(clipboard.bitmap) })])
      .then(() => report(true), () => report(false));
  } catch { report(false); }
}

function pasteInternal() {
  if (!clipboard || busy || gesture) return false;
  addBitmaps([{ ...clipboard, bitmap: duplicate(clipboard.bitmap) }]);
  notify("Image pasted");
  return true;
}

async function pasteButton() {
  if (busy || gesture) return;
  if (navigator.clipboard?.read) {
    try {
      const entries = await navigator.clipboard.read();
      for (const item of entries) {
        const type = item.types.find(value => value.startsWith("image/"));
        if (!type) continue;
        await importFiles([await item.getType(type)]);
        return;
      }
    } catch { /* The keyboard paste event remains available if clipboard access is denied. */ }
  }
  if (!pasteInternal()) notify("Copy an image, then press Ctrl+V or ⌘V.", true);
}

function clearDrag() {
  draggedId = null;
  for (const row of document.querySelectorAll(".drop-before, .drop-after")) row.classList.remove("drop-before", "drop-after");
}

function openFiles(action) {
  fileAction = action;
  $("file-input").click();
}

function toggleAdd(open) {
  $("add-menu").hidden = !open;
  $("add-layer").setAttribute("aria-expanded", String(open));
  if (open) $("add-image").focus();
}

function setPhotoProperty(target, property, value) {
  if (!target || busy || gesture) return;
  const sameValue = property === "adjustments" ? sameAdjustments(target[property], value) : target[property] === value;
  if (sameValue) return;
  if (propertyEdit?.target !== target || propertyEdit.property !== property) {
    finishPropertyEdit();
    propertyEdit = { target, property, before: snapshot(), start: target[property] };
  }
  target[property] = value;
  schedulePaint();
}

function finishPropertyEdit() {
  if (!propertyEdit) return;
  const { target, property, before, start } = propertyEdit;
  propertyEdit = null;
  if (target !== state && !state.layers.includes(target)) return;
  const sameValue = property === "adjustments" ? sameAdjustments(start, target[property]) : start === target[property];
  if (!sameValue) {
    if (target !== state && property !== "opacity") renderLayers();
    commit(before, false);
  }
}

const photoRevisions = new Map();
async function readPhoto(id) {
  const photo = await studioStore.read(id);
  photoRevisions.set(id, photo.revision);
  return photo;
}

async function writePhoto(photo, folder = "") {
  const result = await studioStore.save("photo", photo, photoRevisions.get(photo.id) ?? 0, folder);
  photoRevisions.set(photo.id, result.revision);
}

function outputBitmap(source, jpeg) {
  const result = surface(source.width, source.height);
  renderComposite(result.getContext("2d"), source, jpeg);
  return result;
}

function encodeLayers(layers) {
  return Promise.all(layers.map(async ({ bitmap, ...layer }) => ({ ...layer, image: await encode(bitmap) })));
}

function dataUrl(blob) {
  return new Promise((resolve, reject) => {
    const reader = new FileReader();
    reader.onload = () => resolve(reader.result);
    reader.onerror = () => reject(reader.error);
    reader.readAsDataURL(blob);
  });
}

function projectImagePixels(url) {
  if (typeof url !== "string" || !url.startsWith(PNG_DATA_PREFIX)) throw new Error("A project layer is missing its PNG image.");
  const header = atob(url.slice(PNG_DATA_PREFIX.length, PNG_DATA_PREFIX.length + 32));
  if (header.length !== 24 || header.slice(0, 16) !== "\x89PNG\r\n\x1a\n\0\0\0\rIHDR") {
    throw new Error("A project layer has an invalid PNG image.");
  }
  const bytes = Uint8Array.from(header, byte => byte.charCodeAt(0));
  const view = new DataView(bytes.buffer);
  const width = view.getUint32(16);
  const height = view.getUint32(20);
  safeSize(width, height);
  return width * height;
}

function validateProjectSize(layers) {
  const pixels = layers.reduce((total, layer) => total + projectImagePixels(layer.image), 0);
  if (pixels > MAX_PROJECT_PIXELS) throw new Error("This project has too many layer pixels. Try a smaller project.");
}

async function downloadProject(source) {
  const layers = [];
  for (const layer of source.layers) {
    const { name, type, x, y, viewWidth, viewHeight, angle, opacity, visible, text, feather, pulseBorder, borderColor, adjustments } = layer;
    layers.push({
      name, type, x, y, viewWidth, viewHeight, angle, opacity, visible, text, feather, pulseBorder, borderColor,
      adjustments, image: await dataUrl(layer.image)
    });
  }
  validateProjectSize(layers);
  const project = {
    format: PROJECT_FORMAT, version: PROJECT_VERSION, name: source.name, width: source.width, height: source.height,
    activeLayer: source.layers.findIndex(layer => layer.id === source.activeId), adjustments: source.adjustments, layers
  };
  const blob = new Blob([JSON.stringify(project)], { type: "application/json" });
  if (blob.size > MAX_PROJECT_BYTES) throw new Error("This project exceeds 192 MB. Try a smaller project.");
  download(blob, source.name, "stillroom");
  notify("Editable project downloaded");
}

function projectLayerMetadata(layer) {
  const validName = typeof layer?.name === "string" && layer.name.trim() && layer.name.length <= 100;
  const validSize = value => value === undefined || (Number.isInteger(value) && value >= 1 && value <= 8192);
  if (!validName || !Number.isFinite(layer.x) || !Number.isFinite(layer.y) ||
      Math.abs(layer.x) > 1_000_000 || Math.abs(layer.y) > 1_000_000 ||
      !validSize(layer.viewWidth) || !validSize(layer.viewHeight) ||
      (layer.angle !== undefined && (!Number.isFinite(layer.angle) || Math.abs(layer.angle) > 360)) ||
      !Number.isFinite(layer.opacity) || layer.opacity < 0 || layer.opacity > 1 || typeof layer.visible !== "boolean" ||
      (layer.feather !== undefined && (!Number.isInteger(layer.feather) || layer.feather < 0 || layer.feather > 100)) ||
      (layer.pulseBorder !== undefined && typeof layer.pulseBorder !== "boolean") ||
      (layer.borderColor !== undefined && (typeof layer.borderColor !== "string" || !/^#[\da-f]{6}$/i.test(layer.borderColor)))) {
    throw new Error("A project layer has invalid properties.");
  }
  const { name, x, y, viewWidth, viewHeight, angle, opacity, visible } = layer;
  const text = layer.text === undefined ? undefined : validateText(layer.text);
  const type = text ? "Text layer" : ["Blank layer", "Merged layer"].includes(layer.type) ? layer.type : "Image layer";
  return {
    id: makeId(), name, type, x, y, viewWidth, viewHeight, angle, opacity, visible, text,
    feather: layer.feather ?? 0, pulseBorder: layer.pulseBorder ?? false, borderColor: layer.borderColor ?? DEFAULT_BORDER_COLOR,
    adjustments: normalizeAdjustments(layer.adjustments)
  };
}

async function importProject(file) {
  if (!file || busy || gesture) return;
  finishPropertyEdit();
  busy = true;
  updateControls();
  try {
    if (file.size > MAX_PROJECT_BYTES) throw new Error("This project exceeds 192 MB.");
    const project = JSON.parse(await file.text());
    if (project?.format !== PROJECT_FORMAT || project.version !== PROJECT_VERSION ||
        typeof project.name !== "string" || !project.name.trim() || project.name.length > 100 ||
        !Number.isInteger(project.width) || !Number.isInteger(project.height) ||
        !Array.isArray(project.layers) || !Number.isInteger(project.activeLayer) ||
        project.activeLayer < -1 || project.activeLayer >= project.layers.length) {
      throw new Error("Choose a supported Stillroom project file.");
    }
    safeSize(project.width, project.height);
    const adjustments = normalizeAdjustments(project.adjustments);
    const metadata = project.layers.map(projectLayerMetadata);
    validateProjectSize(project.layers);
    if (!canReplace()) return;
    const layers = [];
    for (const [index, layer] of project.layers.entries()) {
      const encoded = layer.image.slice(PNG_DATA_PREFIX.length);
      const bytes = Uint8Array.fromBase64?.(encoded) ?? Uint8Array.from(atob(encoded), byte => byte.charCodeAt(0));
      const bitmap = await bitmapFrom(new Blob([bytes], { type: "image/png" }));
      layers.push({ ...metadata[index], bitmap });
    }
    initialize(project.width, project.height, project.name, layers, null, layers[project.activeLayer]?.id ?? null, adjustments);
    location.hash = "editor";
    notify("Editable project opened");
  } catch (error) {
    notify(error instanceof SyntaxError ? "Choose a valid Stillroom project file." : error.message, true);
  } finally {
    busy = false;
    updateControls();
  }
}

async function savePhoto() {
  if (!state.width || busy || gesture) return;
  finishPropertyEdit();
  const name = currentName();
  const saveCopy = state.photoId && name !== state.name;
  if (state.photoId && !saveCopy && change === savedChange) {
    notify("Photo is already saved");
    return;
  }
  const source = snapshot();
  if (pendingPhotoSave?.fromId !== state.photoId || pendingPhotoSave?.change !== source.change || pendingPhotoSave?.name !== name) {
    const id = saveCopy || !state.photoId ? studioStore.id() : state.photoId;
    pendingPhotoSave = { id, fromId: state.photoId, change: source.change, name, updated: Date.now(),
      folder: saveCopy || !state.photoId ? creativeLibrary.folderForSave("photo") : "" };
  }
  // Keep the draft identity and payload stable if the server saved it before a connection failed.
  const { id, updated } = pendingPhotoSave;
  busy = true;
  updateControls();
  try {
    const flat = outputBitmap(source, false);
    const thumbWidth = Math.min(480, source.width);
    const thumbnail = surface(thumbWidth, Math.max(1, Math.round(source.height * thumbWidth / source.width)));
    thumbnail.getContext("2d").drawImage(flat, 0, 0, thumbnail.width, thumbnail.height);
    const [image, preview, layers] = await Promise.all([
      encode(flat), encode(thumbnail),
      encodeLayers(source.layers)
    ]);
    await writePhoto({
      id, name, image, preview, layers, width: source.width, height: source.height,
      updated, activeId: source.activeId, adjustments: source.adjustments
    }, pendingPhotoSave.folder);
    pendingPhotoSave = null;
    state.photoId = id;
    state.name = name;
    savedChange = source.change;
    $("photo-name").value = name;
    notify(saveCopy ? "Copy saved to Saved Photos" : "Saved to Saved Photos");
    if (location.hash === "#saved") await loadGallery();
  } catch (error) {
    if(error.code === "creative_collection_missing" && pendingPhotoSave) { pendingPhotoSave.folder = ""; creativeLibrary.resetSelection("photo"); }
    notify(error.message || "AZHottie could not save this photo. Export a local copy to keep your work.", true);
  } finally {
    busy = false;
    updateControls();
  }
}

async function reopenPhoto(id) {
  if (busy || !canReplace()) return;
  busy = true;
  updateControls();
  try {
    const photo = await readPhoto(id);
    if (!photo) {
      await loadGallery();
      notify("This saved photo was removed.", true);
      return;
    }
    const layers = await Promise.all(photo.layers.map(async ({ image, ...layer }) => ({
      ...layer, adjustments: normalizeAdjustments(layer.adjustments), bitmap: await bitmapFrom(image)
    })));
    initialize(photo.width, photo.height, photo.name, layers, photo.id, photo.activeId, normalizeAdjustments(photo.adjustments));
    location.hash = "editor";
    notify("Saved photo opened");
  } catch {
    notify("The browser could not reopen this photo.", true);
  } finally {
    busy = false;
    updateControls();
  }
}

function download(blob, name, extension = "png") {
  const url = URL.createObjectURL(blob);
  const anchor = document.createElement("a");
  const safeName = name.replace(/[\\/:*?"<>|]/g, "_").trim() || "photo";
  anchor.download = `${safeName}.${extension}`;
  anchor.href = url;
  document.body.append(anchor);
  anchor.click();
  anchor.remove();
  setTimeout(() => URL.revokeObjectURL(url), 2000);
}

async function exportImage(event) {
  event.preventDefault();
  if (busy || gesture || !state.width) return;
  finishPropertyEdit();
  const format = $("export-format").value;
  const source = snapshot();
  const name = currentName();
  $("export-dialog").close();
  busy = true;
  updateControls();
  try {
    if (format === "project") {
      await downloadProject({ ...source, name, layers: await encodeLayers(source.layers) });
    } else {
      const jpeg = format === "image/jpeg";
      download(await encode(outputBitmap(source, jpeg), format), name, jpeg ? "jpg" : "png");
    }
  } catch (error) {
    notify(format === "project" ? error.message : "The browser could not export this image.", true);
  } finally {
    busy = false;
    updateControls();
  }
}

let galleryVersion = 0;

function galleryMessage(title, detail, withLink = false) {
  const card = document.createElement("div");
  card.className = "gallery-empty";
  const picture = document.createElement("span");
  picture.innerHTML = icon("albums");
  const heading = document.createElement("h2");
  heading.textContent = title;
  const message = document.createElement("p");
  message.textContent = detail;
  card.append(picture, heading, message);
  if (withLink) {
    const link = document.createElement("a");
    link.className = "button primary";
    link.href = "#editor";
    link.textContent = "Go to editor";
    card.append(link);
  }
  $("gallery").replaceChildren(card);
}

async function removeSavedPhoto(photo) {
  if (busy || !confirm(`Delete “${photo.name}” from Saved Photos?`)) return;
  busy = true;
  updateControls();
  try {
    await studioStore.mutate("delete", {id: photo.id, revision: photo.revision});
    if (state.photoId === photo.id) {
      state.photoId = null;
      updateControls();
    }
    await loadGallery();
    notify("Saved photo deleted");
  } catch {
    notify("AZHottie could not delete this photo. Refresh the gallery and try again.", true);
  } finally {
    busy = false;
    updateControls();
  }
}

function galleryCard(photo) {
  const card = document.createElement("article");
  card.className = "gallery-card";
  const preview = document.createElement("button");
  preview.className = "gallery-photo";
  preview.setAttribute("aria-label", `Edit ${photo.name}`);
  preview.addEventListener("click", () => reopenPhoto(photo.id));
  const image = document.createElement("img");
  image.src = photo.previewUrl;
  image.alt = "";
  image.loading = "lazy";
  preview.append(image);
  const bottom = document.createElement("div");
  bottom.className = "card-bottom";
  const text = document.createElement("div");
  text.className = "card-text";
  const name = document.createElement("h2");
  name.textContent = photo.name;
  const metadata = document.createElement("p");
  const date = new Intl.DateTimeFormat(undefined, { month: "short", day: "numeric" }).format(photo.updated);
  metadata.textContent = `${photo.width} × ${photo.height} px · ${date}`;
  text.append(name, metadata);
  const actions = document.createElement("div");
  actions.className = "card-actions";
  const exportButton = actionButton("icon-button", `Download ${photo.name}`, "download");
  exportButton.addEventListener("click", async () => {
    try { download((await studioStore.read(photo.id, "image")).image, photo.name); }
    catch (error) { notify(error.message, true); }
  });
  const projectButton = actionButton("icon-button", `Download editable project for ${photo.name}`, "project");
  projectButton.addEventListener("click", async () => {
    if (busy || gesture) return;
    busy = true;
    updateControls();
    try { await downloadProject(await readPhoto(photo.id)); }
    catch (error) { notify(error.message, true); }
    finally { busy = false; updateControls(); }
  });
  const trash = actionButton("icon-button", `Delete ${photo.name}`, "trash");
  trash.addEventListener("click", () => removeSavedPhoto(photo));
  actions.append(exportButton, projectButton, trash);
  bottom.append(text, actions);
  card.append(preview, bottom);
  creativeLibrary.attachMove(card, "photo", photo);
  return card;
}

async function loadGallery(page = 1) {
  const version = ++galleryVersion;
  $("photos-more").hidden = true;
  try {
    const result = await creativeLibrary.list("photo", page);
    if (version !== galleryVersion || $("saved").hidden) return;
    creativeLibrary.apply("photo", result);
    const {items: photos, hasMore} = result;
    if(result.restart) page=1;
    galleryPage = page;
    const list = $("gallery");
    if (page === 1) list.replaceChildren();
    list.append(...photos.map(galleryCard));
    const total = list.childElementCount;
    $("gallery-count").textContent = total === 1 ? "1 photo" : total + " photos";
    $("photos-more").hidden = !hasMore;
    if (!total) {
      if(result.selected && result.selected !== "all") galleryMessage("No photos in this collection","Choose All photos and move a saved photo here.");
      else galleryMessage("No saved photos yet", "Upload an image to start editing. Your saves will appear here.");
    }
  } catch {
    if (version !== galleryVersion || $("saved").hidden) return;
    $("gallery-count").textContent = "";
    galleryMessage("Saved photos are unavailable", "Reload Creative Studio and try again.", true);
  }
}

function sendToCardMaker(message) {
  $("card-maker-frame").contentWindow?.postMessage(message, "*");
}

function syncCardImageAvailability() {
  const available = Boolean(state.width);
  if (!cardMakerReady || lastEditorImageAvailability === available) return;
  lastEditorImageAvailability = available;
  sendToCardMaker({ type: "stillroom:image-availability", available });
}

let cardBuilderMarkup;
async function openCardMaker() {
  const cardFrame = $("card-maker-frame");
  try {
    if (!cardFrame.hasAttribute("srcdoc")) {
      cardBuilderMarkup ??= studioStore.template("card-builder.html");
      cardFrame.srcdoc = await cardBuilderMarkup;
    }
    syncCardImageAvailability();
    deliverCardLoad();
  } catch (error) {
    cardBuilderMarkup = undefined;
    notify(error.message, true);
  }
}

function syncSavedPhotoPicker(selection) {
  const multiple = selection.mode !== "single";
  const full = selection.photos.size >= selection.limit;
  const waiting = selection.busy || selection.loading;
  const add = $("studio-photo-add");
  add.hidden = !multiple;
  add.disabled = waiting || !selection.photos.size;
  $("studio-photo-more").disabled = waiting;
  for (const button of $("studio-photo-list").children) {
    const selected = selection.photos.has(button.dataset.photoId);
    if (multiple) button.setAttribute("aria-pressed", String(selected));
    button.disabled = waiting || (full && !selected);
  }
}

async function addSavedPhotos(selection, photos) {
  if (selection !== cardPicker || selection.busy || !photos.length) return;
  selection.busy = true;
  syncSavedPhotoPicker(selection);
  $("studio-photo-status").textContent = "Opening saved photos…";
  try {
    const entries = [];
    for (const photo of photos) {
      const saved = await studioStore.read(photo.id, "image");
      if (selection !== cardPicker) return;
      const file = new File([saved.image], saved.name + ".png", { type: saved.image.type });
      entries.push({ file, path: saved.name });
    }
    sendToCardMaker({ type: "stillroom:card-photo", requestId: selection.id, entries, saved: true });
    cardPicker = null;
    $("studio-photo-dialog").close();
  } catch (error) {
    if (selection === cardPicker) $("studio-photo-status").textContent = error.message;
  } finally {
    selection.busy = false;
    if (selection === cardPicker) syncSavedPhotoPicker(selection);
  }
}

async function showPickerPage(page) {
  const selection = cardPicker;
  if (!selection || selection.loading || selection.busy) return;
  selection.loading = true;
  syncSavedPhotoPicker(selection);
  $("studio-photo-status").textContent = "Loading saved photos…";
  try {
    const {items, hasMore} = await studioStore.list("photo", page);
    if (selection !== cardPicker) return;
    selection.page = page;
    const list = $("studio-photo-list");
    if (page === 1) list.replaceChildren();
    for (const photo of items) {
      const button = document.createElement("button");
      button.className = "button";
      button.type = "button";
      button.dataset.photoId = photo.id;
      const image = document.createElement("img");
      image.src = photo.previewUrl;
      image.alt = "";
      image.loading = "lazy";
      button.append(image, photo.name);
      button.addEventListener("click", () => {
        if (selection.mode === "single") return addSavedPhotos(selection, [photo]);
        if (selection.photos.has(photo.id)) selection.photos.delete(photo.id);
        else if (selection.photos.size < selection.limit) selection.photos.set(photo.id, photo);
        syncSavedPhotoPicker(selection);
        $("studio-photo-status").textContent = `${selection.photos.size} of ${selection.limit} selected.`;
      });
      list.append(button);
    }
    $("studio-photo-more").hidden = !hasMore;
    $("studio-photo-status").textContent = !list.childElementCount ? "Save an image in Photo Editor to use it here."
      : selection.mode === "single" ? "" : `${selection.photos.size} of ${selection.limit} selected.`;
  } catch (error) {
    if (selection === cardPicker) $("studio-photo-status").textContent = error.message;
  } finally {
    selection.loading = false;
    if (selection === cardPicker) syncSavedPhotoPicker(selection);
  }
}

function chooseSavedPhoto(id, mode, limit) {
  if (!Number.isSafeInteger(id) || $("card-maker").hidden || cardPicker) return;
  const max = { single: 1, photos: 9, overlays: 12 };
  if (!Object.hasOwn(max, mode) || !Number.isInteger(limit) || limit < 1 || limit > max[mode]) {
    sendToCardMaker({ type: "stillroom:card-photo", requestId: id, entries: [] });
    return;
  }
  cardPicker = { id, mode, limit, page: 0, photos: new Map(), busy: false, loading: false };
  $("studio-photo-list").replaceChildren();
  $("studio-photo-more").hidden = true;
  $("studio-photo-dialog").showModal();
  showPickerPage(1);
}

$("studio-photo-close").addEventListener("click", () => $("studio-photo-dialog").close());
$("studio-photo-more").addEventListener("click", () => { if (cardPicker) showPickerPage(cardPicker.page + 1); });
$("studio-photo-add").addEventListener("click", () => { if (cardPicker) addSavedPhotos(cardPicker, [...cardPicker.photos.values()]); });
$("studio-photo-dialog").addEventListener("close", () => {
  if (cardPicker) sendToCardMaker({type: "stillroom:card-photo", requestId: cardPicker.id, entries: []});
  cardPicker = null;
});

async function sendCurrentEditorImage(requestId) {
  if (!Number.isSafeInteger(requestId) || $("card-maker").hidden) return;
  try {
    if (!state.width) throw new Error("Open an image in the editor first.");
    if (busy || gesture) throw new Error("Wait for the editor to finish and try again.");
    finishPropertyEdit();
    const source = snapshot();
    const scale = Math.min(1, 3000 / Math.max(source.width, source.height));
    const picture = surface(Math.max(1, Math.round(source.width * scale)), Math.max(1, Math.round(source.height * scale)));
    const context = picture.getContext("2d");
    context.scale(picture.width / source.width, picture.height / source.height);
    renderComposite(context, source);
    const name = currentName();
    const image = await encode(picture);
    sendToCardMaker({ type: "stillroom:editor-image", requestId, image, name });
  } catch (error) {
    sendToCardMaker({ type: "stillroom:editor-image", requestId, error: error.message });
  }
}

function finishCardPhotoPicker(entries, error) {
  if (cardPhotoRequestId === null) return;
  const requestId = cardPhotoRequestId;
  cardPhotoRequestId = null;
  sendToCardMaker({ type: "stillroom:card-photo", requestId, entries, error });
}

function chooseCardPhoto(requestId, mode) {
  if (!Number.isSafeInteger(requestId) || $("card-maker").hidden || cardPhotoRequestId !== null) return;
  if (!["single", "photos", "folder", "overlays", "video"].includes(mode)) return;
  const input = $("card-photo-file");
  input.value = "";
  input.accept = mode === "video" ? "video/mp4,video/webm,.mp4,.webm,.m4v" : "image/*";
  input.multiple = mode !== "single" && mode !== "video";
  input.toggleAttribute("webkitdirectory", mode === "folder");
  cardPhotoRequestId = requestId;
  try {
    if (typeof input.showPicker === "function") input.showPicker();
    else input.click();
  } catch {
    finishCardPhotoPicker(null, "The photo picker could not open. You can also drop a photo onto the card.");
  }
}

$("card-photo-file").addEventListener("change", event => {
  const entries = [...event.target.files].map(file => ({ file, path: file.webkitRelativePath || file.name }));
  finishCardPhotoPicker(entries);
  event.target.value = "";
});
$("card-photo-file").addEventListener("cancel", () => finishCardPhotoPicker(null));

$("card-maker-size").addEventListener("change", event => {
  sendToCardMaker({ type: "stillroom:set-card-size", size: event.target.value });
});
$("card-maker-download").addEventListener("click", () => {
  sendToCardMaker({ type: "stillroom:open-print-dialog" });
});
$("card-maker-print").addEventListener("click", () => {
  if (!activeCard || activeCardDirty) {
    notify("Save your card before creating a print job.", true);
    return;
  }
  openPrintJob(activeCard);
});

window.addEventListener("message", event => {
  const cardFrame = $("card-maker-frame");
  if (event.source !== cardFrame.contentWindow || event.origin !== "null") return;
  const message = event.data;
  if (handleCardProjectEvent(message)) return;
  if (message?.type === "stillroom:card-ready") {
    cardMakerReady = true;
    if (message.size === "5x7" || message.size === "4x6") $("card-maker-size").value = message.size;
    syncCardProjectActions();
    lastEditorImageAvailability = undefined;
    syncCardImageAvailability();
    deliverCardLoad();
  } else if (message?.type === "stillroom:card-layout" && Number.isFinite(message.height) && message.height >= 300 && message.height <= 4000) {
    cardFrame.style.height = Math.ceil(message.height) + "px";
  } else if (message?.type === "stillroom:request-image" && cardMakerReady) {
    sendCurrentEditorImage(message.requestId);
  } else if (message?.type === "stillroom:choose-saved-photo" && cardMakerReady) {
    chooseSavedPhoto(message.requestId, message.mode, message.limit);
  } else if (message?.type === "stillroom:choose-card-photo" && cardMakerReady) {
    chooseCardPhoto(message.requestId, message.mode);
  } else if (message?.type === "stillroom:print-pdf" && cardMakerReady &&
             message.pdf instanceof Blob && message.pdf.type === "application/pdf" &&
             (message.size === "5x7" || message.size === "4x6")) {
    const name = message.kind === "calibration" ? "Stillroom-Duplex-Calibration" :
      "Folded-" + message.size + "-Greeting-Card";
    download(message.pdf, name, "pdf");
  }
});

function route() {
  const [section, key] = location.hash.slice(1).split("/");
  const page = ["editor", "card-maker", "my-cards", "card-profile", "card-templates"].includes(section) ? section : "saved";
  clearCardRoute();
  for (const id of ["editor", "saved", "card-maker", "my-cards", "card-profile", "card-templates"]) {
    const current = id === page;
    $(id).hidden = !current;
    const link = $(id + "-link");
    if (current || (id === "my-cards" && ["card-profile","card-templates"].includes(page))) link?.setAttribute("aria-current", "page");
    else link?.removeAttribute("aria-current");
  }
  $("save").hidden = page !== "editor";
  $("export").hidden = page !== "editor";
  $("open").hidden = page !== "editor";
  $("card-maker-actions").hidden = page !== "card-maker";
  closeLayerActions();
  toggleAdd(false);
  $("layer-effects").open = false;
  if (page === "saved") {
    loadGallery();
  } else {
    galleryVersion++;
    $("gallery").replaceChildren();
    if (page === "editor") {
      sizeCanvas();
      paint();
    }
    else if (page === "card-maker") openCardMaker();
    else if (page === "my-cards") loadMyCards();
    else if (page === "card-templates") creativeLibrary.loadTemplates();
    else loadCardProfile(key ?? "");
  }
}

const toolKeys = { v: "move", m: "select", c: "crop", r: "transform", e: "erase", h: "pan" };
window.addEventListener("keydown", event => {
  if (event.key === "Escape") {
    const trigger = layerActions ? document.querySelector(`.layer-row[data-id="${layerActions.dataset.layerId}"] .layer-grip`) : null;
    closeLayerActions();
    trigger?.focus();
    if (!$("add-menu").hidden) {
      toggleAdd(false);
      $("add-layer").focus();
    }
    if ($("layer-effects").open) {
      $("layer-effects").open = false;
      $("layer-effects").querySelector("summary").focus();
    }
  }
  if ($("editor").hidden || event.target.closest?.("dialog")) return;
  const key = event.key.toLowerCase();
  if ((event.ctrlKey || event.metaKey) && key === "s") {
    event.preventDefault();
    savePhoto();
    return;
  }
  if (event.target.closest?.("input, textarea, select, [contenteditable]")) return;
  if (event.ctrlKey || event.metaKey) {
    if (key === "c" && activeLayer()) { event.preventDefault(); copyImage(); }
    if (key === "z" || key === "y") {
      event.preventDefault();
      if (event.shiftKey || key === "y") restore(redo, undo);
      else restore(undo, redo);
    }
    return;
  }
  if (event.altKey) return;
  if (toolKeys[key]) setTool(toolKeys[key]);
  if (key === "t") showTextDialog();
  if (key === "enter" && tool === "crop" && selection && event.target.tagName !== "BUTTON") crop();
  if (key === "escape" && selection) { selection = null; redrawSelection(); }
});

window.addEventListener("paste", event => {
  if (event.target.closest?.("input, textarea, [contenteditable], dialog") || busy || !$("card-maker").hidden) return;
  const images = [...(event.clipboardData?.files ?? [])].filter(file => file.type.startsWith("image/"));
  if (images.length) {
    event.preventDefault();
    importFiles(images);
  } else if (!$("editor").hidden && event.clipboardData?.items.length === 0 && pasteInternal()) {
    event.preventDefault();
  }
});

window.addEventListener("hashchange", route);
window.addEventListener("dragend", clearDrag);
window.addEventListener("resize", closeLayerActions);
document.addEventListener("click", event => {
  if (!event.target.closest("#add-layer, #add-menu")) toggleAdd(false);
  if (!event.target.closest(".layer-actions, .layer-grip")) closeLayerActions();
  if (!event.target.closest("#layer-effects, #canvas, .layer-row")) $("layer-effects").open = false;
});
for (const button of document.querySelectorAll(".tool[data-tool]")) {
  button.addEventListener("click", () => setTool(button.dataset.tool));
}
for (const close of document.querySelectorAll("[data-close]")) {
  close.addEventListener("click", () => close.closest("dialog").close());
}
for (const [id, action] of Object.entries({
  open: () => openFiles(state.width ? "add" : "open"), "empty-open": () => openFiles("open"), "gallery-upload": () => openFiles("open"),
  "gallery-project": () => $("project-input").click(), "empty-project": () => $("project-input").click(),
  "text-tool": () => showTextDialog(), "edit-text": () => showTextDialog(),
  save: savePhoto, export: () => $("export-dialog").showModal(), help: () => $("help-dialog").showModal(),
  undo: () => restore(undo, redo), redo: () => restore(redo, undo),
  copy: copyImage, paste: pasteButton, "crop-apply": crop, "crop-cancel": () => setTool("move"),
  "zoom-in": () => zoomBy(1.25), "zoom-out": () => zoomBy(.8),
  fit: () => { fit = true; sizeCanvas(); stage.scrollTo(0, 0); },
  "add-layer": () => toggleAdd($("add-menu").hidden),
  "add-image": () => { toggleAdd(false); openFiles("add"); },
  "add-text": () => { toggleAdd(false); showTextDialog(null); },
  "blank-layer": () => { toggleAdd(false); addBlank(); },
  merge: mergeDown, "fit-layer": fitCanvasToLayer
})) $(id).addEventListener("click", action);

$("file-input").addEventListener("change", () => {
  const input = $("file-input");
  const files = [...input.files];
  input.value = "";
  importFiles(files, fileAction === "open");
});
$("project-input").addEventListener("change", event => {
  const file = event.currentTarget.files[0];
  event.currentTarget.value = "";
  importProject(file);
});
$("photo-name").addEventListener("input", updateControls);
$("brush-size").addEventListener("input", () => { $("brush-value").textContent = `${$("brush-size").value} px`; });
$("erase-strength").addEventListener("input", () => { $("erase-value").textContent = `${$("erase-strength").value}%`; });
for (const scope of ["layer", "image"]) {
  $("adjust-" + scope).addEventListener("click", () => {
    if (busy || gesture) return;
    finishPropertyEdit();
    adjustmentScope = scope;
    updateAdjustmentControls(activeLayer());
  });
}
for (const name of Object.keys(COLOR_ADJUSTMENTS)) {
  const control = $("adjust-" + name);
  control.addEventListener("input", event => {
    const target = adjustmentTarget();
    const amount = event.currentTarget.valueAsNumber;
    const adjustments = normalizeAdjustments({ ...target.adjustments, [name]: amount });
    setPhotoProperty(target, "adjustments", adjustments);
    $("adjust-" + name + "-value").textContent = amount + (name === "hue" ? "°" : "%");
  });
  control.addEventListener("change", finishPropertyEdit);
  control.addEventListener("blur", finishPropertyEdit);
}
$("reset-adjustments").addEventListener("click", () => {
  finishPropertyEdit();
  setPhotoProperty(adjustmentTarget(), "adjustments", null);
  finishPropertyEdit();
});
$("feather").addEventListener("input", event => {
  const amount = event.currentTarget.valueAsNumber;
  setPhotoProperty(activeLayer(), "feather", amount);
  $("feather-value").textContent = `${amount}%`;
});
$("pulse-border").addEventListener("change", event => {
  setPhotoProperty(activeLayer(), "pulseBorder", event.currentTarget.checked);
  finishPropertyEdit();
});
$("border-color").addEventListener("input", event => {
  setPhotoProperty(activeLayer(), "borderColor", event.currentTarget.value);
});
for (const id of ["feather", "border-color"]) {
  $(id).addEventListener("change", finishPropertyEdit);
  $(id).addEventListener("blur", finishPropertyEdit);
}
document.addEventListener("visibilitychange", schedulePaint);
reducedMotion.addEventListener?.("change", schedulePaint);
$("export-form").addEventListener("submit", exportImage);
$("text-form").addEventListener("submit", applyText);

for (const id of ["layer-width", "layer-height", "layer-angle"]) {
  $(id).addEventListener("change", applyTransformField);
  $(id).addEventListener("keydown", event => {
    if (event.key === "Enter") event.currentTarget.blur();
  });
}

for (const handle of $("transform-box").querySelectorAll("button")) {
  handle.addEventListener("pointerdown", startTransform);
  handle.addEventListener("pointermove", event => {
    if (gesture?.tool === "transform") moveGesture(event);
  });
  handle.addEventListener("pointerup", finishGesture);
  handle.addEventListener("pointercancel", event => finishGesture(event, true));
  handle.addEventListener("lostpointercapture", event => finishGesture(event, true));
  handle.addEventListener("keydown", event => {
    const layer = activeLayer();
    if (!layer || !["ArrowLeft", "ArrowRight", "ArrowUp", "ArrowDown"].includes(event.key)) return;
    event.preventDefault();
    const { width, height, angle } = layerSize(layer);
    const step = event.shiftKey ? 15 : 1;
    if (handle.dataset.handle === "rotate") {
      const direction = event.key === "ArrowLeft" || event.key === "ArrowUp" ? -1 : 1;
      applyLayerTransform(width, height, angle + step * direction);
    } else {
      const dx = event.key === "ArrowLeft" ? -step : event.key === "ArrowRight" ? step : 0;
      const dy = event.key === "ArrowUp" ? -step : event.key === "ArrowDown" ? step : 0;
      applyLayerTransform(clamp(width + dx, 1, 8192), clamp(height + dy, 1, 8192), angle);
    }
  });
}

canvas.addEventListener("pointerdown", startGesture);
canvas.addEventListener("pointermove", moveGesture);
canvas.addEventListener("pointerup", finishGesture);
canvas.addEventListener("pointercancel", event => finishGesture(event, true));
canvas.addEventListener("lostpointercapture", event => finishGesture(event, true));
canvas.addEventListener("pointerleave", () => { if (!gesture) $("brush-ring").hidden = true; });

document.addEventListener("dragenter", event => {
  if (!event.dataTransfer.types.includes("Files")) return;
  event.preventDefault();
  dragDepth++;
  if (!$("editor").hidden) {
    $("drop-note").textContent = state.width ? "Open a project or add image layers" : "Open an image or project";
    $("drop-overlay").hidden = false;
  }
});
document.addEventListener("dragover", event => {
  if (!event.dataTransfer.types.includes("Files")) return;
  event.preventDefault();
  event.dataTransfer.dropEffect = busy || !$("card-maker").hidden ? "none" : "copy";
});
document.addEventListener("dragleave", () => {
  if (draggedId) return;
  dragDepth = Math.max(0, dragDepth - 1);
  if (!dragDepth) $("drop-overlay").hidden = true;
});
document.addEventListener("drop", event => {
  const files = [...event.dataTransfer.files];
  if (!files.length) return;
  event.preventDefault();
  dragDepth = 0;
  $("drop-overlay").hidden = true;
  if (!$("card-maker").hidden) return;
  const projects = files.filter(file => /\.stillroom$/i.test(file.name));
  if (projects.length) {
    if (files.length === 1) importProject(projects[0]);
    else notify("Drop one project at a time.", true);
    return;
  }
  importFiles(files);
});

new ResizeObserver(sizeCanvas).observe(stage);
connectCardLibrary();
const openShopListing = connectPrintRequest("shop-listing", "list-card", "Submitting for Shop review…", async listing => {
  await loadMyCards();
  notify(listing.state === "pending" ? "Card submitted for Shop review" : "Shop listing status refreshed");
});
const openPrintJob = connectPrintRequest("print-job", "create-print-job", "Saving print job…", () => notify("Print job queued"));
connectPublisher();
$("photos-more").addEventListener("click", () => loadGallery(galleryPage + 1));
$("cards-more").addEventListener("click", () => loadMyCards(cardLibraryPage + 1));
route();
render();
