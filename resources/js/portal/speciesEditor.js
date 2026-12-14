import { request } from './api.js';
import { escapeHtml as e } from './format.js';
import { pendingSignOutKey, signOutPending } from './sessionAccess.js';
import { bindQuestions, readQuestions } from './knowledgeCheckEditor.js';
import { validPolygon } from '../anatomyRegions.js';

const layers = { natural: 'Whole fish', external: 'External anatomy', internal: 'Internal anatomy' };
const stages = ['Species', 'Images', 'Structures', 'Questions', 'Review'];
const field = (key, label, max, area = false) => `<label>${label}${area
  ? `<textarea data-field="${key}" rows="2" maxlength="${max}" required></textarea>`
  : `<input data-field="${key}" maxlength="${max}" required>`}</label>`;
const values = node => Object.fromEntries([...node.querySelectorAll('[data-field]')].map(input => [input.dataset.field, input.value.trim()]));
const button = (action, label) => `<button type="button" class="portal-secondary" data-${action}>${label}</button>`;

function referenceRow() {
  return `<div class="sp-line" data-reference>${field('title', 'Reference title', 200)}
    <label>HTTPS link<input data-field="url" type="url" required pattern="https://.+" maxlength="2000" placeholder="https://"></label>
    ${button('remove-reference', 'Remove')}</div>`;
}

function imageCard(layer) {
  return `<fieldset data-image="${layer}"><legend>${layers[layer]}</legend><div class="sp-columns">
    <div><label>${layers[layer]} image<input type="file" accept="image/jpeg,image/png,image/webp" required></label>
      <img alt="${layers[layer]} preview" hidden></div>
    <div>${field('source', 'Image source or credit', 1000)}
      <label>Creation method<select data-field="method" required><option value="">Select method</option>
      <option>Specimen photograph</option><option>Hand-drawn or digital illustration</option>
      <option>AI-assisted or AI-generated illustration</option></select></label>
      ${field('license', 'License or permission for use', 500)}</div></div></fieldset>`;
}

function markup() {
  return `<form novalidate>
    <header><div class="sp-line"><h2 id="sp-title">Add fish species</h2>${button('close','Close')}</div>
      <ol>${stages.map(name => `<li>${name}</li>`).join('')}</ol></header>
    <main>
      <section><h3>Species and lesson details</h3>
        <p>Prepare a private first version. All fields are required. Use role-only credits and leave out personal information.</p>
        <div data-identity>
          <div class="sp-columns">${field('commonName','Common name',150)}${field('scientificName','Scientific name',120)}
          ${field('taxonomicGroup','Taxonomic group',80)}${field('title','Lesson title',200)}</div>
          ${field('description','Specimen introduction',3000,true)}
          ${field('safety','Safety notice for students',2000,true)}
          ${field('objective','Learning objective',1000,true)}
          <label>Estimated minutes<input type="number" data-field="duration" min="1" max="600" required></label>
        </div>
        <h3>Anatomy references</h3><p>Provide sources that cover the structures on both images. Include up to eight.</p>
        <div data-references>${referenceRow()}</div>${button('add-reference','Add reference')}
      </section>
      <section hidden><h3>Lesson images</h3><p>Choose a PNG, JPEG or WebP for each view, up to 20 MiB and 20 megapixels each. Replacing an image clears its outlines and credits.</p>
        ${Object.keys(layers).map(imageCard).join('')}
      </section>
      <section hidden><h3>Structures and guided tasks</h3><p>Add structures in lesson order. Each becomes a step with its own task. Trace at least one structure.</p>
        <div class="sp-line"><label>Current structure<select data-current></select></label>
        ${button('external','Add external')}${button('internal','Add internal')}</div>
        <div data-parts></div>
      </section>
      <section hidden><h3>Formative knowledge check</h3><p>Choose one correct answer per question. The check follows all guided tasks.</p>
        <div data-questions></div>${button('add-question','Add question')}${button('preview','Preview questions')}<div data-preview-area hidden></div>
      </section>
      <section hidden><h3>Review the first lesson</h3><div data-review></div>
        <p>Saving creates a private, immutable v1.0.0 draft. Preview the lesson before sending it for independent faculty review. Publication and class assignment are separate steps.</p>
      </section>
    </main>
    <footer><div role="status"></div><div class="sp-line">${button('back','Back')}<button type="submit" class="portal-primary">Next</button></div></footer>
  </form>`;
}

