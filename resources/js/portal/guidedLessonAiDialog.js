import { request } from './api.js';
import { signOutPending } from './sessionAccess.js';

export function openGuidedLessonAiDialog(editor, endpoint, addReadings) {
  const dialog = document.createElement('dialog');
  dialog.className = 'guided-wording-helper guided-reading-dialog';
  dialog.dataset.readingDialog = '';
  dialog.setAttribute('aria-labelledby', 'readingDraftTitle');
  dialog.innerHTML = `
    <header><h2 id="readingDraftTitle">Draft reading steps with AI</h2>
      <button type="button" data-return-editor>Back to editor</button></header>
    <form data-generate>
      <label>Lesson objective<input name="objective" maxlength="500" required autofocus
        placeholder="What should students be able to explain?"></label>
      <label>Teaching notes<textarea name="notes" rows="6" maxlength="6000" required
        placeholder="Enter the facts and observations the reading should cover."></textarea></label>
      <p>When you generate suggestions, AquaDissect sends your objective and notes to OpenAI. Enter teaching material only. Leave out student names, scores and other private information.</p>
      <button type="submit">Generate suggestions</button>
    </form>
    <p role="status" aria-live="polite" data-ai-status></p>
    <section data-review hidden>
      <h3 tabindex="-1">Review suggested steps</h3>
      <p>Check each step against your notes. Edit the wording and select the steps to add to your draft.</p>
      <details><summary>Your objective and teaching notes</summary>
        <p data-source-objective></p><p data-source-notes></p></details>
      <form data-choices><div data-proposals></div>
        <div class="clip-editor-actions"><button type="submit" data-apply disabled>Add selected steps</button>
          <button type="button" data-edit-notes>Edit objective and notes</button></div>
      </form>
    </section>`;
  const generate = dialog.querySelector('[data-generate]');
  const review = dialog.querySelector('[data-review]');
  const choices = dialog.querySelector('[data-choices]');
  const apply = dialog.querySelector('[data-apply]');
  const message = dialog.querySelector('[data-ai-status]');
  let generating = false;
  let applying = false;
  const controller = new AbortController();
  const close = () => dialog.close();
  dialog.querySelector('[data-return-editor]').addEventListener('click', close);
  dialog.addEventListener('close', () => {
    controller.abort();
    dialog.remove();
  }, { once: true });
  dialog.addEventListener('cancel', event => event.stopPropagation());
  dialog.querySelector('[data-edit-notes]').addEventListener('click', () => {
    review.hidden = true;
    generate.hidden = false;
    message.textContent = '';
    generate.elements.objective.focus();
  });
  generate.addEventListener('submit', async event => {
    event.preventDefault();
    event.stopPropagation();
    if (generating) return;
    const objective = generate.elements.objective.value.trim();
    const notes = generate.elements.notes.value.trim();
    if (!objective || !notes) {
      message.textContent = 'Enter both a lesson objective and teaching notes.';
      generate.elements[objective ? 'notes' : 'objective'].focus();
      return;
    }
    generating = true;
    for (const field of generate.elements) field.disabled = true;
    message.textContent = 'Drafting suggestions…';
    try {
      const result = await request(endpoint, { method: 'POST', body: { objective, notes }, signal: controller.signal });
      if (!dialog.open || !editor.open || signOutPending()) return;
      if (!Array.isArray(result.steps) || !result.steps.length || result.steps.length > 6) {
        throw new Error('No usable suggestions were returned. Try adding detail to your teaching notes.');
      }
      const cards = result.steps.map(proposalCard);
      dialog.querySelector('[data-proposals]').replaceChildren(...cards);
      dialog.querySelector('[data-source-objective]').textContent = objective;
      dialog.querySelector('[data-source-notes]').textContent = notes;
      generate.hidden = true;
      apply.disabled = true;
      review.hidden = false;
      message.textContent = '';
      review.querySelector('h3').focus();
    } catch (error) {
      if (!dialog.open || !editor.open || controller.signal.aborted) return;
      if (error.status === 429) message.textContent = 'The request limit was reached. Try again later or return to the editor.';
      else if (error.status === 422) message.textContent = error.message;
      else message.textContent = 'AI drafting is unavailable. Retry or go back to the editor to write your lesson manually.';
    } finally {
      generating = false;
      for (const field of generate.elements) field.disabled = false;
    }
  });
  choices.addEventListener('change', () => {
    apply.disabled = !choices.querySelector('[name="selected"]:checked');
  });
  choices.addEventListener('submit', event => {
    event.preventDefault();
    event.stopPropagation();
    if (applying || !dialog.open || signOutPending()) return;
    const selected = [...choices.querySelectorAll('[name="selected"]:checked')];
    if (!selected.length) return;
    applying = true;
    apply.disabled = true;
    try {
      const reviewed = selected.map(input => {
        const fields = input.closest('fieldset').elements;
        return { title: fields.title.value, description: fields.description.value, prompt: fields.prompt.value };
      });
      const firstAdded = addReadings(reviewed);
      close();
      firstAdded?.focus();
    } catch (error) {
      applying = false;
      apply.disabled = false;
      message.textContent = error.message;
    }
  });
  editor.append(dialog);
  dialog.showModal();
}

function proposalCard(step, index) {
  const card = document.createElement('fieldset');
  card.dataset.proposal = '';
  card.innerHTML = `<legend></legend>
    <label class="guided-reading-choice"><input type="checkbox" name="selected"> Include this step</label>
    <label>Step title<input name="title" maxlength="200"></label>
    <label>Instructions<textarea name="description" maxlength="5000" rows="3"></textarea></label>
    <label>Learner task<textarea name="prompt" maxlength="2000" rows="2"></textarea></label>`;
  card.querySelector('legend').textContent = 'Suggested step ' + (index + 1);
  for (const field of ['title', 'description', 'prompt']) {
    if (typeof step?.[field] !== 'string' || !step[field].trim()) throw new Error('Incomplete suggestion.');
    card.elements[field].value = step[field];
  }
  return card;
}
