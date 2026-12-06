import { escapeHtml as e } from './format.js';
import '../../css/source-components.css';

export function sourceComponentMap(release, endpoint) {
  const entries = Object.entries(release.diagrams || {});
  if (!entries.length) return '';
  const buttons = entries.map(([id, diagram], index) =>
    `<button type="button" data-diagram-choice="${e(id)}" aria-controls="source-diagram-${e(id)}" aria-pressed="${index === 0}">${e(diagram.kind === 'sequence' ? 'Module workflow' : 'System components')}</button>`).join('');
  const diagrams = entries.map(([id, diagram], index) => {
    const sequence = diagram.kind === 'sequence';
    const cards = diagram.items.map((item, step) =>
      `<li class="sc-component"><div class="sc-card">${sequence ? `<span class="sc-step" aria-hidden="true">${step + 1}</span>` : ''}
        <h4>${e(item.heading)}</h4><p>${e(item.body)}</p>
        ${item.files.length ? `<details><summary>Source files <span>(${item.files.length})</span></summary><ul>${item.files.map(path =>
          `<li><button type="button" data-diagram-file="${e(path)}">${e(path)}</button></li>`).join('')}</ul></details>` : ''}
      </div></li>`).join('');
    return `<article id="source-diagram-${e(id)}" data-source-diagram="${e(id)}"${index ? ' hidden' : ''}>
      <div class="sc-map-header"><div><h3>${e(diagram.title)}</h3><p>${e(diagram.summary)}</p></div>
        <div class="sc-exports">${['png','pdf'].map(format =>
          `<a class="btn btn-outline-primary" data-release-download href="${e(endpoint(`diagram/${id}/${format}`))}" download="AquaDissect-${e(id)}-${e(release.revision.slice(0,12))}.${format}" aria-label="Download ${e(diagram.title)} as ${format.toUpperCase()}">${format.toUpperCase()}</a>`).join('')}</div>
      </div>
      ${sequence ? '' : '<div class="sc-root">AquaDissect</div>'}
      <${sequence ? 'ol' : 'ul'} class="sc-items ${sequence ? 'sc-sequence' : 'sc-system'}" role="list" aria-label="${sequence ? 'Teaching module stages' : 'AquaDissect subsystems'}">${cards}</${sequence ? 'ol' : 'ul'}>
    </article>`;
  }).join('');
  return `<section class="workspace-panel sc-map" aria-label="Source diagrams"><div class="sc-choices" role="group" aria-label="Choose a diagram">${buttons}</div>${diagrams}</section>`;
}

export function bindSourceComponentMap(root, openFile) {
  const map = root.querySelector('.sc-map');
  if (!map) return;
  map.addEventListener('click', event => {
    const button = event.target.closest('button');
    if (!button) return;
    if (button.dataset.diagramFile) {
      openFile(button.dataset.diagramFile);
      return;
    }
    if (button.dataset.diagramChoice) {
      map.querySelectorAll('[data-diagram-choice]').forEach(choice =>
        choice.setAttribute('aria-pressed', String(choice === button)));
      map.querySelectorAll('[data-source-diagram]').forEach(panel => {
        panel.hidden = panel.dataset.sourceDiagram !== button.dataset.diagramChoice;
      });
    }
  });
}
