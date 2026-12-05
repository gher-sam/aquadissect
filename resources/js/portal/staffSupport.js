import { helpRequest as api } from './assessmentHelp.js';
import { escapeHtml as esc } from './format.js';
import { createUuid } from '../uuid.js';

const labels = { academic: 'Lesson or class activity', technical: 'Technical problem', account: 'Account access' };
const roles = { student: 'Student', instructor: 'Instructor', program_head: 'Program Head', admin: 'Administrator' };
const when = value => new Date(value).toLocaleString(undefined, { dateStyle: 'medium', timeStyle: 'short' });
const submitButton = (text, disabled = false) => '<button class="portal-primary" type="submit"' + (disabled ? ' disabled' : '') + '>' + text + '</button>';

export function composeSupport(root, { technical = false, sent }) {
  const form = document.createElement('form');
  form.className = 'rh-form';
  form.innerHTML = `<h3>New staff message</h3><label>Topic<select name="category">${Object.entries(labels).filter(([id]) => !technical || id === 'technical').map(([id, title]) => '<option value="'+id+'">'+title+'</option>').join('')}</select></label>
    <label>Send to<select name="destination" required></select></label>
    <label>Your message<textarea name="message" rows="4" maxlength="2000" required placeholder="Describe what you need help with."></textarea></label>
    <p class="rh-note">Only the message you review will be shared. Leave out passwords and sign-in codes.</p>
    <div data-compose-actions>${submitButton('Review message', true)}</div><p role="status" data-compose-status></p>`;
  root.replaceChildren(form);
  const { category, destination, message } = form.elements;
  const actions = form.querySelector('[data-compose-actions]');
  const status = form.querySelector('[data-compose-status]');
  const requestId = createUuid();
  let lookup = 0, reviewing = false, sending = false;
  async function options() {
    const serial = ++lookup;
    destination.disabled = true;
    destination.replaceChildren();
    actions.querySelector('[type=submit]').disabled = true;
    status.textContent = 'Checking available recipients…';
    try {
      const { destinations } = await api('/api/support/destinations?category=' + category.value);
      if (serial !== lookup || !form.isConnected) return;
      if (destinations.length > 1) destination.add(new Option('Choose your section and recipient', ''));
      for (const item of destinations) destination.add(new Option(item.label, item.key));
      destination.disabled = false;
      actions.querySelector('[type=submit]').disabled = false;
      status.textContent = '';
    } catch (error) {
      if (serial !== lookup) return;
      status.textContent = error.message;
      const retry = document.createElement('button');
      retry.type = 'button'; retry.textContent = 'Retry recipients'; retry.onclick = options;
      status.append(' ', retry);
    }
  }
  function edit() {
    reviewing = false;
    category.disabled = destination.disabled = message.readOnly = false;
    actions.innerHTML = submitButton('Review message');
    status.textContent = '';
    message.focus();
  }
  category.onchange = options;
  form.onsubmit = async event => {
    event.preventDefault();
    if (sending || !destination.value || !message.value.trim()) return;
    if (!reviewing) {
      reviewing = true;
      category.disabled = destination.disabled = message.readOnly = true;
      actions.innerHTML = '<p>Recipient <strong>' + esc(destination.selectedOptions[0].text) + '</strong></p><div class="rh-actions"><button type="button" class="portal-secondary" data-edit>Edit message</button>' + submitButton('Send to staff') + '</div>';
      actions.querySelector('[data-edit]').onclick = edit;
      actions.querySelector('[type=submit]').focus();
      return;
    }
    sending = true;
    actions.querySelectorAll('button').forEach(b => { b.disabled = true; });
    status.textContent = 'Sending…';
    try {
      const result = await api('/api/support/threads', { method: 'POST', body: { category: category.value, destination: destination.value, message: message.value.trim(), requestId } });
      if (form.isConnected) sent(result.id);
    } catch (error) {
      if (error.status === 409) { edit(); await options(); }
      status.textContent = error.message;
    } finally {
      sending = false;
      actions.querySelectorAll('button').forEach(b => { b.disabled = false; });
    }
  };
  void options();
}

