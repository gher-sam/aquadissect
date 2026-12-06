import { escapeHtml as e } from './format.js';
import { blankSection, renderModuleReader } from './teachingModuleReader.js';
import { signOutPending } from './sessionAccess.js';
import { materialNames, sectionIds } from './teachingModuleMaterials.js';

const btn = (action, label) =>
    `<button type="button" class="portal-secondary" data-action="${action}">${label}</button>`;
const lines = (val) =>
    val
        .split(/\r?\n/)
        .map((s) => s.trim())
        .filter(Boolean);
const textArea = (label, key, value, rows = 3, max = 20000) =>
    `<label>${e(label)}<textarea aria-label="${e(label)}" data-key="${key}" rows="${rows}" maxlength="${max}">${e(value ?? '')}</textarea></label>`;
const textInput = (label, key, value, max = 200) =>
    `<label>${e(label)}<input data-key="${key}" maxlength="${max}" value="${e(value ?? '')}"></label>`;

function renderTable(table, index) {
    const rows = table.rows || [];
    return `<fieldset data-table="${index}"><legend>Table ${index + 1}</legend><div class="tm-table-scroll"><table>
    ${rows
        .map(
            (
                row,
                r,
            ) => `<tr>${row.map((val, c) => `<td><input aria-label="Row ${r + 1}, column ${c + 1}" data-row="${r}" data-cell="${c}" value="${e(val)}"></td>`).join('')}
      <td>${btn('delete-row', 'Remove row').replace('data-action', `data-row-index="${r}" data-action`)}</td></tr>`,
        )
        .join('')}</table></div>
    <div class="tm-actions">${btn('add-row', 'Add row')}${btn('add-column', 'Add column')}${btn('delete-column', 'Remove last column')}${btn('delete-table', 'Remove table')}</div></fieldset>`;
}

function sectionView(s, i, total) {
    return `<fieldset class="tm-section" data-section="${i}"><legend>Section ${i + 1}</legend>
    ${textInput('Heading', 'heading', s.heading)}
    ${textArea('Teaching content', 'body', s.body, 6)}
    <div class="tm-actions"><label class="tm-check"><input type="checkbox" data-key="studentVisible" ${s.studentVisible !== false ? 'checked' : ''}> Include in student edition</label>
    ${btn('assist', 'Improve wording with AI')}${btn('assist-section', 'Improve whole section with AI')}</div>
    ${(s.tables || []).map(renderTable).join('')}
    ${(s.images || [])
        .map(
            (
                im,
                j,
            ) => `<fieldset data-image="${j}"><legend>Illustration ${j + 1}</legend><img class="tm-thumb" src="${e(im.data)}" alt="">
      ${textInput('Image caption', 'caption', im.caption, 500)}${textInput('Source or attribution', 'source', im.source, 500)}${btn('delete-image', 'Remove image')}</fieldset>`,
        )
        .join('')}
    <div class="tm-actions">${btn('add-table', 'Add table')}<label class="tm-image-upload">Add illustration<input type="file" data-upload-image accept="image/png,image/jpeg"></label></div>
    <div class="tm-actions"><button type="button" data-action="up" ${!i ? 'disabled' : ''}>Move up</button><button type="button" data-action="down" ${i === total - 1 ? 'disabled' : ''}>Move down</button>${btn('delete-section', 'Remove section')}</div></fieldset>`;
}

function scenarioView(sim) {
    if (!sim)
        return `<div class="tm-actions">${btn('create-scenario', 'Add scenario')}${btn('simulate', 'Draft simulation with AI')}</div>`;
    return `<fieldset data-simulation><legend>Branching scenario</legend>${textInput('Scenario title', 'title', sim.title)}
    ${sim.nodes
        .map(
            (
                n,
                i,
            ) => `<fieldset data-node="${i}"><legend>Decision ${i + 1}</legend>${textArea('Scenario prompt', 'prompt', n.prompt, 2, 3000)}
      ${n.choices
          .map(
              (
                  c,
                  j,
              ) => `<div class="tm-choice" data-branch="${j}">${textInput('Choice', 'label', c.label, 300)}${textArea('Feedback after this choice', 'feedback', c.feedback, 2, 2500)}
        <label>Next decision<select data-key="next"><option value="">End practice</option>${sim.nodes
            .slice(i + 1)
            .map(
                (target, k) =>
                    `<option value="${e(target.id)}" ${target.id === c.next ? 'selected' : ''}>Decision ${i + k + 2}</option>`,
            )
            .join('')}</select></label>${btn('delete-choice', 'Remove choice')}</div>`,
          )
          .join('')}
      <div class="tm-actions">${btn('add-choice', 'Add choice')}${btn('delete-node', 'Remove decision')}</div></fieldset>`,
        )
        .join('')}
      <div class="tm-actions">${btn('add-node', 'Add decision')}${btn('simulate', 'Draft simulation with AI')}${btn('remove-scenario', 'Remove scenario')}</div></fieldset>`;
}