// Use the same upright pixels for tracing and upload, including rotated phone photos.
async function prepareImage(file) {
  if (file.size > 20 * 1024 * 1024 || !['image/png','image/jpeg','image/webp'].includes(file.type)) {
    throw new Error('Choose a PNG, JPEG or WebP up to 20 MiB.');
  }
  const bitmap = await createImageBitmap(file);
  try {
    if (bitmap.width * bitmap.height > 20000000 || Math.max(bitmap.width, bitmap.height) > 16383) {
      throw new Error('Use an image up to 20 megapixels and 16,383 pixels per side.');
    }
    const canvas = document.createElement('canvas');
    canvas.width = bitmap.width;
    canvas.height = bitmap.height;
    canvas.getContext('2d').drawImage(bitmap, 0, 0);
    const blob = await new Promise(resolve => canvas.toBlob(resolve, 'image/webp', 0.98));
    if (!blob || blob.size > 20 * 1024 * 1024) throw new Error('Use a smaller image for this layer.');
    return blob;
  } finally { bitmap.close(); }
}

function partEditor(layer, status) {
  const node = document.createElement('fieldset');
  node.innerHTML = `<legend>${layers[layer]}</legend>
    <div class="sp-columns"><div>
      ${field('name','Structure name',200)}${field('system','Body system',150)}
      ${field('summary','Function',1000,true)}${field('detail','Detailed explanation',3000,true)}
      ${field('task','Guided task for the student',1000,true)}
    </div><div>
      <p>Select points in order around the visible boundary. The last point connects to the first.</p>
      <div class="sp-trace"><img alt="${layers[layer]} to outline" draggable="false"><svg viewBox="0 0 100 100" preserveAspectRatio="none" aria-hidden="true"></svg></div>
      <output aria-live="polite"></output>
      <div class="sp-line">${button('undo','Undo point')}${button('clear','Clear outline')}</div>
      <details><summary>Enter points by keyboard</summary><div class="sp-line">
        <label>X (%)<input type="number" step="any" min="0" max="100"></label>
        <label>Y (%)<input type="number" step="any" min="0" max="100"></label>${button('point','Add point')}</div></details>
      <label class="sp-check"><input type="checkbox"> Boundary unavailable</label>
      <label hidden>Reason for leaving this structure unmapped<textarea minlength="10" maxlength="1000"></textarea></label>
    </div></div>${button('remove-part','Remove structure')}`;
  const trace = node.querySelector('.sp-trace');
  const unmapped = node.querySelector('input[type=checkbox]');
  const reason = node.querySelector('label[hidden] textarea');
  const points = [];
  function draw() {
    const disabled = unmapped.checked;
    reason.closest('label').hidden = !disabled;
    reason.required = disabled;
    trace.toggleAttribute('data-disabled', disabled);
    node.querySelectorAll('[data-undo],[data-clear]').forEach(b => b.disabled = disabled || !points.length);
    node.querySelector('[data-point]').disabled = disabled;
    const visible = disabled ? [] : points;
    const valid = validPolygon(visible);
    node.querySelector('svg').innerHTML = `<polygon points="${visible.map(p => p.join(',')).join(' ')}" stroke="${valid ? '#005ad4' : '#ac3415'}" fill="rgba(40,150,255,.25)" stroke-width="3" vector-effect="non-scaling-stroke"/>`
      + visible.map(([x,y]) => `<circle cx="${x}" cy="${y}" r="0.85" fill="#fff" stroke="#04396d" stroke-width=".35"/>`).join('');
    node.querySelector('output').textContent = disabled ? 'Available through the structure list only' :
      `${points.length} / 200 points · ${valid ? 'Outline ready' : points.length < 3 ? 'At least 3 points required' : 'Check for crossing or repeated points'}`;
  }
  function add(x,y) {
    if (unmapped.checked || points.length >= 200) return;
    if (![x,y].every(n => Number.isFinite(n) && n >= 0 && n <= 100)) {
      status.textContent = 'Enter X and Y between 0 and 100.';
      return;
    }
    points.push([x,y].map(n => Number(n.toFixed(4))));
    status.textContent = '';
    draw();
  }
  trace.onclick = event => {
    const rect = trace.getBoundingClientRect();
    add((event.clientX - rect.left) * 100 / rect.width, (event.clientY - rect.top) * 100 / rect.height);
  };
  const coords = [...node.querySelectorAll('input[type=number]')];
  node.querySelector('[data-point]').onclick = () => {
    add(...coords.map(input => input.valueAsNumber));
    coords[0].focus();
  };
  node.querySelector('[data-undo]').onclick = () => { points.pop(); draw(); };
  const reset = () => { points.length = 0; draw(); };
  node.querySelector('[data-clear]').onclick = reset;
  unmapped.onchange = draw;
  draw();
  return {
    layer, node, reset,
    name: node.querySelector('[data-field=name]'),
    read: () => ({ ...values(node), layer, points: unmapped.checked ? [] : points, reason: unmapped.checked ? reason.value.trim() : '' }),
  };
}

