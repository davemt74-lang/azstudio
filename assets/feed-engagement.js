const controllers = new WeakMap();

async function request(section, action, body = null, query = {}) {
  const url = new URL('feed-engagement-api.php', document.baseURI);
  url.searchParams.set('action', action);
  for (const [name, value] of Object.entries(query)) url.searchParams.set(name, String(value));
  const response = await fetch(url, {
    method: body === null ? 'GET' : 'POST', credentials: 'same-origin', cache: 'no-store',
    headers: body === null ? {Accept: 'application/json'} : {
      'Content-Type': 'application/json', 'X-CSRF-Token': section.dataset.csrf,
    },
    ...(body === null ? {} : {body: JSON.stringify(body)}),
  });
  const answer = await response.json().catch(() => null);
  if (!response.ok || !answer?.ok) {
    const error = new Error(answer?.error?.message || 'The conversation could not load. Please retry.');
    error.status = response.status;
    throw error;
  }
  return answer.data;
}

function element(tag, className = '', value = '') {
  const node = document.createElement(tag);
  node.className = className;
  node.textContent = value;
  return node;
}

function createDiscussion(section) {
  const origin = section.dataset.origin;
  const postId = section.dataset.postId;
  const like = section.querySelector('[data-like]');
  const discussion = section.querySelector('[data-discussion]');
  const list = section.querySelector('[data-comments]');
  const form = section.querySelector('[data-comment-compose]');
  const input = form.elements.body;
  const send = section.querySelector('[data-comment-send]');
  const context = section.querySelector('[data-compose-context]');
  const more = section.querySelector('[data-comments-more]');
  const retry = section.querySelector('[data-engagement-retry]');
  const status = section.querySelector('[data-engagement-status]');
  const comments = new Map();
  let summary = {liked: false};
  let ready = false;
  let busy = false;
  let loaded = false;
  let nextAfter = null;
  let mode = null;
  let draft = '';
  let pending = null;

  function message(text, error = false) {
    status.textContent = text;
    status.setAttribute('role', error ? 'alert' : 'status');
    status.dataset.error = String(error);
  }
  function unavailable() {
    ready = false;
    comments.clear();
    const unsent = input.value;
    section.replaceChildren(element('p', 'azh-engagement-status', 'This post is unavailable.'));
    if (unsent.trim()) {
      const retained = element('textarea', 'azh-comment-retained');
      retained.value = unsent;
      retained.readOnly = true;
      retained.setAttribute('aria-label', 'Your unsent comment');
      section.append(retained);
    }
  }
  function applySummary(data, initial = false) {
    if (initial && (ready || loaded || busy)) return;
    if (data.unavailable) { unavailable(); return; }
    summary = data;
    ready = true;
    like.disabled = busy;
    like.setAttribute('aria-pressed', String(data.liked));
    like.setAttribute('aria-label', (data.liked ? 'Unlike' : 'Like') + ' · ' + data.likeCount + ' likes');
    like.querySelector('[data-like-label]').textContent = data.liked ? 'Unlike' : 'Like';
    like.querySelector('[data-like-count]').textContent = String(data.likeCount);
    section.querySelector('[data-comment-count]').textContent = String(data.commentCount);
    section.querySelector('[data-comment-noun]').textContent = data.commentCount === 1 ? ' comment' : ' comments';
    retry.hidden = true;
  }
  function actionButton(label, callback) {
    const button = element('button', 'azh-comment-action', label);
    button.type = 'button';
    button.addEventListener('click', callback);
    return button;
  }
  function cancelCompose() {
    if (mode?.action === 'edit') input.value = draft;
    mode = null;
    context.hidden = true;
    send.textContent = 'Post comment';
  }
  function compose(comment, action) {
    if (busy) return;
    if (action === 'edit' && mode?.action !== 'edit') draft = input.value;
    if (mode?.action === 'edit' && action !== 'edit') input.value = draft;
    mode = {action, comment};
    context.querySelector('span').textContent = action === 'edit' ? 'Editing your comment' : 'Replying to ' + comment.author;
    context.hidden = false;
    if (action === 'edit') input.value = comment.body;
    send.textContent = action === 'edit' ? 'Save comment' : 'Post reply';
    input.focus();
    input.scrollIntoView({block: 'nearest'});
  }
  async function mutate(action, values) {
    if (busy) return null;
    const signature = JSON.stringify([action, values]);
    if (pending?.signature !== signature) pending = {signature, token: crypto.randomUUID().replaceAll('-', '')};
    busy = true;
    section.setAttribute('aria-busy', 'true');
    for (const button of section.querySelectorAll('button')) button.disabled = true;
    try {
      const data = await request(section, action, {origin, postId, requestToken: pending.token, ...values});
      pending = null;
      if (data.key) applySummary(data);
      if (data.changedComment) {
        const previous = comments.get(data.changedComment.id);
        if (!previous || previous.revision <= data.changedComment.revision) comments.set(data.changedComment.id, data.changedComment);
        renderComments();
      }
      return data;
    } catch (error) {
      if (error.status === 404) unavailable();
      else {
        message(error.message, true);
        if (error.status === 409) retry.hidden = false;
      }
      return null;
    } finally {
      busy = false;
      section.removeAttribute('aria-busy');
      for (const button of section.querySelectorAll('button')) button.disabled = false;
      like.disabled = !ready;
    }
  }
  async function loadComments(append = false, focus = '') {
    if (busy) return;
    busy = true;
    more.disabled = true;
    send.disabled = true;
    message('Loading comments…');
    try {
      const data = await request(section, 'state', null, {origin, postId, after: append ? nextAfter : 0, ...(focus ? {focus} : {})});
      applySummary(data);
      if (!append) comments.clear();
      for (const comment of data.comments) comments.set(comment.id, comment);
      if (mode) {
        const current = comments.get(mode.comment.id);
        if (current && (mode.action === 'edit' ? current.canEdit : current.canReply)) mode.comment = current;
      }
      nextAfter = data.nextAfter;
      loaded = true;
      more.hidden = nextAfter === null;
      renderComments();
      message('');
      if (focus) {
        const target = list.querySelector('[data-comment-id="' + focus + '"]');
        target?.classList.add('is-highlighted');
        target?.scrollIntoView({block: 'center'});
      }
    } catch (error) {
      if (error.status === 404) unavailable();
      else { message(error.message, true); retry.hidden = false; }
    } finally {
      busy = false;
      more.disabled = false;
      send.disabled = false;
      like.disabled = !ready;
    }
  }
  function reportForm(comment) {
    const report = element('form', 'azh-comment-report');
    const reasonLabel = element('label', '', 'Reason');
    const reason = element('select');
    reason.name = 'reason';
    for (const [value, label] of Object.entries({spam: 'Spam', harassment: 'Harassment', inappropriate: 'Inappropriate content', other: 'Other'})) reason.add(new Option(label, value));
    reasonLabel.append(reason);
    const detailLabel = element('label', '', 'Details (optional)');
    const detail = element('textarea');
    detail.name = 'detail'; detail.maxLength = 600; detail.rows = 2;
    detailLabel.append(detail);
    const submit = element('button', 'azh-comment-submit', 'Send report');
    submit.type = 'submit';
    report.append(reasonLabel, detailLabel, submit);
    report.addEventListener('submit', async event => {
      event.preventDefault();
      const result = await mutate('report', {commentId: comment.id, revision: comment.revision, reason: reason.value, detail: detail.value});
      if (result) { report.remove(); message('Your report has been sent to the admin team.'); }
    });
    return report;
  }
  function renderComment(comment) {
    const article = element('article', 'azh-comment');
    article.dataset.commentId = comment.id;
    if (comment.state === 'removed') {
      article.append(element('p', 'azh-comment-removed', 'Comment removed'));
      return article;
    }
    const heading = element('div', 'azh-comment-heading');
    heading.append(element('strong', '', comment.author));
    const time = element('time', '', new Intl.DateTimeFormat('en-US', {month: 'short', day: 'numeric', timeZone: 'America/Phoenix'}).format(new Date(comment.createdAt)));
    time.dateTime = comment.createdAt;
    heading.append(time);
    if (comment.edited) heading.append(element('span', '', 'Edited'));
    article.append(heading);
    if (comment.state === 'hidden') article.append(element('p', 'azh-comment-removed', 'Hidden by an admin'));
    article.append(element('p', 'azh-comment-body', comment.body));
    const actions = element('div', 'azh-comment-actions');
    if (comment.canReply) actions.append(actionButton('Reply', () => compose(comment, 'reply')));
    if (comment.canEdit) actions.append(actionButton('Edit', () => compose(comment, 'edit')));
    if (comment.canDelete) actions.append(actionButton('Delete', async () => {
      if (!confirm('Delete your comment?')) return;
      const result = await mutate('delete', {commentId: comment.id, revision: comment.revision});
      if (result) { cancelCompose(); message('Your comment was deleted.'); }
    }));
    if (comment.canReport) actions.append(actionButton('Report', () => {
      if (!article.querySelector('.azh-comment-report')) article.append(reportForm(comment));
    }));
    if (comment.canModerate) actions.append(actionButton(comment.state === 'hidden' ? 'Restore' : 'Hide', async () => {
      const result = await mutate('moderate', {commentId: comment.id, revision: comment.revision, decision: comment.state === 'hidden' ? 'restore' : 'hide'});
      if (result) await loadComments(false, comment.id);
    }));
    article.append(actions);
    return article;
  }
  function renderComments() {
    list.replaceChildren();
    const rows = Array.from(comments.values()).sort((a, b) => a.sequence - b.sequence);
    const roots = new Map();
    for (const row of rows) {
      if (row.parentId) continue;
      const thread = element('div', 'azh-comment-thread');
      thread.append(renderComment(row));
      roots.set(row.id, thread);
      list.append(thread);
    }
    for (const row of rows) {
      if (!row.parentId) continue;
      let thread = roots.get(row.parentId);
      if (!thread) {
        thread = element('div', 'azh-comment-thread');
        thread.append(element('p', 'azh-comment-removed', 'Earlier comment'));
        roots.set(row.parentId, thread);
        list.append(thread);
      }
      const reply = renderComment(row);
      reply.classList.add('azh-comment-reply');
      thread.append(reply);
    }
    if (!rows.length) list.append(element('p', 'azh-comment-empty', 'Start the conversation.'));
  }
  like.addEventListener('click', async () => {
    const result = await mutate('like', {liked: !summary.liked});
    if (result) message('');
  });
  discussion.addEventListener('toggle', () => { if (discussion.open && !loaded) void loadComments(); });
  more.addEventListener('click', () => void loadComments(true));
  retry.addEventListener('click', () => void loadComments(false, mode?.comment.id || ''));
  context.querySelector('button').addEventListener('click', cancelCompose);
  form.addEventListener('submit', async event => {
    event.preventDefault();
    const currentMode = mode;
    const action = currentMode?.action === 'edit' ? 'edit' : 'comment';
    const values = {body: input.value, ...(action === 'edit'
      ? {commentId: currentMode.comment.id, revision: currentMode.comment.revision}
      : {replyToId: currentMode?.comment.id || ''})};
    const result = await mutate(action, values);
    if (result) {
      input.value = action === 'edit' ? draft : '';
      draft = '';
      mode = null;
      cancelCompose();
      message(action === 'edit' ? 'Comment saved.' : 'Comment posted.');
    }
  });
  const locationQuery = new URL(location.href).searchParams;
  const focus = locationQuery.get('comment');
  if (locationQuery.get('origin') === origin && locationQuery.get('id') === postId && /^[a-f0-9]{32}$/.test(focus || '')) {
    discussion.open = true;
    void loadComments(false, focus);
  }
  return {applySummary, failed(error) { message(error.message, true); retry.hidden = false; }};
}

export async function mountFeedEngagement(root = document) {
  const fresh = Array.from(root.querySelectorAll('[data-post-engagement]')).filter(section => !controllers.has(section));
  for (const section of fresh) controllers.set(section, createDiscussion(section));
  for (let offset = 0; offset < fresh.length; offset += 24) {
    const batch = fresh.slice(offset, offset + 24);
    const targets = batch.map(section => ({origin: section.dataset.origin, postId: section.dataset.postId}));
    try {
      const data = await request(batch[0], 'summaries', null, {targets: JSON.stringify(targets)});
      for (const section of batch) {
        const item = data.items.find(item => item.key === section.dataset.origin + '/' + section.dataset.postId);
        if (item) controllers.get(section).applySummary(item, true);
      }
    } catch (error) {
      for (const section of batch) controllers.get(section).failed(error);
    }
  }
}
void mountFeedEngagement();