export function setupInbox(page) {
  const inbox = page.querySelector('[data-support-inbox]');
  const detail = page.querySelector('[data-support-detail]');
  let listPage = 1, selected = null, messagePage = 1, listSerial = 0, detailSerial = 0;
  function emptyDetail() {
    selected = null; detailSerial++;
    detail.innerHTML = '<h2>Conversation</h2><p>Choose a conversation to read its messages, or start a new one.</p>';
  }
  async function list() {
    const serial = ++listSerial;
    try {
      const result = await api('/api/support/threads?page=' + listPage);
      if (serial !== listSerial) return;
      inbox.innerHTML = `<div class="rh-line"><h2>Conversations</h2><button class="portal-primary" type="button" data-new>New message</button></div>
        <ul class="rh-threads">${result.threads.map(t => '<li><button type="button" data-thread="'+t.id+'" '+(t.id === selected ? 'aria-current="true"' : '')+'><strong>'+esc(labels[t.category])+'</strong><span>'+esc(t.requester)+' · '+esc(t.destination)+'</span><small>'+ (t.closed ? 'Closed' : 'Open')+' · '+esc(when(t.updatedAt))+'</small></button></li>').join('')}</ul>
        ${result.threads.length ? '' : '<p>Your conversations will appear here.</p>'}
        <div class="rh-actions"><button type="button" data-prev ${listPage <= 1 ? 'disabled' : ''}>Previous</button><span>Page ${listPage}</span><button type="button" data-next ${result.more ? '' : 'disabled'}>Next</button></div>`;
    } catch (error) { if (serial === listSerial) inbox.textContent = error.message; }
  }
  async function read(id, focus = false) {
    const changed = selected !== id;
    if (changed) { messagePage = 1; detail.textContent = 'Opening conversation…'; }
    const serial = ++detailSerial;
    selected = id;
    try {
      const data = await api('/api/support/threads/' + id + '?page=' + messagePage);
      if (serial !== detailSerial) return;
      const { thread, messages, older } = data;
      const draft = detail.querySelector('textarea')?.value || '';
      const draftId = detail.querySelector('form')?.dataset.request || createUuid();
      detail.innerHTML = `<div class="rh-line"><h2 tabindex="-1">${esc(labels[thread.category])}</h2><button type="button" data-state>${thread.closed ? 'Reopen' : 'Close'} conversation</button></div>
        <p>${esc(thread.requester)} · ${esc(thread.destination)}</p>
        <ol class="rh-log">${messages.map(m => '<li class="'+(m.mine ? 'rh-mine' : '')+'"><strong>'+esc(m.mine ? 'You' : roles[m.role])+'</strong><small>'+esc(when(m.at))+'</small><p>'+esc(m.message)+'</p></li>').join('')}</ol>
        ${older || messagePage > 1 ? '<div class="rh-actions"><button type="button" data-older '+(!older?'disabled':'')+'>Older messages</button><button type="button" data-newer '+(messagePage<=1?'disabled':'')+'>Newer messages</button></div>' : ''}
        ${thread.closed ? '<p class="rh-note">Closed conversations are deleted after 90 days. Reopen to reply.</p>' : '<form class="rh-form"><label>Your reply<textarea name="message" maxlength="2000" rows="3" required></textarea></label>'+submitButton('Send reply')+'</form>'}<p data-thread-status role="status"></p>`;
      if (!thread.closed) {
        detail.querySelector('textarea').value = draft;
        detail.querySelector('form').dataset.request = draftId;
      }
      if (focus) detail.querySelector('h2').focus();
    } catch (error) {
      if (serial === detailSerial) { selected = null; detail.textContent = error.message; }
    }
  }
  inbox.addEventListener('click', e => {
    const btn = e.target.closest('button');
    if (!btn) return;
    if (btn.hasAttribute('data-new')) {
      selected = null; detailSerial++;
      composeSupport(detail, { sent: id => { listPage = 1; void read(id, true); void list(); } });
      detail.querySelector('select').focus();
    } else if (btn.dataset.thread) {
      void read(Number(btn.dataset.thread), true); void list();
    } else if (btn.hasAttribute('data-next') || btn.hasAttribute('data-prev')) {
      listPage += btn.hasAttribute('data-next') ? 1 : -1; void list();
    }
  });
  detail.addEventListener('click', async e => {
    const btn = e.target.closest('button');
    if (!btn || !selected) return;
    if (btn.hasAttribute('data-state')) {
      const id = selected;
      btn.disabled = true;
      try {
        await api('/api/support/threads/' + id, { method: 'PATCH', body: { closed: !btn.textContent.startsWith('Reopen') } });
        if (selected === id) await read(id, true);
        void list();
      } catch (error) {
        if (selected === id) { detail.querySelector('[data-thread-status]').textContent = error.message; btn.disabled = false; }
      }
    } else if (btn.hasAttribute('data-older') || btn.hasAttribute('data-newer')) {
      messagePage += btn.hasAttribute('data-older') ? 1 : -1; void read(selected, true);
    }
  });
  detail.addEventListener('submit', async e => {
    if (!selected || !e.target.dataset.request) return;
    e.preventDefault();
    const form = e.target, id = selected, button = form.querySelector('button');
    if (button.disabled || !form.elements.message.value.trim()) return;
    button.disabled = true;
    try {
      await api('/api/support/threads/' + id + '/messages', { method: 'POST', body: { message: form.elements.message.value.trim(), requestId: form.dataset.request } });
      if (selected === id) { form.reset(); form.dataset.request = createUuid(); messagePage = 1; await read(id); }
      void list();
    } catch (error) { if (form.isConnected) { detail.querySelector('[data-thread-status]').textContent = error.message; button.disabled = false; } }
  });
  function clear() { listSerial++; emptyDetail(); inbox.replaceChildren(); detail.replaceChildren(); }
  function refresh() { void list(); if (selected) void read(selected); }
  emptyDetail(); void list();
  return { clear, refresh };
}