export function openSpeciesEditor(button) {
  const dialog = document.createElement('dialog');
  dialog.className = 'species-editor';
  dialog.setAttribute('aria-labelledby', 'sp-title');
  dialog.innerHTML = markup();
  const q = selector => dialog.querySelector(selector);
  const form = q('form');
  const status = q('[role=status]');
  const next = q('[type=submit]');
  const pages = [...dialog.querySelectorAll('main > section')];
  const current = q('[data-current]');
  const images = new Map();
  const parts = [];
  let stage = 0;
  let dirty = false;
  let pending = 0;
  let saving = false;

  function showPage(index) {
    stage = index;
    pages.forEach((page,i) => { page.hidden = i !== index; });
    dialog.querySelectorAll('header li').forEach((li,i) => {
      if (i === index) li.setAttribute('aria-current','step');
      else li.removeAttribute('aria-current');
    });
    next.textContent = index === 4 ? 'Save species draft' : 'Next · ' + stages[index+1];
    q('[data-back]').disabled = !index;
    q('main').scrollTop = 0;
    status.textContent = '';
    const title = pages[index].querySelector('h3');
    title.tabIndex = -1;
    title.focus();
  }

  function selectPart(index) {
    current.replaceChildren(...parts.map(({name, layer}, i) => new Option(`${i+1}. ${name.value || layers[layer]}`, i)));
    current.value = String(index);
    parts.forEach(({node, layer}, i) => {
      node.hidden = i !== index;
      node.querySelector('[data-remove-part]').disabled = parts.length === 1;
      const image = node.querySelector('img');
      if (i === index && images.has(layer)) image.src = images.get(layer).url;
      else image.removeAttribute('src');
    });
    q('[data-external]').disabled = q('[data-internal]').disabled = parts.length >= 150;
  }
  function addPart(layer) {
    const part = partEditor(layer, status);
    parts.push(part);
    q('[data-parts]').append(part.node);
    part.name.oninput = () => { current.selectedOptions[0].textContent = `${current.selectedIndex+1}. ${part.name.value || layers[layer]}`; };
    part.node.querySelector('[data-remove-part]').onclick = () => {
      if (!confirm('Remove this structure, outline and guided task?')) return;
      const i = parts.indexOf(part);
      parts.splice(i,1);
      part.node.remove();
      selectPart(Math.min(i, parts.length-1));
    };
    selectPart(parts.length-1);
    part.name.focus();
  }
  current.onchange = () => selectPart(current.selectedIndex);
  for (const layer of ['external','internal']) q('[data-'+layer+']').onclick = () => addPart(layer);
  for (const layer of Object.keys(layers)) {
    const card = q('[data-image='+layer+']');
    const input = card.querySelector('input[type=file]');
    const image = card.querySelector('img');
    input.onchange = async () => {
      const file = input.files[0];
      if (images.has(layer)) {
        URL.revokeObjectURL(images.get(layer).url);
        images.delete(layer);
        card.querySelectorAll('[data-field]').forEach(field => { field.value = ''; });
        parts.filter(part => part.layer === layer).forEach(part => part.reset());
        image.hidden = true;
        image.removeAttribute('src');
      }
      if (!file) return;
      pending++;
      input.disabled = true;
      next.disabled = true;
      status.textContent = 'Preparing image…';
      try {
        const blob = await prepareImage(file);
        if (!dialog.open) return;
        const url = URL.createObjectURL(blob);
        images.set(layer, {blob,url});
        image.src = url;
        image.hidden = false;
        status.textContent = '';
      } catch (error) {
        input.value = '';
        status.textContent = error.message;
      } finally {
        pending--;
        input.disabled = false;
        next.disabled = pending > 0;
      }
    };
  }

  const references = q('[data-references]');
  const updateReferences = () => {
    q('[data-add-reference]').disabled = references.childElementCount >= 8;
    references.querySelectorAll('button').forEach(b => b.disabled = references.childElementCount <= 1);
  };
  q('[data-add-reference]').onclick = () => {
    references.insertAdjacentHTML('beforeend',referenceRow());
    references.lastElementChild.querySelector('input').focus();
    updateReferences();
  };
  references.onclick = event => {
    if (event.target.closest('[data-remove-reference]')) event.target.closest('[data-reference]').remove();
    updateReferences();
  };
  updateReferences();
  const questions = q('[data-questions]');
  bindQuestions(form, questions, q('[data-preview-area]'), status);
  function collect() {
    return {
      ...values(q('[data-identity]')),
      references: [...references.children].map(values),
      credits: Object.fromEntries(Object.keys(layers).map(layer => [layer,values(q('[data-image='+layer+']'))])),
      structures: parts.map(part => part.read()), questions: readQuestions(questions),
    };
  }
  function review(draft) {
    q('[data-review]').innerHTML = `<h4>${e(draft.title)}</h4><p>${e(draft.commonName)} · <em>${e(draft.scientificName)}</em> · ${e(draft.duration)} min</p>
      <p>${e(draft.objective)}</p><p><strong>Safety</strong> · ${e(draft.safety)}</p>
      <div class="sp-images">${Object.entries(layers).map(([layer,label]) => `<figure><img src="${images.get(layer).url}" alt="${label}"><figcaption>${label}</figcaption></figure>`).join('')}</div>
      <h4>Guided tasks</h4><ol>${draft.structures.map(part => `<li><strong>${e(part.name)}</strong> · ${part.layer} · ${part.points.length ? 'Outlined' : 'Reference only'}<br>${e(part.task)}</li>`).join('')}</ol>
      <h4>Knowledge check and answer key</h4><ol>${draft.questions.map(item => `<li>${e(item.question)} <strong>${e(item.answer)}</strong></li>`).join('')}</ol>`;
  }
  function validatePage() {
    const invalid = [...pages[stage].querySelectorAll('input,textarea,select')].find(input =>
      !input.checkValidity() || (input.required && !input.value.trim()));
    if (invalid) {
      const i = parts.findIndex(part => part.node.contains(invalid));
      if (i >= 0) selectPart(i);
      invalid.focus();
      invalid.reportValidity();
      throw new Error('Complete the highlighted field to continue.');
    }
    if (stage === 1 && images.size !== 3) throw new Error('Prepare all three images.');
    if (stage === 2) {
      const names = new Set();
      parts.forEach((part,i) => {
        const {name, layer, points, reason} = part.read();
        const key = layer + '/' + name.toLowerCase();
        const duplicate = names.has(key);
        if (duplicate || (points.length ? !validPolygon(points) : reason.length < 10)) {
          selectPart(i);
          part.name.focus();
          throw new Error(duplicate ? 'Use a distinct name on this layer.' : 'Trace a valid outline or explain the unavailable boundary in at least 10 characters.');
        }
        names.add(key);
      });
      if (!parts.some(part => part.read().points.length)) throw new Error('Outline at least one visible structure.');
    }
    if (stage === 3) review(collect());
  }

  q('[data-back]').onclick = () => showPage(stage-1);
  form.oninput = () => { dirty = true; };
  form.onsubmit = async event => {
    event.preventDefault();
    if (pending || saving || signOutPending()) return;
    try {
      validatePage();
      if (stage < 4) {
        if (stage === 1) {
          if (!parts.length) addPart('external');
          else selectPart(current.selectedIndex);
        }
        showPage(stage+1);
        return;
      }
      const body = new FormData();
      body.set('draft', JSON.stringify(collect()));
      images.forEach(({blob},layer) => body.set(layer,blob,layer + (blob.type === 'image/png' ? '.png' : '.webp')));
      saving = form.inert = true;
      status.textContent = 'Saving private draft…';
      const {package: saved} = await request('/api/admin/species', {method:'POST',body});
      if (!dialog.open || signOutPending()) return;
      dirty = false;
      const url = new URL(window.AQUADISSECT_ROUTES.manager, location.href);
      url.searchParams.set('draft',saved.id);
      location.assign(url.href);
    } catch (error) {
      saving = form.inert = false;
      status.textContent = error.status === 413 ? 'Images exceed the server upload limit. Choose smaller files.' : error.message;
    }
  };
  const close = () => dialog.close();
  const lock = event => { if (event.key === pendingSignOutKey && event.newValue) close(); };
  const discard = () => { if (!saving && (!dirty || confirm('Discard this unsaved lesson?'))) close(); };
  q('[data-close]').onclick = discard;
  dialog.oncancel = event => { event.preventDefault(); discard(); };
  window.addEventListener('storage',lock);
  window.addEventListener('aquadissect-authorization-lost',close);
  dialog.onclose = () => {
    window.removeEventListener('storage',lock);
    window.removeEventListener('aquadissect-authorization-lost',close);
    images.forEach(image => URL.revokeObjectURL(image.url));
    dialog.remove();
    button.focus();
  };
  document.body.append(dialog);
  dialog.showModal();
  showPage(0);
}
