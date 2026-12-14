import { request } from './api.js';
import { escapeHtml as e } from './format.js';
import { pendingSignOutKey, signOutPending } from './sessionAccess.js';
import { createUuid } from '../uuid.js';

function editableQuestions(questions, newItem) {
  // Earlier archive imports accepted incomplete question objects. Let staff repair them.
  const ids = new Set();
  const rows = Object.values(questions || {}).map(item => {
    const originalId = String(item?.id ?? '');
    const validId = /^[A-Za-z0-9_-]{1,80}$/.test(originalId) && !['__proto__', 'constructor', 'prototype'].includes(originalId) && !ids.has(originalId);
    const id = validId ? originalId : newItem().id;
    ids.add(id);
    const options = Array.isArray(item?.options) ? item.options.map(option => typeof option === 'string' ? option : '') : [];
    while (options.length < 2) options.push('');
    return { id, question: typeof item?.question === 'string' ? item.question : '', options, answer: item?.answer };
  });
  return rows.length ? rows : [newItem()];
}

function choiceRow(id, text, selected) {
  return `<div data-choice><label><span data-choice-label></span><input data-choice-text required maxlength="500" value="${e(text)}"></label>
    <label><input type="radio" name="answer-${e(id)}" data-correct required ${selected ? 'checked' : ''}> Correct answer</label>
    <button type="button" class="portal-secondary" data-remove-choice>Remove choice</button></div>`;
}

function questionRow(item) {
  return `<fieldset data-question="${e(item.id)}"><legend></legend>
    <label>Question text<textarea data-prompt required maxlength="2000">${e(item.question)}</textarea></label>
    <div data-choices>${item.options.map(text => choiceRow(item.id, text, text !== '' && text === item.answer)).join('')}</div>
    <button type="button" class="portal-secondary" data-add-choice>Add choice</button>
    <button type="button" class="portal-secondary" data-remove-question>Remove question</button></fieldset>`;
}

function refreshLabels(list) {
  const rows = list.querySelectorAll('[data-question]');
  rows.forEach((row, index) => {
    row.querySelector('legend').textContent = `Question ${index + 1}`;
    row.querySelector('[data-remove-question]').disabled = rows.length <= 1;
    const choices = row.querySelectorAll('[data-choice]');
    choices.forEach((choice, choiceIndex) => {
      choice.querySelector('[data-choice-label]').textContent = `Choice ${choiceIndex + 1}`;
      choice.querySelector('[data-remove-choice]').disabled = choices.length <= 2;
    });
    row.querySelector('[data-add-choice]').disabled = choices.length >= 10;
  });
  return rows.length;
}

export function readQuestions(list) {
  return Array.from(list.querySelectorAll('[data-question]'), (row, index) => {
    const options = Array.from(row.querySelectorAll('[data-choice-text]'), input => input.value.trim());
    const question = row.querySelector('[data-prompt]').value.trim();
    const correct = row.querySelector('[data-correct]:checked')?.closest('[data-choice]');
    if (!question || options.some(option => !option) || new Set(options).size !== options.length || !correct) {
      throw new Error(`Complete question ${index + 1} with distinct choices and one correct answer.`);
    }
    return { id: row.dataset.question, question, options, answer: correct.querySelector('[data-choice-text]').value.trim() };
  });
}

export function bindQuestions(form, list, preview, status, questions = []) {
  const newItem = () => ({ id: `q-${createUuid()}`, question: '', options: ['', ''], answer: '' });
  list.innerHTML = editableQuestions(questions, newItem).map(questionRow).join('');
  const update = () => {
    form.querySelector('[data-add-question]').disabled = refreshLabels(list) >= 100;
    preview.hidden = true;
  };
  update();
  form.addEventListener('input', () => { preview.hidden = true; status.textContent = ''; });
  form.addEventListener('click', event => {
    const action = event.target.closest('button[type="button"]');
    if (!action || action.disabled) return;
    const row = action.closest('[data-question]');
    if (!action.matches('[data-preview], [data-add-question], [data-remove-question], [data-add-choice], [data-remove-choice]')) return;
    if (action.hasAttribute('data-preview')) {
      try {
        const items = readQuestions(list);
        preview.innerHTML = `<h3>Student preview</h3><ol>${items.map(item => `<li><strong>${e(item.question)}</strong><ul>${item.options.map(option => `<li>${e(option)}</li>`).join('')}</ul></li>`).join('')}</ol>`;
        preview.hidden = false;
        status.textContent = `Previewing ${items.length} ${items.length === 1 ? 'question' : 'questions'}.`;
      } catch (error) { status.textContent = error.message; }
      return;
    }
    if (action.hasAttribute('data-add-question')) {
      list.insertAdjacentHTML('beforeend', questionRow(newItem()));
      list.lastElementChild.querySelector('[data-prompt]').focus();
    } else if (action.hasAttribute('data-remove-question')) {
      const next = row.nextElementSibling || row.previousElementSibling;
      row.remove();
      next?.querySelector('[data-prompt]').focus();
    } else if (action.hasAttribute('data-add-choice')) {
      const choices = row.querySelector('[data-choices]');
      choices.insertAdjacentHTML('beforeend', choiceRow(row.dataset.question, '', false));
      choices.lastElementChild.querySelector('[data-choice-text]').focus();
    } else if (action.hasAttribute('data-remove-choice')) {
      action.closest('[data-choice]').remove();
      row.querySelector('[data-choice-text]').focus();
    }
    update();
  });
}

