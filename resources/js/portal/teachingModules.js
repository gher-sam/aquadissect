import '../../css/teaching-modules.css';
import { appUrl, request, workspaceHeaders } from './api.js';
import { escapeHtml as e } from './format.js';
import { pendingSignOutKey, signOutPending } from './sessionAccess.js';
import { blankModule, renderModuleReader } from './teachingModuleReader.js';
import { mountModuleEditor } from './teachingModuleEditor.js';

const base = '/api/teaching-modules';
const names = {
    draft: 'Draft',
    review: 'Awaiting review',
    changes_requested: 'Changes requested',
    approved: 'Approved',
    published: 'Published',
};
const authorRoles = ['instructor', 'admin'];
const command = (key, label, primary = false) =>
    `<button type="button" class="${primary ? 'portal-primary' : 'portal-secondary'}" data-command="${key}">${label}</button>`;

export function mountTeachingModules(host, role) {
    if (host.dataset.mounted || signOutPending()) return;
    host.dataset.mounted = '1';
    let inventory,
        record,
        disposeEditor,
        generation = 0;
    let locked = false;
    function reset() {
        disposeEditor?.();
        disposeEditor = null;
        host.onclick = null;
        host.oninput = null;
        host.onchange = null;
        host.onsubmit = null;
    }
    function stop() {
        locked = true;
        generation++;
        reset();
        record = null;
        inventory = null;
        host.replaceChildren();
        document.querySelectorAll('.tm-preview-dialog[open]').forEach((d) => d.close());
    }
    window.addEventListener('aquadissect-authorization-lost', stop);
    window.addEventListener('storage', (event) => {
        if (event.key === pendingSignOutKey && event.newValue) stop();
    });
    document.addEventListener(
        'click',
        (event) => {
            if (event.target.closest('[data-portal-signout]')) stop();
        },
        true,
    );
    window.addEventListener('pagehide', stop, { once: true });
    window.addEventListener('pageshow', (ev) => {
        if (ev.persisted) location.reload();
    });
    const current = (tag) => !locked && !signOutPending() && tag === generation && host.isConnected;
    function note(msg, isError = false) {
        const box = host.querySelector('[data-tm-note]');
        if (box) {
            box.setAttribute('role', isError ? 'alert' : 'status');
            box.textContent = msg;
        }
    }
    function head(title, html = '') {
        return `<div class="tm-bar"><h2>${e(title)}</h2><div class="tm-actions">${html}</div></div><p class="tm-message" data-tm-note role="status"></p>`;
    }
    async function safe(button, fn) {
        const tag = generation;
        button.disabled = true;
        try {
            await fn();
        } catch (err) {
            if (current(tag)) note(err.message || 'The operation could not be completed.', true);
        } finally {
            if (button.isConnected) button.disabled = false;
        }
    }
    async function list(message = '') {
        const tag = ++generation;
        reset();
        record = null;
        host.innerHTML = head('Module library') + '<p>Loading modules…</p>';
        try {
            inventory = await request(base);
        } catch (err) {
            if (current(tag)) {
                host.innerHTML = head('Module library', command('retry', 'Retry'));
                note(err.message, true);
                host.onclick = () => list();
            }
            return;
        }
        if (!current(tag)) return;
        const canWrite = authorRoles.includes(role);
        host.innerHTML =
            head(
                role === 'student' ? 'Assigned modules' : 'Module library',
                canWrite ? command('new', 'Write a module', true) + command('upload', 'Upload a module') : '',
            ) +
            (canWrite
                ? `<form data-tm-import class="tm-block" hidden><h3>Upload a prepared module</h3><label>Word, PDF or PowerPoint file<input name="file" type="file" accept=".docx,.pdf,.pptx" required></label>
      <p class="tm-note">Review the extracted content before saving. The accepted original stays private to its author and administrators.</p><button class="portal-primary" type="submit">Preview import</button></form>`
                : '') +
            (inventory.modules.length
                ? `<div class="tm-table-scroll"><table class="tm-library"><thead><tr><th scope="col">Module</th><th scope="col">Version</th><th scope="col">Status</th><th scope="col"><span class="sr-only">Actions</span></th></tr></thead><tbody>
      ${inventory.modules.map((m) => `<tr><th scope="row">${e(m.title)}</th><td><span class="tm-mobile-label" aria-hidden="true">Version </span>${e(m.version)}</td><td><span class="tm-mobile-label" aria-hidden="true">Status </span>${e(names[m.status] || m.status)}</td><td><button type="button" class="portal-secondary" data-open="${Number(m.id)}">Open<span class="sr-only"> ${e(m.title)} version ${e(m.version)}</span></button></td></tr>`).join('')}</tbody></table></div>`
                : `<p class="tm-empty">${role === 'student' ? 'Your assigned modules will appear here.' : canWrite ? 'Write a module or upload an existing file to start a draft.' : 'Modules submitted for review will appear here.'}</p>`);
        note(message);
        host.onclick = (ev) => {
            const b = ev.target.closest('button');
            if (!b) return;
            if (b.dataset.open) void safe(b, () => open(Number(b.dataset.open)));
            if (b.dataset.command === 'new') edit(blankModule(), null, null);
            if (b.dataset.command === 'upload') {
                const f = host.querySelector('[data-tm-import]');
                f.hidden = !f.hidden;
                if (!f.hidden) f.elements.file.focus();
            }
        };
        host.onsubmit = (ev) => {
            ev.preventDefault();
            const f = ev.target;
            if (!f.matches('[data-tm-import]')) return;
            void safe(f.querySelector('[type=submit]'), async () => {
                note('Reading the file…');
                const result = await request(base + '/import', { method: 'POST', body: new FormData(f) });
                if (current(tag)) edit(result.content, null, result);
            });
        };
    }
    async function open(id, message = '') {
        const tag = ++generation;
        reset();
        host.innerHTML = head('Module') + '<p>Opening module…</p>';
        try {
            const data = await request(`${base}/${id}`);
            if (!current(tag)) return;
            record = data.module;
            inventory.modules = [record, ...inventory.modules.filter((version) => version.id !== record.id)];
        } catch (err) {
            if (current(tag)) await list(err.message);
            return;
        }
        detail(message);
    }
    function edit(content, existing, imported) {
        generation++;
        reset();
        disposeEditor = mountModuleEditor(host, {
            content,
            record: existing,
            imported,
            onCancel: () => (existing ? open(existing.id) : list()),
            onSave: async (value, saved) => {
                const tag = generation;
                const body = { content: value };
                if (existing) body.revision = existing.revision;
                if (imported) {
                    body.importToken = imported.importToken;
                    body.confirmImport = true;
                }
                const r = await request(existing ? `${base}/${existing.id}` : base, {
                    method: existing ? 'PUT' : 'POST',
                    body,
                });
                if (!current(tag)) return;
                saved();
                await open(r.module.id, 'Draft saved.');
            },
        });
    }
    function detail(message) {
        reset();
        const m = record;
        const teacher = m.canExportTeacher === true;
        const canOriginal = m.canDownloadOriginal ?? (m.hasOriginal && teacher);
        const canSubmit = m.canSubmit ?? (m.canEdit && m.status === 'draft');
        const history =
            role === 'student'
                ? []
                : inventory.modules
                      .filter((item) => item.moduleId === m.moduleId && item.id !== m.id)
                      .sort((a, b) => b.version - a.version);
        let actions = command('list', 'Module library');
        if (m.canEdit) actions += command('edit', 'Edit draft', true);
        if (canSubmit) actions += command('submit', 'Send for review');
        if (m.canRevise) actions += command('revise', 'Create new revision');
        if (m.canPublish) actions += command('publish', 'Publish version', true);
        host.innerHTML =
            head(`Version ${m.version} · ${names[m.status] || m.status}`, actions) +
            `<section class="tm-downloads"><h3>Download module</h3><div class="tm-actions"><label>Edition<select data-edition><option value="student">Student edition</option>${teacher ? '<option value="teacher">Teacher edition</option>' : ''}</select></label>
      ${['docx', 'pdf', 'pptx'].map((f) => `<button type="button" class="portal-secondary" data-format="${f}">Download ${f.toUpperCase()}</button>`).join('')}
      ${canOriginal ? `<a href="${e(appUrl(`${base}/${m.id}/original`))}">Original upload</a>` : ''}</div></section>
      ${history.length ? `<details class="tm-block"><summary>Other versions</summary><div class="tm-actions">${history.map((item) => `<button type="button" class="portal-secondary" data-history="${Number(item.id)}">Version ${Number(item.version)} · ${e(names[item.status] || item.status)}</button>`).join('')}</div></details>` : ''}
      ${m.canReview ? `<form data-review class="tm-block"><h3>Independent faculty review</h3><label>Decision<select name="decision"><option value="approved">Approve for publication</option><option value="changes_requested">Request changes</option></select></label><label>Review notes<textarea name="notes" required maxlength="3000"></textarea></label><label>Evidence reference (required for approval)<input name="evidenceReference" maxlength="500" required></label><button class="portal-primary">Record review</button></form>` : ''}
      ${m.canAssign ? `<form data-assign class="tm-block"><h3>Assign this version to sections</h3>${(inventory?.sections || []).map((c) => `<label class="tm-check"><input type="checkbox" name="classId" value="${Number(c.id)}" ${(m.assignments || []).some((a) => Number(a.classId ?? a.id ?? a) === Number(c.id)) ? 'checked' : ''}>${e(c.name)}</label>`).join('') || '<p>No active MB 304L sections are available to your account.</p>'}<button class="portal-primary">Save assignments</button></form>` : ''}
      ${m.reviewNotes ? `<p class="tm-feedback"><strong>Faculty review</strong> ${e(m.reviewNotes)}</p>` : ''}
      ${m.reviewEvidence ? `<p><strong>Evidence reference</strong> ${e(m.reviewEvidence)}</p>` : ''}
      ${m.canReview && !teacher ? '<label class="tm-check"><input type="checkbox" data-private-review> Include private teaching material in review</label>' : ''}
      <div data-tm-reader></div>`;
        const render = () =>
            renderModuleReader(
                host.querySelector('[data-tm-reader]'),
                m.content,
                (teacher && host.querySelector('[data-edition]').value === 'teacher') ||
                    host.querySelector('[data-private-review]')?.checked,
                {teacherEdition: teacher && host.querySelector('[data-edition]').value === 'teacher'},
            );
        render();
        note(message);
        host.onchange = (ev) => {
            if (ev.target.matches('[data-edition],[data-private-review]')) render();
            if (ev.target.name === 'decision')
                ev.target.form.elements.evidenceReference.required = ev.target.value === 'approved';
        };
        const change = async (action, body = {}) => {
            const tag = generation;
            const res = await request(`${base}/${m.id}/${action}`, {
                method: 'POST',
                body: { revision: m.revision, ...body },
            });
            if (current(tag))
                await open(
                    res.module?.id || m.id,
                    {
                        submit: 'Submitted for independent review.',
                        review: 'Faculty decision recorded.',
                        publish: 'Module published.',
                        assign: 'Section assignments saved.',
                        revise: 'New draft revision created.',
                    }[action],
                );
        };
        host.onsubmit = (ev) => {
            ev.preventDefault();
            const form = ev.target,
                fields = new FormData(form);
            if (form.matches('[data-review]'))
                void safe(form.querySelector('button'), () => change('review', Object.fromEntries(fields)));
            if (form.matches('[data-assign]'))
                void safe(form.querySelector('button'), () =>
                    change('assign', { classIds: fields.getAll('classId').map(Number) }),
                );
        };
        host.onclick = (ev) => {
            const b = ev.target.closest('button');
            if (!b) return;
            if (b.dataset.history) {
                void safe(b, () => open(Number(b.dataset.history)));
                return;
            }
            if (b.dataset.command === 'list') {
                void list();
                return;
            }
            if (b.dataset.command === 'edit') {
                edit(m.content, m, null);
                return;
            }
            if (['submit', 'publish', 'revise'].includes(b.dataset.command)) {
                void safe(b, () => change(b.dataset.command));
                return;
            }
            if (b.dataset.format) {
                const format = b.dataset.format,
                    edition = host.querySelector('[data-edition]').value;
                const material = b.dataset.materialDownload;
                const visual = {mindMap:'mind-map', infographic:'infographic'}[material];
                const endpoint = visual ? `visuals/${visual}/${format}?edition=${edition}`
                    : material === 'teacherReport' ? `teacher-report/${format}`
                    : `export/${format}?edition=${edition}`;
                const url = `${base}/${m.id}/${endpoint}`;
                void safe(b, async () => {
                    if (format === 'pptx') {
                        const tag = generation;
                        const [payload, writer] = await Promise.all([
                            request(url),
                            import('./teachingModulePptx.js'),
                        ]);
                        if (current(tag)) await writer.downloadTeachingModulePptx(payload);
                    } else {
                        const response = await fetch(appUrl(url), {
                            credentials: 'same-origin',
                            cache: 'no-store',
                            headers: {
                                Accept: 'application/octet-stream,application/json',
                                ...workspaceHeaders(),
                            },
                        });
                        if (
                            !response.ok ||
                            response.redirected ||
                            response.headers.get('content-type')?.includes('text/html')
                        )
                            throw new Error('Download unavailable. Reopen the module and check your access.');
                        const blob = await response.blob();
                        if (locked || signOutPending()) return;
                        const object = URL.createObjectURL(blob);
                        const a = document.createElement('a');
                        a.href = object;
                        a.download = `${
                            String(m.title)
                                .replace(/[^a-z0-9 -]+/gi, '')
                                .slice(0, 70) || 'Module'
                        }-v${m.version}-${material || edition}.${format}`;
                        document.body.append(a);
                        a.click();
                        a.remove();
                        setTimeout(() => URL.revokeObjectURL(object), 30000);
                    }
                });
            }
        };
    }
    void list();
}
