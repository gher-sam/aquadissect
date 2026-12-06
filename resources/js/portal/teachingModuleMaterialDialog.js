import { escapeHtml as e } from './format.js';
import { pendingSignOutKey, signOutPending } from './sessionAccess.js';
import { openTeachingModuleAi } from './teachingModuleAi.js';
import { applyMaterialSuggestion, canReparent, creditedFigures, generateMaterial, materialContent, materialNames, newMaterialId, orderedNodes, sectionIds } from './teachingModuleMaterials.js';

const names = {mindMap: 'branch', infographic: 'panel', teacherReport: 'report section'};

function textField(label, key, value, max, multiline = false) {
    const attrs = ' data-material-field="' + key + '" maxlength="' + max + '"';
    return '<label>' + label + (multiline ? '<textarea rows="3"' + attrs + '>' + e(value || '') + '</textarea>'
        : '<input' + attrs + ' value="' + e(value || '') + '">') + '</label>';
}

function button(action, label, disabled = false) {
    return '<button type="button" class="portal-secondary" data-material-action="' + action + '"' +
        (disabled ? ' disabled' : '') + '>' + label + '</button>';
}

function listOf(kind, draft) {
    if (kind === 'mindMap') return draft.nodes;
    return kind === 'infographic' ? draft.blocks : draft.sections;
}

function checkDraft(kind, draft) {
    if (!draft.title.trim()) throw new Error('Enter a title before accepting this draft.');
    const items = listOf(kind, draft);
    if (!items.length) throw new Error('Add at least one ' + names[kind] + '.');
    if (items.some(item => !(item.label ?? item.heading)?.trim()))
        throw new Error('Give each ' + names[kind] + ' a heading.');
    return draft;
}

function branchEditor(item, items) {
    const choices = items.filter(other => canReparent(items, item.id, other.id));
    return textField('Branch name', 'label', item.label, 100)
        + textField('Explanation', 'detail', item.detail, 300, true)
        + (item.parentId === null ? '' : '<label>Parent branch<select data-material-field="parentId">'
            + choices.map(n => '<option value="' + e(n.id) + '"' + (n.id === item.parentId ? ' selected' : '') + '>' + e(n.label) + '</option>').join('')
            + '</select></label>');
}

function editFields(kind, draft, sources) {
    const isMap = kind === 'mindMap', isInfo = kind === 'infographic';
    const items = listOf(kind, draft), figures = creditedFigures(sources);
    let html = textField('Title', 'title', draft.title, kind === 'teacherReport' ? 200 : 160);
    const display = isMap ? orderedNodes(items).map(v => v.node) : items;
    for (const item of display) {
        const index = items.indexOf(item), siblings = isMap ? items.filter(n => n.parentId === item.parentId) : items;
        const pos = siblings.indexOf(item);
        html += '<fieldset data-material-item="' + index + '"><legend>' + (isMap ? 'Branch' : isInfo ? 'Panel' : 'Report section')
            + ' ' + (display.indexOf(item) + 1) + '</legend>';
        if (isMap) html += branchEditor(item, items);
        else {
            html += textField('Heading', 'heading', item.heading, isInfo ? 100 : 120)
                + textField(isInfo ? 'Step or takeaway' : 'Teaching guidance', 'body', item.body, isInfo ? 500 : 8000, true);
            if (isInfo) html += textField('Panel caption', 'caption', item.caption, 250)
                + '<label>Credited figure<select data-material-field="figure"><option value="">No figure</option>' + figures.map((f, i) =>
                    '<option value="' + i + '"' + (item.figure?.sectionId === f.sectionId && item.figure?.index === f.index ? ' selected' : '') + '>'
                    + e(f.image.caption + ' — ' + f.image.source) + '</option>').join('') + '</select></label>';
        }
        html += '<div class="tm-actions">' + button('up','Move up', pos === 0) + button('down','Move down',pos === siblings.length - 1)
            + (isMap ? button('child','Add child branch',items.length >= 20 || orderedNodes(items).find(x => x.node === item).depth >= 5) : '')
            + button('remove','Remove ' + names[kind], isMap && item.parentId === null) + '</div></fieldset>';
    }
    if (!isMap) html += button('add', isInfo ? 'Add panel' : 'Add report section', items.length >= 12);
    return html;
}

