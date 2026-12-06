import { escapeHtml as e } from './format.js';

export const materialNames = {
    mindMap: 'Mind map',
    infographic: 'Infographic',
    teacherReport: 'Teacher’s Detailed Report',
};

export function newMaterialId(prefix) {
    return prefix + '-' + (globalThis.crypto?.randomUUID?.() || Math.random().toString(36).slice(2));
}

export function sectionIds(content) {
    return (content.sections || []).map((section, index) => ({
        ...section, id: section.id || 'section-' + (index + 1),
    }));
}

function short(value, length) {
    const text = String(value || '').trim();
    if (text.length <= length) return text;
    return text.slice(0, length - 1).replace(/[\uD800-\uDBFF]$/, '').trimEnd() + '…';
}

function firstLine(section) {
    return String(section.body || '').split(/\n+/).find(line => line.trim())?.trim()
        || section.tables?.[0]?.rows?.[0]?.filter(Boolean).join(' · ')
        || section.images?.find(image => image.caption)?.caption || '';
}

export function creditedFigures(sections) {
    return sections.flatMap(section => (section.images || []).flatMap((image, index) =>
        image.source?.trim() && image.caption?.trim() ? [{ sectionId: section.id, index, image }] : []
    ));
}

function reportFrom(content, sections) {
    const sequence = sections.map((s, i) => (i + 1) + '. ' + s.heading + (s.body ? '\n' + s.body : ''));
    const materials = sections.flatMap(s => [
        ...(s.images || []).map((im, i) => (im.caption || 'Figure ' + (i + 1)) + (im.source ? ' — ' + im.source : '') + ' (' + s.heading + ')'),
        ...(s.tables || []).map((t, i) => s.heading + ' — table ' + (i + 1) + ': ' + (t.rows?.[0] || []).join(' / ')),
    ]);
    const scenario = content.simulation;
    const positions = new Map((scenario?.nodes || []).map((node, i) => [node.id, i + 1]));
    const branches = (scenario?.nodes || []).map((node, i) => (i + 1) + '. ' + node.prompt + '\n' +
        node.choices.map(choice => choice.label + ' — ' + (choice.feedback || '') + ' (' +
            (choice.next ? 'continue to decision ' + positions.get(choice.next) : 'end practice') + ')').join('\n'));
    const rows = [
        ['Learning objectives', content.objectives],
        ['Teaching sequence', sequence],
        ['Materials', materials],
        ['Learning activities', content.activities],
        ['Simulation branches and feedback', branches.length ? [scenario.title, ...branches] : []],
        ['Facilitation notes', [content.teacherNotes]],
        ['Fictional teacher verdict', [content.teacherVerdict]],
        ['References', content.references],
    ];
    return {
        title: short(content.title + ' — Teacher’s Detailed Report', 200),
        sections: rows.map(([heading, parts]) => ({
            heading, body: short((parts || []).filter(Boolean).join('\n\n'), 8000)
                || 'No material is recorded for this part of the module.',
        })),
    };
}

export function generateMaterial(kind, content, ids) {
    const all = sectionIds(content);
    if (kind === 'teacherReport') return reportFrom(content, all);
    const sections = all.filter(s => ids.includes(s.id));
    if (!sections.length) throw new Error('Select at least one saved source section.');
    const common = {
        title: short(content.title + (kind === 'mindMap' ? ' — mind map' : ' — infographic'), 160),
        studentVisible: false,
        sourceSectionIds: sections.map(s => s.id),
    };
    if (kind === 'mindMap') {
        const nodes = [{ id: 'root', parentId: null, label: short(content.title, 100), detail: short(content.objectives?.[0], 300) }];
        for (const [i, section] of sections.slice(0, 19).entries()) {
            nodes.push({ id: 'topic-' + (i + 1), parentId: 'root', label: short(section.heading, 100), detail: short(firstLine(section), 300) });
        }
        sections.slice(0, 19).forEach((section, i) => {
            const next = section.body?.split(/\n+/).filter(line => line.trim())[1];
            if (next && nodes.length < 20) nodes.push({
                id: 'detail-' + (i + 1), parentId: 'topic-' + (i + 1), label: short(next, 100), detail: short(next.length > 100 ? next : '', 300),
            });
        });
        return { ...common, nodes };
    }
    const blocks = sections.slice(0, 12).map(s => {
        const selected = creditedFigures([s])[0];
        return {
            heading: short(s.heading, 100), body: short(firstLine(s), 500), caption: '',
            figure: selected ? { sectionId: selected.sectionId, index: selected.index } : null,
        };
    });
    return { ...common, blocks };
}

