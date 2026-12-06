import { request } from './api.js';
import { pendingSignOutKey, signOutPending } from './sessionAccess.js';

const titles = {
  assist: 'Improve selected wording',
  draft: 'Draft a learning module',
  simulate: 'Create a practice simulation',
  verdict: 'Draft a teacher verdict',
  mindMap: 'Draft a mind map',
  infographic: 'Draft an infographic',
  teacherReport: 'Draft a private teacher report',
};

function node(tag, text) {
  const element = document.createElement(tag);
  if (text !== undefined) element.textContent = text;
  return element;
}

function field(parent, label, value, maxLength, rows = 1) {
  const wrapper = node('label', label);
  const input = node(rows === 1 ? 'input' : 'textarea');
  if (rows > 1) input.rows = rows;
  input.maxLength = maxLength;
  input.value = value || '';
  wrapper.append(input);
  parent.append(wrapper);
  return input;
}

function readField(input) {
  const value = input.value.trim();
  if (!value || value.length > input.maxLength) {
    input.focus();
    throw new Error('Complete the selected field within the displayed length limit.');
  }
  return value;
}

function option(parent, label) {
  const group = node('fieldset');
  const legend = node('legend');
  const wrapper = node('label');
  wrapper.className = 'guided-reading-choice';
  const checkbox = node('input');
  checkbox.type = 'checkbox';
  checkbox.checked = true;
  wrapper.append(checkbox, document.createTextNode(' '+label));
  legend.append(wrapper);
  group.append(legend);
  parent.append(group);
  return { checkbox, group };
}

function draftReview(container, proposal) {
  const title = option(container, 'Include module title');
  title.input = field(title.group, 'Title', proposal.title, 200);
  const simple = (value, index, category) => {
    const item = option(container, 'Include '+category.toLowerCase()+' '+(index+1));
    item.input = field(item.group, category, value, 2000, 2);
    return item;
  };
  const objectives = proposal.objectives.map((value, index) => simple(value, index, 'Objective'));
  const sections = proposal.sections.map((section, index) => {
    const item = option(container, 'Include reading section '+(index+1));
    item.heading = field(item.group, 'Heading', section.heading, 200);
    item.body = field(item.group, 'Reading', section.body, 20000, 5);
    return item;
  });
  const activities = proposal.activities.map((value, index) => simple(value, index, 'Activity'));
  return () => {
    const draft = {};
    if (title.checkbox.checked) draft.title = readField(title.input);
    const selected = items => items.filter(item => item.checkbox.checked);
    const chosenObjectives = selected(objectives).map(item => readField(item.input));
    const chosenSections = selected(sections).map(item => ({
      heading: readField(item.heading), body: readField(item.body), studentVisible: true, tables: [], images: [],
    }));
    const chosenActivities = selected(activities).map(item => readField(item.input));
    if (chosenObjectives.length) draft.objectives = chosenObjectives;
    if (chosenSections.length) draft.sections = chosenSections;
    if (chosenActivities.length) draft.activities = chosenActivities;
    if (!Object.keys(draft).length) throw new Error('Select at least one part of the proposed module.');
    return draft;
  };
}