export function mountModuleEditor(host, { content, record, imported, onSave, onCancel }) {
    const data = structuredClone(content);
    data.sections = sectionIds(data);
    const savedSections = record ? sectionIds(record.content) : [];
    const changedSources = new Set();
    let token = 0,
        changed = Boolean(imported),
        busy = false,
        importConfirmed = false;
    let closed = false;
    const touch = () => {
        token++;
        changed = true;
    };
    const beforeLeave = (ev) => {
        if (changed && !closed) {
            ev.preventDefault();
            ev.returnValue = '';
        }
    };
    window.addEventListener('beforeunload', beforeLeave);
    const tearDown = () => {
        closed = true;
        window.removeEventListener('beforeunload', beforeLeave);
    };
    const errors = () => host.querySelector('[data-tm-error]');
    const error = (msg) => {
        if (errors()) {
            errors().textContent = msg;
            errors().focus();
        }
    };
    function canShare(visual) {
        return visual?.sourceSectionIds?.length && visual.sourceSectionIds.every(id =>
            !changedSources.has(id) && savedSections.some(s => s.id === id && s.studentVisible !== false)
            && data.sections.some(s => s.id === id && s.studentVisible !== false));
    }
    function refreshVisibility() {
        for (const kind of ['mindMap','infographic']) {
            const control = host.querySelector('[data-share-material="' + kind + '"]');
            if (!canShare(data[kind])) {
                if (data[kind]) data[kind].studentVisible = false;
                if (control) { control.checked = false; control.disabled = true; }
            }
        }
    }
    function materialFields() {
        return '<section class="tm-block"><h3>Teaching materials</h3>'
            + (!record ? '<p>Save the module, then open Edit draft to generate material from that version.</p>' : '')
            + Object.entries(materialNames).map(([kind, label]) => {
                const item = data[kind];
                return '<fieldset data-material-kind="' + kind + '"><legend>' + label + '</legend>'
                    + (item ? '<p>' + e(item.title) + '</p>' : '')
                    + (kind === 'teacherReport' ? '<p class="tm-note">Teacher edition only.</p>' :
                        item ? '<label class="tm-check"><input type="checkbox" data-share-material="' + kind + '"'
                            + (item.studentVisible && canShare(item) ? ' checked' : '') + (canShare(item) ? '' : ' disabled')
                            + '> Include ' + label.toLowerCase() + ' in the student edition</label>'
                            + (!canShare(item) ? '<p class="tm-note">Use saved, learner-visible source sections to share this visual.</p>' : '') : '')
                    + '<div class="tm-actions"><button type="button" class="portal-secondary" data-action="material"'
                    + (!record ? ' disabled' : '') + '>' + (item ? 'Edit ' : 'Generate ') + label.toLowerCase() + '</button>'
                    + (item ? btn('remove-material','Remove ' + label.toLowerCase()) : '') + '</div></fieldset>';
            }).join('') + '</section>';
    }
    function paint() {
        refreshVisibility();
        host.innerHTML = `<form data-tm-editor class="tm-editor"><header class="tm-editor-header"><div><h2>${record ? 'Edit draft' : imported ? 'Review imported module' : 'New teaching module'}</h2>${record ? `<p>Version ${e(record.version)} · draft</p>` : ''}</div>
      <div class="tm-actions">${btn('preview', 'Student preview')}<button class="portal-primary" type="submit">Save draft</button>${btn('cancel', 'Back to modules')}</div></header>
      <div data-tm-error role="alert" tabindex="-1"></div>
      ${
          imported
              ? `<aside class="tm-import-notice"><strong>${e(String(imported.format || 'File').toUpperCase())} import preview</strong><p>Check the reading order, images and student visibility before saving.</p>
      ${(imported.warnings || []).length ? `<ul>${imported.warnings.map((w) => `<li>${e(typeof w === 'string' ? w : w.message || 'Review imported content.')}</li>`).join('')}</ul>` : ''}
      ${imported.manualTranscription ? '<p>Enter the text for scanned pages before including them in the student edition.</p>' : ''}
      <label class="tm-check"><input type="checkbox" data-import-confirm required ${importConfirmed ? 'checked' : ''}> I reviewed this import and may retain its original privately.</label></aside>`
              : ''
      }
      <div class="tm-block">${textInput('Module title', 'title', data.title)}${textArea('Learning objectives (one per line)', 'objectives', (data.objectives || []).join('\n'))}
      <div class="tm-actions">${btn('draft', 'Draft module with AI')}</div></div>
      <section class="tm-block"><h3>Module sections</h3>${data.sections.map((s, i) => sectionView(s, i, data.sections.length)).join('')}${btn('add-section', 'Add section')}</section>
      <section class="tm-block"><h3>Learning activities</h3>${textArea('Activities (one per line)', 'activities', (data.activities || []).join('\n'))}
      <h4>Ungraded simulation</h4>${scenarioView(data.simulation)}</section>
      <div class="tm-block">${textArea('References (one per line)', 'references', (data.references || []).join('\n'))}</div>
      ${materialFields()}
      <section class="tm-block"><h3>Teacher edition</h3>${textArea('Private teaching notes', 'teacherNotes', data.teacherNotes)}
      ${textArea('Teacher verdict for a fictional response', 'teacherVerdict', data.teacherVerdict)}${btn('verdict', 'Draft teacher verdict with AI')}
      ${data.aiAssisted?.length ? `<p class="tm-note">Accepted AI assistance: ${data.aiAssisted.map(e).join(', ')}</p>` : ''}</section>
      <div class="tm-actions"><button class="portal-primary" type="submit">Save draft</button>${btn('preview', 'Student preview')}</div></form>`;
    }
    function position(el, selector, key) {
        const parent = el.closest(selector);
        return parent ? Number(parent.dataset[key]) : -1;
    }
    host.oninput = (ev) => {
        const el = ev.target,
            key = el.dataset.key,
            i = position(el, '[data-section]', 'section'),
            t = position(el, '[data-table]', 'table'),
            j = position(el, '[data-image]', 'image');
        if (el.matches('[data-import-confirm]')) {
            importConfirmed = el.checked;
            return;
        }
        if (el.dataset.shareMaterial) {
            const visual = data[el.dataset.shareMaterial];
            if (visual) visual.studentVisible = Boolean(el.checked && canShare(visual));
            touch();
            return;
        }
        const n = position(el, '[data-node]', 'node'),
            b = position(el, '[data-branch]', 'branch');
        if (el.matches('[data-cell]'))
            data.sections[i].tables[t].rows[Number(el.dataset.row)][Number(el.dataset.cell)] = el.value;
        else if (!key) return;
        else if (j >= 0) data.sections[i].images[j][key] = el.value;
        else if (i >= 0) data.sections[i][key] = key === 'studentVisible' ? el.checked : el.value;
        else if (b >= 0) data.simulation.nodes[n].choices[b][key] = key === 'next' ? el.value || null : el.value;
        else if (n >= 0) data.simulation.nodes[n][key] = el.value;
        else if (el.closest('[data-simulation]')) data.simulation[key] = el.value;
        else data[key] = ['objectives', 'activities', 'references'].includes(key) ? lines(el.value) : el.value;
        if (i >= 0) {
            changedSources.add(data.sections[i].id);
            refreshVisibility();
        }
        touch();
    };
    host.onchange = async (ev) => {
        const el = ev.target;
        if (!el.matches('[data-upload-image]') || !el.files[0]) return;
        const section = data.sections[position(el, '[data-section]', 'section')],
            file = el.files[0];
        if (!['image/png', 'image/jpeg'].includes(file.type) || file.size > 2 * 1024 * 1024) {
            error('Choose a PNG or JPEG illustration up to 2 MiB.');
            return;
        }
        const reader = new FileReader();
        reader.onload = () => {
            if (closed || busy || !data.sections.includes(section) || signOutPending()) return;
            section.images.push({ data: reader.result, caption: '', source: '' });
            changedSources.add(section.id);
            touch();
            paint();
        };
        reader.onerror = () => error('The image could not be read. Choose it again.');
        reader.readAsDataURL(file);
    };
    function preview() {
        const dialog = document.createElement('dialog');
        dialog.className = 'tm-preview-dialog';
        dialog.setAttribute('aria-label', 'Student preview');
        dialog.innerHTML = '<button type="button" class="portal-secondary">Close preview</button><div></div>';
        document.body.append(dialog);
        renderModuleReader(dialog.lastElementChild, data, false);
        dialog.firstElementChild.onclick = () => dialog.close();
        dialog.onclose = () => dialog.remove();
        dialog.showModal();
    }
    async function ai(action, launcher, index, wholeSection = false) {
        const section = data.sections[index];
        const target = section && launcher.closest('[data-section]').querySelector('[data-key="body"]');
        const from = wholeSection ? 0 : target?.selectionStart || 0,
            to = wholeSection ? section.body.length : target?.selectionEnd || 0;
        if (action === 'assist' && to <= from) {
            error(
                wholeSection
                    ? 'Enter teaching content before requesting wording help.'
                    : 'Highlight the words to revise in Teaching content, or choose Improve whole section with AI.',
            );
            target?.focus();
            return;
        }
        const source = action === 'assist' ? section.body.slice(from, to) : '';
        const { openTeachingModuleAi } = await import('./teachingModuleAi.js');
        if (closed || signOutPending()) return;
        openTeachingModuleAi({
            action,
            objective: data.objectives.join('\n'),
            notes: '',
            sourceText: source,
            revision: token,
            getRevision: () => (closed ? -1 : token),
            launcher,
            onAccept: ({ value }) => {
                if (closed || busy || signOutPending()) return;
                if (action === 'assist')
                    section.body = section.body.slice(0, from) + value + section.body.slice(to);
                if (action === 'assist') changedSources.add(section.id);
                if (action === 'draft') {
                    if (value.title) data.title = value.title;
                    for (const key of ['objectives', 'activities'])
                        if (value[key]?.length) data[key].push(...value[key]);
                    if (value.sections?.length) {
                        if (
                            data.sections.length === 1 &&
                            !data.sections[0].heading &&
                            !data.sections[0].body &&
                            !data.sections[0].tables?.length &&
                            !data.sections[0].images?.length
                        )
                            data.sections = [];
                        data.sections.push(...value.sections.map((s) => ({ ...blankSection(), ...s })));
                    }
                }
                if (action === 'simulate') data.simulation = value;
                if (action === 'verdict') data.teacherVerdict = value;
                data.aiAssisted = [...new Set([...(data.aiAssisted || []), action])];
                touch();
                paint();
            },
        });
    }
    function nextNode() {
        let suffix = 1;
        while (data.simulation.nodes.some((node) => node.id === 'decision-' + suffix)) suffix++;
        return { id: 'decision-' + suffix, prompt: '', choices: [] };
    }
    host.onclick = async (ev) => {
        const button = ev.target.closest('[data-action]');
        if (!button || busy) return;
        const action = button.dataset.action,
            i = position(button, '[data-section]', 'section'),
            sec = data.sections[i],
            j = position(button, '[data-image]', 'image');
        const t = position(button, '[data-table]', 'table'),
            table = sec?.tables[t];
        const n = position(button, '[data-node]', 'node'),
            b = position(button, '[data-branch]', 'branch'),
            node = data.simulation?.nodes[n];
        if (action === 'material' || action === 'remove-material') {
            const kind = button.closest('[data-material-kind]').dataset.materialKind;
            if (action === 'remove-material') {
                if (window.confirm('Remove ' + materialNames[kind] + ' from this working draft?')) {
                    data[kind] = null;
                    data.aiAssisted = (data.aiAssisted || []).filter(action => action !== kind);
                    touch(); paint();
                }
                return;
            }
            const revision = token;
            const { openMaterialDialog } = await import('./teachingModuleMaterialDialog.js');
            if (closed || !record || !button.isConnected) return;
            openMaterialDialog({kind, saved: record.content, existing: data[kind], launcher: button,
                current: () => !closed && !busy && revision === token && button.isConnected,
                onAccept: (value, aiUsed) => {
                    data[kind] = value;
                    if (aiUsed) data.aiAssisted = [...new Set([...(data.aiAssisted || []), kind])];
                    if (aiUsed === false) data.aiAssisted = (data.aiAssisted || []).filter(action => action !== kind);
                    touch(); paint();
                    host.querySelector('[data-material-kind="' + kind + '"] [data-action="material"]')?.focus();
                },
            });
            return;
        }
        if (['assist', 'assist-section', 'draft', 'simulate', 'verdict'].includes(action)) {
            try {
                await ai(action === 'assist-section' ? 'assist' : action, button, i, action === 'assist-section');
            } catch (err) {
                error(err.message);
            }
            return;
        }
        if (action === 'preview') {
            preview();
            return;
        }
        if (action === 'cancel') {
            if (!changed || window.confirm('Discard unsaved module changes?')) {
                tearDown();
                onCancel();
            }
            return;
        }
        switch (action) {
            case 'add-section':
                data.sections.push(blankSection());
                break;
            case 'delete-section':
                if (!window.confirm('Remove this section from the draft?')) return;
                data.sections.splice(i, 1);
                break;
            case 'up':
                if (i > 0) [data.sections[i - 1], data.sections[i]] = [sec, data.sections[i - 1]];
                break;
            case 'down':
                if (i < data.sections.length - 1)
                    [data.sections[i + 1], data.sections[i]] = [sec, data.sections[i + 1]];
                break;
            case 'add-table':
                sec.tables.push({
                    rows: [
                        ['', ''],
                        ['', ''],
                    ],
                });
                break;
            case 'delete-table':
                sec.tables.splice(t, 1);
                break;
            case 'add-row':
                table.rows.push(Array(table.rows[0]?.length || 1).fill(''));
                break;
            case 'delete-row':
                if (table.rows.length > 1) table.rows.splice(Number(button.dataset.rowIndex), 1);
                else sec.tables.splice(t, 1);
                break;
            case 'add-column':
                for (const row of table.rows) row.push('');
                break;
            case 'delete-column':
                if (table.rows[0].length > 1) for (const row of table.rows) row.pop();
                break;
            case 'delete-image':
                sec.images.splice(j, 1);
                break;
            case 'create-scenario':
                data.simulation = { title: '', nodes: [] };
                data.simulation.nodes.push(nextNode());
                break;
            case 'remove-scenario':
                if (!window.confirm('Remove the scenario from this draft?')) return;
                data.simulation = null;
                break;
            case 'add-node': {
                const added = nextNode();
                const last = data.simulation.nodes.at(-1);
                data.simulation.nodes.push(added);
                if (last) last.choices.push({ label: 'Continue', feedback: '', next: added.id });
                break;
            }
            case 'delete-node':
                data.simulation.nodes.splice(n, 1);
                for (const item of data.simulation.nodes)
                    for (const c of item.choices) if (c.next === node.id) c.next = null;
                if (!data.simulation.nodes.length) data.simulation = null;
                break;
            case 'add-choice':
                node.choices.push({ label: '', feedback: '', next: null });
                break;
            case 'delete-choice':
                node.choices.splice(b, 1);
                break;
            default:
                return;
        }
        if (sec && !['up','down'].includes(action)) changedSources.add(sec.id);
        touch();
        paint();
    };
    host.onsubmit = async (ev) => {
        ev.preventDefault();
        if (busy) return;
        if (!data.title.trim()) {
            error('Enter a module title.');
            host.querySelector('[data-key="title"]').focus();
            return;
        }
        busy = true;
        const form = host.querySelector('form');
        form.inert = true;
        try {
            await onSave(data, tearDown);
        } catch (err) {
            error(
                err.status === 409
                    ? 'A newer draft was saved. Your edits are still here. Open Teaching modules in a second tab to compare the latest version.'
                    : err.message,
            );
        } finally {
            busy = false;
            form.inert = false;
        }
    };
    paint();
    return tearDown;
}