export function orderedNodes(nodes) {
    const result = [];
    const seen = new Set();
    function visit(parentId, depth) {
        for (const node of nodes.filter(n => n.parentId === parentId)) {
            if (seen.has(node.id)) continue;
            seen.add(node.id);
            result.push({node, depth});
            visit(node.id, depth + 1);
        }
    }
    visit(null, 1);
    return result;
}

export function canReparent(nodes, id, parentId) {
    if (!parentId || id === parentId || !nodes.find(n => n.id === id)?.parentId) return false;
    const trial = nodes.map(n => n.id === id ? {...n, parentId} : n);
    const tree = orderedNodes(trial);
    return tree.length === nodes.length && tree.every(entry => entry.depth <= 5);
}

export function isVisibleVisual(visual, sections) {
    return Boolean(visual?.studentVisible && visual.sourceSectionIds?.length
        && visual.sourceSectionIds.every(id => sections.some(s => s.id === id && s.studentVisible !== false)));
}

/** Keep saved guide topics the author did not send to the provider. Figure credits come from the module. */
export function applyMaterialSuggestion(kind, local, suggestion) {
    if (kind === 'teacherReport') {
        const sections = local.sections.map(s => ({...s}));
        for (const incoming of suggestion.sections) {
            const match = sections.find(s => s.heading.toLowerCase() === incoming.heading.toLowerCase());
            if (match) match.body = incoming.body;
            else if (sections.length < 12) sections.push({...incoming});
        }
        return {title:suggestion.title, sections};
    }
    if (kind === 'infographic') return {
        ...local, title:suggestion.title, blocks:suggestion.blocks.map(block => ({...block,figure:null})),
    };
    return {...local, title:suggestion.title, nodes:suggestion.nodes};
}

export function materialContent(kind, item, sections) {
    if (!item) return '';
    const heading = '<h3>' + e(item.title) + '</h3>';
    if (kind === 'teacherReport') {
        return '<section class="tm-guide">' + heading + item.sections.map(s =>
            '<details open><summary>' + e(s.heading) + '</summary><p class="tm-prose">' + e(s.body) + '</p></details>'
        ).join('') + '</section>';
    }
    const sourceTitles = sections.filter(s => item.sourceSectionIds.includes(s.id)).map(s => s.heading);
    const sourceNote = sourceTitles.length
        ? '<p class="tm-note"><strong>Source sections</strong> ' + sourceTitles.map(e).join(', ') + '</p>' : '';
    if (kind === 'infographic') {
        const figures = creditedFigures(sections.filter(s => item.sourceSectionIds.includes(s.id)));
        return '<section class="tm-info">' + heading + '<ol class="tm-info-grid">' + item.blocks.map(block => {
            const source = figures.find(f => f.sectionId === block.figure?.sectionId && f.index === block.figure?.index)?.image;
            const image = source && /^data:image\/(?:png|jpeg);base64,/.test(source.data || '')
                ? '<figure><img src="' + e(source.data) + '" alt="' + e(source.caption) + '"><figcaption>' + e(source.caption)
                    + '<small>Source: ' + e(source.source) + '</small></figcaption></figure>' : '';
            return '<li><h4>' + e(block.heading) + '</h4><p class="tm-prose">' + e(block.body) + '</p>' + image
                + (block.caption ? '<p class="tm-note">' + e(block.caption) + '</p>' : '') + '</li>';
        }).join('') + '</ol>' + sourceNote + '</section>';
    }
    const nodes = item.nodes || [];
    function branch(parent, depth) {
        if (depth > 5) return '';
        const children = nodes.filter(n => n.parentId === parent);
        if (!children.length) return '';
        return '<ul>' + children.map(n => {
            const detail = n.detail ? '<p>' + e(n.detail) + '</p>' : '';
            const links = branch(n.id, depth + 1);
            return '<li>' + (links
                ? '<details open><summary>' + e(n.label) + '</summary>' + detail + links + '</details>'
                : '<strong>' + e(n.label) + '</strong>' + detail) + '</li>';
        }).join('') + '</ul>';
    }
    const byId = new Map(nodes.map(n => [n.id, n.label]));
    const outline = orderedNodes(nodes).map(({node}) => '<li><strong>' + e(node.label) + '</strong>'
        + (node.parentId ? ' — part of ' + e(byId.get(node.parentId)) : '') + (node.detail ? '. ' + e(node.detail) : '') + '</li>');
    return '<section class="tm-map">' + heading + '<div class="tm-map-tree">' + branch(null, 1) + '</div>'
        + '<details><summary>Read the text outline</summary><ul>' + outline.join('') + '</ul></details>' + sourceNote + '</section>';
}