/** Review a working copy. Only the final acceptance writes to the enclosing editor. */
export function openMaterialDialog({kind, saved, existing, launcher, current, onAccept}) {
    const sections = sectionIds(saved);
    const isReport = kind === 'teacherReport';
    const dialog = document.createElement('dialog');
    dialog.className = 'tm-preview-dialog tm-material-dialog';
    dialog.setAttribute('aria-label', materialNames[kind]);
    dialog.innerHTML = '<form class="tm-editor"><header><h2>' + materialNames[kind] + '</h2>'
        + button('close','Back to module') + '</header>'
        + (isReport ? '<p>Private teacher guide for the saved module.</p><h3>Source excerpts for optional AI</h3>' : '<h3>Saved source sections</h3>')
        + '<div data-source-list></div><div class="tm-actions">'
        + button('generate', 'Generate from saved module') + button('ai','Draft with AI')
        + '</div><p data-material-status role="status" aria-live="polite"></p><div data-material-edit></div>'
        + '<div data-material-preview></div><div class="tm-actions" data-accept-actions hidden>'
        + '<button type="submit" class="portal-primary">Accept into draft</button>' + button('undo','Discard proposal')
        + button('preview','Preview') + '</div></form>';
    const query = selector => dialog.querySelector(selector);
    const choices = existing?.sourceSectionIds || sections.filter(s => s.studentVisible !== false).map(s => s.id);
    query('[data-source-list]').innerHTML = sections.map((s, i) =>
        '<label class="tm-check"><input type="checkbox" data-source-index="' + i + '"'
        + (!isReport && choices.includes(s.id) ? ' checked' : '') + '> ' + e(s.heading)
        + (s.studentVisible === false ? ' (teacher only)' : '') + '</label>').join('');
    const selected = () => Array.from(dialog.querySelectorAll('[data-source-index]:checked'), el => sections[Number(el.dataset.sourceIndex)]);
    let draft = existing ? structuredClone(existing) : null;
    let prior = null, pending = false, aiUsed = null, previousAi = null;
    const status = msg => { query('[data-material-status]').textContent = msg; };
    const sources = () => sections.filter(s => draft?.sourceSectionIds?.includes(s.id));
    function paint(focusSelector) {
        query('[data-material-edit]').innerHTML = draft ? editFields(kind, draft, sources()) : '';
        query('[data-material-preview]').replaceChildren();
        query('[data-accept-actions]').hidden = !draft;
        query('[data-material-action="undo"]').hidden = !pending;
        if (focusSelector) query(focusSelector)?.focus();
    }
    function stage(value, ai) {
        if (!pending) { prior = structuredClone(draft); previousAi = aiUsed; }
        draft = value;
        pending = true;
        aiUsed = ai;
        paint('[data-material-field="title"]');
        status('Review this proposal. Accept it to replace the material in your working draft.');
    }
    const close = () => { if (dialog.open) dialog.close(); };
    const active = () => dialog.open && !signOutPending() && current();
    const lock = evt => { if (evt.key === pendingSignOutKey && evt.newValue) close(); };
    window.addEventListener('aquadissect-authorization-lost', close);
    window.addEventListener('storage',lock);
    dialog.onclose = () => {
        window.removeEventListener('aquadissect-authorization-lost',close);
        window.removeEventListener('storage',lock);
        dialog.remove();
        if (launcher.isConnected) launcher.focus();
    };
    function applyInput(el) {
        const key = el.dataset.materialField;
        if (!key || !draft) return;
        const group = el.closest('[data-material-item]');
        if (!group) { draft[key] = el.value; return; }
        const item = listOf(kind,draft)[Number(group.dataset.materialItem)];
        if (key === 'figure') {
            const chosen = el.value === '' ? null : creditedFigures(sources())[Number(el.value)];
            item.figure = chosen ? {sectionId: chosen.sectionId, index: chosen.index} : null;
        } else if (key === 'parentId') {
            if (canReparent(draft.nodes,item.id,el.value)) { item.parentId = el.value; paint(); }
        } else item[key] = el.value;
        query('[data-material-preview]').replaceChildren();
    }
    dialog.oninput = ev => applyInput(ev.target);
    dialog.onclick = ev => {
        const btn = ev.target.closest('[data-material-action]');
        if (!btn) return;
        const command = btn.dataset.materialAction;
        if (command === 'close') return close();
        if (!active()) { status('The module changed. Reopen the editor for the latest version.'); return; }
        try {
            if (command === 'generate' || command === 'ai') {
                const inputs = selected(), ids = inputs.map(s => s.id);
                const local = generateMaterial(kind,saved,ids);
                if (!isReport) local.generationId = newMaterialId('visual');
                if (command === 'generate') {
                    stage(local,false);
                    const limit = kind === 'mindMap' ? 19 : 12;
                    if (!isReport && inputs.length > limit)
                        status('The proposal covers the first ' + limit + ' selected sections. Change the selection to cover other sections.');
                    return;
                }
                const excerpt = inputs.map(s => s.heading + '\n' + (s.body || '').slice(0,280)).join('\n\n').slice(0,12000);
                openTeachingModuleAi({action:kind, objective:'', sourceText:excerpt, launcher:btn, revision:true, getRevision:active,
                    reviewSuggestion:(container, value) => {
                        const p = document.createElement('div');
                        const prepared = applyMaterialSuggestion(kind,local,value);
                        if (isReport) {
                            const note = document.createElement('p');
                            note.textContent = 'The preview combines the proposed wording with guide topics from your saved module.';
                            container.append(note);
                        }
                        p.innerHTML = materialContent(kind,prepared,inputs);
                        container.append(p);
                        return () => prepared;
                    },
                    onAccept:({value}) => {
                        if (!active()) throw new Error('This draft is no longer open.');
                        stage(value,true);
                    },
                });
                return;
            }
            if (command === 'undo') {
                draft = prior; aiUsed = previousAi; prior = null; pending = false; paint(); status('The proposal was discarded.'); return;
            }
            if (command === 'preview') {
                query('[data-material-preview]').innerHTML = materialContent(kind,checkDraft(kind,draft),sources());
                query('[data-material-preview]').scrollIntoView({block:'nearest'}); return;
            }
            const items = listOf(kind,draft);
            const index = Number(btn.closest('[data-material-item]')?.dataset.materialItem);
            const item = items[index];
            if (command === 'add' && items.length < 12)
                items.push(kind === 'infographic' ? {heading:'',body:'',caption:'',figure:null} : {heading:'',body:''});
            else if (command === 'child' && items.length < 20)
                items.push({id:newMaterialId('branch'),parentId:item.id,label:'',detail:''});
            else if (command === 'remove') {
                if (kind === 'mindMap') {
                    if (item.parentId === null) return;
                    for (const child of items) if (child.parentId === item.id) child.parentId = item.parentId;
                }
                items.splice(index,1);
            } else if (command === 'up' || command === 'down') {
                const siblings = kind === 'mindMap' ? items.filter(n => n.parentId === item.parentId) : items;
                const swap = siblings[siblings.indexOf(item) + (command === 'up' ? -1 : 1)];
                if (!swap) return;
                const other = items.indexOf(swap); [items[index],items[other]] = [items[other],item];
            }
            paint();
            const fieldsets = [...dialog.querySelectorAll('[data-material-item]')];
            const it = command === 'add' || command === 'child' ? items.at(-1) : item;
            (fieldsets.find(el => items[Number(el.dataset.materialItem)] === it) || fieldsets.at(-1))?.querySelector('input')?.focus();
        } catch (err) { status(err.message); }
    };
    dialog.onsubmit = ev => {
        ev.preventDefault();
        try {
            if (!active()) throw new Error('The module changed. Reopen this material from the latest version.');
            checkDraft(kind,draft);
            if (kind === 'mindMap') draft.nodes = orderedNodes(draft.nodes).map(x => x.node);
            onAccept(draft, aiUsed);
            close();
        } catch (err) { status(err.message); }
    };
    document.body.append(dialog); paint(); dialog.showModal();
    dialog.querySelector('button').focus();
    return dialog;
}
