import { escapeHtml as e } from './format.js';
import { isVisibleVisual, materialContent, materialNames, newMaterialId, sectionIds } from './teachingModuleMaterials.js';

export function blankSection() {
    return { id: newMaterialId('section'), heading: '', body: '', studentVisible: true, images: [], tables: [] };
}

export function blankModule() {
    return {
        title: '',
        objectives: [],
        sections: [blankSection()],
        activities: [],
        references: [],
        teacherNotes: '',
        teacherVerdict: '',
        simulation: null,
        aiAssisted: [],
        mindMap: null,
        infographic: null,
        teacherReport: null,
    };
}

const paragraphs = (text) =>
    String(text || '')
        .split(/\n{2,}/)
        .filter(Boolean)
        .map((part) => `<p class="tm-prose">${e(part)}</p>`)
        .join('');
const list = (title, items) =>
    items?.length
        ? `<section><h3>${e(title)}</h3><ul>${items.map((item) => `<li>${e(item)}</li>`).join('')}</ul></section>`
        : '';

function figure(image) {
    if (!/^data:image\/(?:png|jpeg);base64,[A-Za-z0-9+/=\s]+$/.test(image.data || '')) return '';
    return `<figure><img src="${e(image.data)}" alt="${e(image.caption || 'Module illustration')}"><figcaption>${e(image.caption || '')}${image.source ? `<small>Source: ${e(image.source)}</small>` : ''}</figcaption></figure>`;
}

export function renderModuleReader(root, content, teacher = false, downloads = null) {
    const sections = sectionIds(content).filter((s) => teacher || s.studentVisible !== false);
    const materials = Object.entries(materialNames).map(([kind, label]) => {
        const item = content[kind];
        if (!item && kind === 'teacherReport' && teacher && downloads?.teacherEdition) {
            return '<section><h3>' + label + '</h3><p>Download a private guide prepared from this saved version.</p>'
                + '<div class="tm-actions">' + ['docx','pdf'].map(format => '<button type="button" class="portal-secondary" data-material-download="teacherReport" data-format="' + format
                    + '">Download teacher’s detailed report ' + format.toUpperCase() + '</button>').join('') + '</div></section>';
        }
        if (!item || (!teacher && (kind === 'teacherReport' || !isVisibleVisual(item, sections)))) return '';
        const permitted = downloads && (kind === 'teacherReport' ? downloads.teacherEdition : downloads.teacherEdition || isVisibleVisual(item, sections));
        const formats = kind === 'teacherReport' ? ['docx','pdf'] : ['png','pdf'];
        return materialContent(kind, item, sections) + (permitted ? '<div class="tm-actions">' + formats.map(format =>
            '<button type="button" class="portal-secondary" data-material-download="' + kind + '" data-format="' + format + '">Download '
                + label.toLowerCase() + ' ' + format.toUpperCase() + '</button>').join('') + '</div>' : '');
    }).join('');
    root.innerHTML = `<article class="tm-paper"><h2>${e(content.title || 'Untitled module')}</h2>
    ${list('Learning objectives', content.objectives)}
    ${sections
        .map(
            (
                s,
            ) => `<section>${teacher && !s.studentVisible ? '<small>Teacher only</small>' : ''}<h3>${e(s.heading)}</h3>${paragraphs(s.body)}
      ${(s.tables || []).map((t) => `<div class="tm-table-scroll"><table>${(t.rows || []).map((r, i) => `<tr>${r.map((v) => (i ? `<td>${e(v)}</td>` : `<th scope="col">${e(v)}</th>`)).join('')}</tr>`).join('')}</table></div>`).join('')}
      ${(s.images || []).map(figure).join('')}</section>`,
        )
        .join('')}
    ${list('Activities', content.activities)}
    ${content.simulation?.nodes?.length ? '<section class="tm-practice" data-tm-practice></section>' : ''}
    ${list('References', content.references)}
    ${materials}
    ${teacher && content.teacherNotes ? `<section><h3>Private teaching notes</h3>${paragraphs(content.teacherNotes)}</section>` : ''}
    ${teacher && content.teacherVerdict ? `<section><h3>Teacher verdict for a fictional response</h3>${paragraphs(content.teacherVerdict)}</section>` : ''}</article>`;
    const area = root.querySelector('[data-tm-practice]');
    if (!area) return;
    const scenario = content.simulation;
    const nodes = new Map(scenario.nodes.map((n) => [n.id, n]));
    function play(node, feedback, focus) {
        area.innerHTML = `<h3 tabindex="-1">${e(scenario.title || 'Practice scenario')}</h3>
      ${feedback ? `<p class="tm-feedback" role="status">${e(feedback)}</p>` : ''}
      ${node ? paragraphs(node.prompt) : '<p>Practice complete.</p>'}
      <div class="tm-actions">${(node?.choices || []).map((c, i) => `<button class="portal-secondary" type="button" data-choice="${i}">${e(c.label)}</button>`).join('')}
      ${!node?.choices?.length ? '<button type="button" class="portal-secondary" data-replay>Replay practice</button>' : ''}</div>`;
        if (focus) area.querySelector('h3').focus();
        area.onclick = (event) => {
            if (event.target.closest('[data-replay]')) {
                play(scenario.nodes[0], '', true);
                return;
            }
            const button = event.target.closest('[data-choice]');
            if (!button) return;
            const choice = node.choices[Number(button.dataset.choice)];
            play(choice.next ? nodes.get(choice.next) : null, choice.feedback, true);
        };
    }
    play(scenario.nodes[0], '', false);
}