export async function openKnowledgeCheckEditor(button) {
  const id = button.dataset.editKnowledgeCheck;
  const slug = encodeURIComponent(button.dataset.speciesSlug);
  const { package: source } = await request(`/api/species/${slug}/packages/${id}/manifest`);
  if (signOutPending() || !button.isConnected) return;
  if (!source.contentData.lesson.steps.some(step => step.kind === 'quiz')) {
    throw new Error('This lesson version has no knowledge-check step.');
  }
  const dialog = document.createElement('dialog');
  dialog.className = 'enhancement-dialog';
  dialog.setAttribute('aria-labelledby', 'knowledge-check-title');
  dialog.innerHTML = `<button type="button" class="portal-secondary" data-close>Close</button><h2 id="knowledge-check-title">Edit knowledge check</h2>
    <p>${e(source.species.commonName)} · v${e(source.packageVersion)}. Edit the formative questions at the end of this lesson. Students receive the new version after independent review, publication and section assignment.</p>
    <form><div data-questions></div><button type="button" class="portal-secondary" data-add-question>Add question</button>
    <button type="button" class="portal-secondary" data-preview>Preview questions</button><section data-preview-area hidden></section>
    <label>New version<input data-version required maxlength="40" placeholder="For example, 1.4.1"></label>
    <button class="portal-primary" type="submit">Save new draft version</button></form>
    <p data-status role="status"></p><a data-draft-link hidden>Open saved draft</a>`;
  const form = dialog.querySelector('form');
  const list = dialog.querySelector('[data-questions]');
  const preview = dialog.querySelector('[data-preview-area]');
  const status = dialog.querySelector('[data-status]');
  const closeButton = dialog.querySelector('[data-close]');
  bindQuestions(form, list, preview, status, source.contentData.quiz.questions);
  const close = () => dialog.close();
  const lock = event => { if (event.key === pendingSignOutKey && event.newValue) close(); };
  window.addEventListener('storage', lock);
  window.addEventListener('aquadissect-authorization-lost', close);
  dialog.addEventListener('close', () => {
    window.removeEventListener('storage', lock);
    window.removeEventListener('aquadissect-authorization-lost', close);
    dialog.remove();
    button.focus();
  }, { once: true });
  closeButton.onclick = close;
  dialog.addEventListener('cancel', event => { if (form.inert) event.preventDefault(); });
  form.onsubmit = async event => {
    event.preventDefault();
    const submit = form.querySelector('[type="submit"]');
    if (submit.disabled) return;
    submit.disabled = true;
    form.inert = true;
    closeButton.disabled = true;
    try {
      const { package: draft } = await request(`/api/staff/species-packages/${id}/knowledge-check-revisions`, {
        method: 'POST', body: { version: form.querySelector('[data-version]').value.trim(), questions: readQuestions(list) },
      });
      if (!dialog.open || signOutPending()) return;
      form.hidden = true;
      status.textContent = `Draft v${draft.version} saved. Open it to preview the lesson and send it for faculty review.`;
      const link = dialog.querySelector('[data-draft-link]');
      const url = new URL(window.AQUADISSECT_ROUTES.manager, window.location.href);
      url.searchParams.set('draft', draft.id);
      link.href = url.href;
      link.hidden = false;
      link.focus();
    } catch (error) { status.textContent = error.message; }
    finally { submit.disabled = false; form.inert = false; closeButton.disabled = false; }
  };
  document.body.append(dialog);
  dialog.showModal();
}