function simulationReview(container, proposal) {
  const title = field(container, 'Simulation title', proposal.title, 200);
  const nodes = proposal.nodes.map((step, index) => {
    const group = node('fieldset');
    group.append(node('legend', 'Decision '+(index+1)));
    container.append(group);
    const prompt = field(group, 'Scenario prompt', step.prompt, 3000, 3);
    const choices = step.choices.map((choice, position) => {
      const label = field(group, 'Choice '+(position+1), choice.label, 300);
      const feedback = field(group, 'Feedback for this choice', choice.feedback, 2500, 2);
      const dest = node('label', 'Continue to');
      const next = node('select');
      next.append(new Option('Finish simulation', ''));
      proposal.nodes.slice(index+1).forEach((item, offset) => {
        next.append(new Option('Decision '+(index+offset+2), item.id));
      });
      next.value = choice.next ?? '';
      dest.append(next);
      group.append(dest);
      return { label, feedback, next };
    });
    return { id:step.id, prompt, choices };
  });
  return () => {
    const reachable = new Set([nodes[0].id]);
    const edited = nodes.map((step, index) => {
      if (!reachable.has(step.id)) throw new Error('Link an earlier choice to decision '+(index+1)+'.');
      const labels = new Set();
      const choices = step.choices.map(item => {
        const label = readField(item.label);
        if (labels.has(label.toLowerCase())) throw new Error('Give each choice in a decision a distinct label.');
        labels.add(label.toLowerCase());
        if (item.next.value) reachable.add(item.next.value);
        return { label, feedback:readField(item.feedback), next:item.next.value || null };
      });
      return { id:step.id, prompt:readField(step.prompt), choices };
    });
    return { title:readField(title), nodes:edited };
  };
}

