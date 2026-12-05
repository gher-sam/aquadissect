import { appUrl } from './api.js';
import { helpRequest as api, scoredHelpActive, setupScoredHelp } from './assessmentHelp.js';
import { composeSupport, setupInbox } from './staffSupport.js';
import { pendingSignOutKey, signOutPending } from './sessionAccess.js';
import { escapeHtml as esc } from './format.js';

const troubleshooting = 'Keep the activity open and check your connection. In First Dive and Return Dive, choose an option and continue to Review answers before submitting. If submission is uncertain, reconnect and check My class for the recorded result.';
const scopes = { student: 'Your learning records', instructor: 'Your assigned sections', program_head: 'MB 304L sections', admin: 'Institutional records' };
const hints = { student: 'How do I open my assigned lesson?', instructor: 'How do I assign a lesson?', program_head: 'Where can I review section progress?', admin: 'How do I enroll a student?' };
const link = (url, label) => '<a href="'+esc(url)+'" target="_blank" rel="noopener">'+esc(label)+'</a>';

export function setupReefHelp() {
  const dialog = document.querySelector('#reefHelp');
  const actor = window.AQUADISSECT_BOOTSTRAP?.user;
  if (!dialog || !actor || signOutPending()) return;
  setupScoredHelp();
  const page = document.querySelector('[data-portal-panel="support"]');
  const inbox = page ? setupInbox(page) : null;
  const body = dialog.querySelector('[data-help-body]');
  const status = dialog.querySelector('[data-help-status]');
  let mode = 'chat', serial = 0, localTechnical = false, restricted = false, opener = null, loggedOut = false;
  let section = '', learner = '', chosenSource = '';
  const current = id => !loggedOut && !signOutPending() && dialog.open && serial === id;
  const turnHtml = turn => '<li><div class="rh-question"><strong>You</strong><p>'+esc(turn.question)+'</p></div><div class="rh-answer"><strong>'+esc(turn.kind === 'ai' ? 'Reef Help · AI' : turn.kind === 'records' ? 'Learning records' : 'Guide excerpt')+'</strong><p>'+esc(turn.text)+'</p>'+
    (turn.citations || []).map(c => link(c.url, c.title)).join(' ')+(turn.kind === 'records' ? '<button type="button" data-help-mode="records">Open learning records</button>' : '')+'</div></li>';

  function setMode(next) {
    mode = next;
    for (const btn of dialog.querySelectorAll('nav [data-help-mode]')) {
      btn.setAttribute('aria-pressed', String(btn.dataset.helpMode === mode));
      btn.disabled = restricted && btn.dataset.helpMode === 'records';
    }
  }
  function technical(text) {
    restricted = true;
    setMode('chat');
    body.innerHTML = '<h3>Technical help during a scored activity</h3><p>'+esc(text || troubleshooting)+'</p><button type="button" class="portal-secondary" data-help-mode="staff">Contact technical support</button>';
  }
  function staff() {
    body.innerHTML = '<div data-compose></div><p>'+link(appUrl('/support'), 'Open staff conversations')+'</p>';
    composeSupport(body.querySelector('[data-compose]'), { technical: restricted, sent() {
      body.innerHTML = '<h3>Message sent</h3><p>Staff can reply in your private conversation.</p>'+link(appUrl('/support'), 'Open staff conversations');
      inbox?.refresh();
    } });
  }
  function chat(data) {
    body.innerHTML = `<form class="rh-form" data-ask>
      <label>Sources<select name="source"><option value="">Find a guide for my question</option>${data.sources.map(s => '<option value="'+esc(s.id)+'">'+esc(s.type+' · '+s.title+(s.section ? ' · '+s.section : ''))+'</option>').join('')}</select></label>
      <ol class="rh-chat-log" aria-label="This session’s conversation">${data.history.map(turnHtml).join('')}</ol>
      <label>Your question<textarea name="message" rows="2" maxlength="700" required placeholder="${esc(hints[actor.role])}"></textarea></label>
      <p class="rh-note">AI uses matching guide or lesson excerpts. Learning records stay in AquaDissect.</p>
      <div class="rh-actions"><button type="submit" class="portal-primary">Ask Reef Help</button><button type="button" data-clear ${data.history.length ? '' : 'hidden'}>Clear chat</button></div></form>`;
    const form = body.querySelector('form');
    if ([...form.elements.source.options].some(o => o.value === chosenSource)) form.elements.source.value = chosenSource;
    form.elements.source.onchange = () => { chosenSource = form.elements.source.value; };
    const log = form.querySelector('ol');
    log.scrollTop = log.scrollHeight;
  }
  async function records(id) {
    const params = new URLSearchParams();
    if (section) params.set('classId', section);
    if (learner) params.set('learnerId', learner);
    const data = await api('/api/help/records?' + params);
    if (!current(id)) return;
    if (data.technical) { technical(data.instructions); return; }
    const options = (list, selected) => list.map(i => '<option value="'+Number(i.id)+'" '+(String(i.id)===selected?'selected':'')+'>'+esc(i.name)+'</option>').join('');
    body.innerHTML = `<h3>${esc(scopes[actor.role])}</h3><p class="rh-note">Retrieved directly from AquaDissect. ${esc(data.from)} to ${esc(data.to)}.</p>
      <div class="rh-filters"><label>Section<select data-record-section><option value="">All my sections</option>${options(data.classes, section)}</select></label>
      ${actor.role === 'student' ? '' : '<label>Learner<select data-record-learner><option value="">All available learners</option>'+options(data.learners, learner)+'</select></label>'}</div>
      <p>${data.count ? 'Showing '+data.rows.length+' of '+data.count+' saved records.' : 'No saved records in this period.'}</p>
      <ul class="rh-records">${data.rows.map(r => '<li><strong>'+esc(r.activity)+'</strong><span>'+esc((actor.role === 'student' ? '' : r.learner+' · ')+r.section)+'</span><span>'+esc(r.status)+(r.score === null ? '' : ' · '+esc(r.score)+' / '+esc(r.total))+'</span></li>').join('')}</ul>
      ${link(appUrl('/reports'), 'Open full Reports')}`;
  }
  async function render(next = mode) {
    const id = ++serial;
    restricted = localTechnical || scoredHelpActive();
    if (restricted && next === 'records') next = 'chat';
    setMode(next);
    status.textContent = '';
    if (restricted) {
      if (mode === 'staff') staff(); else technical();
      return;
    }
    if (!navigator.onLine) {
      body.innerHTML = '<h3>Offline help</h3><p>Keep your prepared lesson open. AquaDissect can synchronize queued work when you reconnect. Reconnect to view learning records, ask AI, or send a private staff message.</p>';
      return;
    }
    body.innerHTML = '<p role="status">Opening help…</p>';
    try {
      const data = await api('/api/help');
      if (!current(id)) return;
      restricted = data.technical || scoredHelpActive();
      if (restricted && mode !== 'staff') { technical(data.instructions); return; }
      setMode(mode);
      if (mode === 'staff') staff();
      else if (mode === 'records') await records(id);
      else chat(data);
    } catch (error) {
      if (!current(id)) return;
      body.innerHTML = '<h3>Help could not connect</h3><p>'+esc(error.message)+'</p><p>'+link(appUrl('/help'), 'Open Help & guide')+'</p><button type="button" data-help-retry>Try again</button>';
    }
  }
  document.addEventListener('click', e => {
    const launch = e.target.closest('[data-open-reef-help]');
    if (!launch || loggedOut || signOutPending()) return;
    opener = launch; localTechnical = launch.dataset.openReefHelp === 'technical';
    section = learner = ''; dialog.showModal(); void render('chat');
  });
  dialog.addEventListener('close', () => { serial++; body.replaceChildren(); status.textContent = ''; opener?.focus(); });
  dialog.addEventListener('click', async e => {
    const btn = e.target.closest('button');
    if (!btn) return;
    if (btn.hasAttribute('data-help-close')) dialog.close();
    else if (btn.dataset.helpMode) void render(btn.dataset.helpMode);
    else if (btn.hasAttribute('data-help-retry')) void render();
    else if (btn.hasAttribute('data-clear')) {
      btn.disabled = true;
      try { await api('/api/help/history', { method: 'DELETE' }); await render('chat'); }
      catch (error) { status.textContent = error.message; btn.disabled = false; }
    }
  });
  dialog.addEventListener('change', e => {
    if (e.target.hasAttribute('data-record-section')) { section = e.target.value; learner = ''; void render('records'); }
    if (e.target.hasAttribute('data-record-learner')) { learner = e.target.value; void render('records'); }
  });
  dialog.addEventListener('submit', async e => {
    if (!e.target.matches('[data-ask]')) return;
    e.preventDefault();
    const form = e.target, id = serial;
    const ask = form.querySelector('[type=submit]');
    if (ask.disabled || !form.elements.message.value.trim()) return;
    ask.disabled = true; status.textContent = 'Reading the selected source…';
    try {
      const data = await api('/api/help/ask', { method: 'POST', body: { message: form.elements.message.value.trim(), source: form.elements.source.value || null } });
      if (!current(id)) return;
      if (data.technical || scoredHelpActive()) { technical(data.instructions); status.textContent = ''; return; }
      const log = form.querySelector('ol');
      log.insertAdjacentHTML('beforeend', turnHtml(data.turn));
      log.scrollTop = log.scrollHeight; form.elements.message.value = '';
      form.querySelector('[data-clear]').hidden = false; status.textContent = 'Reply ready.';
      form.elements.message.focus();
    } catch (error) { if (current(id)) status.textContent = error.message; }
    finally { ask.disabled = false; }
  });
  function wipe() {
    loggedOut = true; ++serial; inbox?.clear(); if (dialog.open) dialog.close();
    body.replaceChildren(); status.textContent = '';
  }
  async function recheck() {
    if (loggedOut || signOutPending() || document.hidden) return;
    if (dialog.open) {
      try {
        const data = await api('/api/help');
        if (dialog.open && (data.technical || scoredHelpActive() || localTechnical) !== restricted) void render();
      } catch (error) { if ([401,403,409,419].includes(error.status)) wipe(); }
    }
    inbox?.refresh();
  }
  window.addEventListener('aquadissect-help-mode', recheck);
  window.addEventListener('aquadissect-authorization-lost', wipe);
  window.addEventListener('aquadissect-offline-media-locked', wipe);
  window.addEventListener('storage', e => { if (e.key === pendingSignOutKey && e.newValue === '1') wipe(); });
  document.addEventListener('click', e => { if (e.target.closest('[data-portal-signout]')) wipe(); }, true);
  document.addEventListener('visibilitychange', recheck);
  window.addEventListener('pagehide', wipe, { once: true });
}
