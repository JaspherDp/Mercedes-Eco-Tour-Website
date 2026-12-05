(() => {
  'use strict';
  const configNode = document.querySelector('[data-property-review-config]');
  if (!configNode) return;
  const config = JSON.parse(configNode.dataset.propertyReviewConfig);
  const dialog = document.querySelector('.property-review-dialog');
  const body = dialog.querySelector('[data-review-body]');
  const subtitle = dialog.querySelector('[data-review-subtitle]');
  const title = dialog.querySelector('#propertyReviewTitle');
  const endpoint = `${config.base}php/property_content_review.php?role=${encodeURIComponent(config.role)}`;
  let lastTarget = null;
  let openSequence = 0;
  function node(tag, text, className) {
    const element = document.createElement(tag);
    if (text != null) element.textContent = text;
    if (className) element.className = className;
    return element;
  }
  async function read(query) {
    const response = await fetch(`${endpoint}&${new URLSearchParams(query)}`, {credentials:'same-origin', cache:'no-store'});
    const data = await response.json();
    if (!response.ok || !data.success) throw new Error(data.message || 'Unable to load this request.');
    return data;
  }
  const sectionName = key => String(key).replace(/^save_/, '').replaceAll('_', ' ');
  const format = value => value == null || value === '' ? '(empty)' : Array.isArray(value) ? value.join('\n') || '(empty)' : typeof value === 'object' ? JSON.stringify(value, null, 2) : String(value);
  function valuePanel(label, value, field) {
    const panel = node('div', null, 'property-review-value');
    if (label === 'Requested update') panel.className += ' is-proposed';
    panel.append(node('strong', label), node('pre', format(value)));
    if (['image_path', 'gallery_images_json'].includes(field)) {
      for (const path of Array.isArray(value) ? value : [value]) {
        if (typeof path !== 'string' || !/^(img|uploads\/hotel_contents)\/[A-Za-z0-9._-]+$/.test(path)) continue;
        const img = node('img'); img.src = config.base + path; img.alt = label + ' photo'; img.loading = 'lazy'; panel.append(img);
      }
    }
    return panel;
  }
  function card(request, fields) {
    const article = node('article', null, 'property-review-card');
    const heading = node('div', null, 'property-review-card-header');
    const identity = node('div');
    identity.append(node('span', sectionName(request.section_key), 'property-review-section'), node('h3', request.property_name));
    heading.append(identity, node('span', request.request_status.toUpperCase(), `property-review-badge is-${request.request_status}`));
    article.append(heading, node('p', `Request #${request.request_id} · Submitted ${request.created_at}`, 'property-review-status'));
    for (const [field, change] of Object.entries(request.changes)) {
      const group = node('section', null, 'property-review-change');
      const columns = node('div', null, 'property-review-columns');
      columns.append(valuePanel('Published when submitted', change.before, field), valuePanel('Requested update', change.after, field));
      group.append(node('h4', fields[field] || field), columns); article.append(group);
    }
    if (request.request_status !== 'pending') {
      article.append(node('p', `Reviewed ${request.reviewed_at || ''}`, 'property-review-status'));
      if (request.review_note) {
        const notePanel = node('section', null, 'property-review-note-panel');
        notePanel.append(node('strong', 'Administrator note'), node('p', request.review_note, 'property-review-note'));
        article.append(notePanel);
      }
    } else if (config.role === 'admin') {
      const decisionPanel = node('section', null, 'property-review-decision-panel');
      const label = node('label', 'Review note (required when rejecting)');
      const note = node('textarea'); note.maxLength = 2000; label.append(note);
      const actions = node('div', null, 'property-review-decisions');
      const approve = node('button', 'Approve update', 'property-review-approve'); approve.type = 'button';
      const reject = node('button', 'Reject update', 'property-review-reject'); reject.type = 'button';
      const status = node('p', '', 'property-review-error'); status.setAttribute('role', 'status');
      async function decide(decision) {
        if (decision === 'rejected' && !note.value.trim()) { status.textContent = 'Enter a note explaining why this update is rejected.'; note.focus(); return; }
        approve.disabled = reject.disabled = true;
        status.textContent = 'Saving decision…';
        try {
          const response = await fetch(endpoint, {method:'POST', credentials:'same-origin', cache:'no-store', headers:{'Content-Type':'application/x-www-form-urlencoded'}, body:new URLSearchParams({csrf_token:config.csrf, request_id:request.request_id, decision, note:note.value})});
          const result = await response.json();
          if (!response.ok || !result.success) throw new Error(result.message || 'Unable to save the decision.');
          const updated = await read({request_id:request.request_id});
          article.replaceWith(card(updated.data[0], updated.fields));
          // Refresh counts and remove Review when no pending requests remain.
          if (typeof window.loadHotels === 'function') window.loadHotels();
          document.dispatchEvent(new CustomEvent('property-review-completed', {detail:{propertyId:request.hotel_resort_id}}));
          window.ItourNotificationInbox?.refresh?.();
        } catch (error) { status.textContent = error.message; approve.disabled = reject.disabled = false; }
      }
      approve.addEventListener('click', () => decide('approved'));
      reject.addEventListener('click', () => decide('rejected'));
      actions.append(reject, approve); decisionPanel.append(label, actions, status); article.append(decisionPanel);
    } else article.append(node('p', 'Awaiting administrator review. Published content has not changed.', 'property-review-status'));
    return article;
  }
  async function open(query, target) {
    const sequence = ++openSequence;
    lastTarget = target || document.activeElement;
    const pendingList = config.role === 'hotel_admin' && query.status === 'pending';
    if (title) title.textContent = pendingList ? 'Pending updates' : config.role === 'admin' ? 'Property update review' : 'Property update details';
    body.replaceChildren(node('p', 'Loading request…')); subtitle.textContent = config.role === 'admin' ? 'Compare the changes and approve or return the request with a note.' : 'View your requested changes and the administrator’s decision.';
    if (!dialog.open) dialog.showModal();
    if (pendingList) subtitle.textContent = 'These changes are awaiting administrator approval. Your published listing stays unchanged until approval.';
    try {
      const result = await read(query);
      if (sequence !== openSequence) return;
      body.replaceChildren(...result.data.map(request => card(request, result.fields)));
      if (!result.data.length) body.append(node('p', pendingList ? 'You have no pending updates.' : 'No pending update requests for this property.'));
    } catch (error) { if (sequence === openSequence) body.replaceChildren(node('p', error.message, 'property-review-error')); }
  }
  dialog.querySelector('[data-review-close]').addEventListener('click', () => dialog.close());
  dialog.addEventListener('close', () => { ++openSequence; lastTarget?.focus?.(); });
  document.addEventListener('click', event => {
    const pendingButton = event.target.closest('[data-pending-content-updates]');
    if (pendingButton && config.role === 'hotel_admin') {
      event.preventDefault();
      open({status:'pending'}, pendingButton);
      return;
    }
    const target = event.target.closest('[data-review-property], [data-content-request]');
    if (!target) return;
    event.preventDefault();
    open(target.dataset.contentRequest ? {request_id:target.dataset.contentRequest} : {property_id:target.dataset.reviewProperty}, target);
  });
  const params = new URLSearchParams(window.location.search);
  const requestParam = config.role === 'admin' ? 'review_request' : 'content_request';
  const id = params.get(requestParam);
  if (/^[1-9]\d*$/.test(id || '')) {
    // Consume notification links once so refresh does not reopen the dialog.
    params.delete(requestParam);
    if (config.role === 'hotel_admin') params.delete('request_sent');
    const query = params.toString();
    window.history.replaceState(window.history.state, '', window.location.pathname + (query ? '?' + query : '') + window.location.hash);
    open({request_id:id});
  }
})();