/** The editor owns the accepted copy. Opening or closing this dialog never saves a module. */
export function openTeachingModuleAi({ action, objective = '', notes = '', sourceText = '', revision, getRevision, onAccept, launcher, reviewSuggestion }) {
  if (!Object.hasOwn(titles, action) || signOutPending()) return;
  const dialog = node('dialog');
  dialog.className = 'guided-wording-helper guided-reading-dialog';
  dialog.setAttribute('aria-label', titles[action]);
  dialog.innerHTML = `
    <header><h2></h2><button type="button" data-close>Back to module</button></header>
    <form data-input><div data-fields></div><p>Use course material or fictional examples. Leave out student names, submissions and grades.</p>
      <button type="submit">Review text to send</button></form>
    <section data-confirm hidden><h3 tabindex="-1">Text to send to OpenAI</h3><dl data-outbound></dl>
      <button type="button" data-send>Send to OpenAI</button> <button type="button" data-edit>Edit source text</button></section>
    <section data-review hidden><h3 tabindex="-1">Review the suggestion</h3>
      <form data-accept><div data-proposal></div><button type="submit" data-apply>Use reviewed suggestion</button>
      <button type="button" data-discard>Discard suggestion</button></form></section>
    <p role="status" aria-live="polite" data-status></p>`;
  dialog.querySelector('h2').textContent = titles[action];
  const get = selector => dialog.querySelector(selector);
  const inputForm = get('[data-input]');
  const confirm = get('[data-confirm]');
  const review = get('[data-review]');
  const status = get('[data-status]');
  const send = get('[data-send]');
  const fields = get('[data-fields]');
  const objectiveField = field(fields, 'Learning objective', objective, 500, 2);
  const notesLabel = action === 'verdict' ? 'Teaching criteria and fictional example' : 'Teaching notes';
  const notesField = field(fields, notesLabel, notes, 6000, 4);
  const sourceField = field(fields, 'Selected course text', sourceText, 12000, 5);
  if (action === 'assist') sourceField.required = true;
  if (action === 'verdict') fields.prepend(node('p', 'Teacher edition only. Review a model conclusion and its rationale for a fictional response.'));
  if (action === 'simulate') fields.prepend(node('p', 'Create an ungraded branching scenario with a choice and feedback at each decision.'));
  const abort = new AbortController();
  const close = () => { if (dialog.open) dialog.close(); };
  const onLock = e => { if (e.key === pendingSignOutKey && e.newValue) close(); };
  window.addEventListener('aquadissect-authorization-lost', close);
  window.addEventListener('storage', onLock);
  dialog.addEventListener('close', () => {
    abort.abort();
    window.removeEventListener('aquadissect-authorization-lost', close);
    window.removeEventListener('storage', onLock);
    dialog.remove();
    if (launcher?.isConnected) launcher.focus();
  }, { once:true });
  get('[data-close]').onclick = close;
  get('[data-discard]').onclick = close;
  let material, readSuggestion;
  let busy = false;
  const current = () => (!launcher || launcher.isConnected) && (!getRevision || getRevision() === revision) && !signOutPending();
  const stale = () => { status.textContent = 'The module changed. Return to the editor and start a new suggestion.'; };
  inputForm.onsubmit = event => {
    event.preventDefault();
    material = { objective:objectiveField.value.trim(), notes:notesField.value.trim(), sourceText:sourceField.value.trim() };
    for (const input of [objectiveField,notesField,sourceField]) {
      if (input.value.trim().length > input.maxLength) { status.textContent='Shorten the selected material before submitting.'; input.focus(); return; }
    }
    if (!Object.values(material).some(Boolean)) {
      status.textContent = 'Enter an objective, teaching notes or a selected excerpt.'; return;
    }
    if (action === 'assist' && !material.sourceText) { status.textContent = 'Enter the wording to improve.'; sourceField.focus(); return; }
    const preview = get('[data-outbound]');
    preview.replaceChildren();
    for (const [label, text] of [['Learning objective', material.objective],[notesLabel,material.notes],['Selected course text',material.sourceText]]) {
      const value = node('dd', text || '(empty)');
      value.style.whiteSpace = 'pre-wrap';
      value.style.overflowWrap = 'anywhere';
      preview.append(node('dt', label), value);
    }
    inputForm.hidden = true; confirm.hidden = false;
    status.textContent = ''; confirm.querySelector('h3').focus();
  };
  get('[data-edit]').onclick = () => {
    confirm.hidden = true; inputForm.hidden = false; status.textContent = ''; objectiveField.focus();
  };
  send.onclick = async () => {
    if (busy || !material) return;
    if (!current()) { stale(); return; }
    busy = true;
    send.disabled = get('[data-edit]').disabled = true;
    status.textContent = 'Preparing a suggestion…';
    try {
      const result = await request('/api/teaching-modules/ai', { method:'POST', body:{ action,...material }, signal:abort.signal });
      if (!dialog.open || abort.signal.aborted) return;
      if (!current()) { stale(); return; }
      const proposal = get('[data-proposal]');
      proposal.replaceChildren();
      if (reviewSuggestion) readSuggestion = reviewSuggestion(proposal, result.suggestion);
      else if (action === 'draft') readSuggestion = draftReview(proposal, result.suggestion);
      else if (action === 'simulate') readSuggestion = simulationReview(proposal, result.suggestion);
      else {
        const text = field(proposal, action === 'verdict' ? 'Teacher-only fictional debrief' : 'Revised wording', result.suggestion,20000,8);
        readSuggestion = () => readField(text);
      }
      confirm.hidden = true; review.hidden = false;
      status.textContent = reviewSuggestion
        ? 'Review this proposal, then choose Use reviewed suggestion to open it for editing.'
        : 'Edit the suggestion before accepting it. Your module has not been changed.';
      review.querySelector('h3').focus();
    } catch (error) {
      if (dialog.open && !abort.signal.aborted) status.textContent = error.status === 429
        ? 'Request limit reached. Try again later or continue editing manually.'
        : error.status === 422 ? error.message : 'AI suggestions are unavailable. Retry or return to the module editor.';
    } finally {
      busy = false; send.disabled = get('[data-edit]').disabled = false;
    }
  };
  get('[data-accept]').onsubmit = async event => {
    event.preventDefault();
    if (!readSuggestion || busy) return;
    if (!current()) { stale(); return; }
    busy = true; get('[data-apply]').disabled = true;
    try {
      await onAccept({action,value:readSuggestion(),authorship:'ai_assisted_author_accepted'});
      close();
    } catch(error) { status.textContent = error.message; }
    finally { busy = false; get('[data-apply]').disabled = false; }
  };
  document.body.append(dialog);
  dialog.showModal();
  objectiveField.focus();
  return dialog;
}
