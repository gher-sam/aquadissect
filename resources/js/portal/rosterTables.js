import { request } from './api.js';
import { escapeHtml } from './format.js';

export function rosterTable(key, title, columns, rows) {
  return `<section class="roster-data-panel" data-roster-table="${key}"><details class="roster-table-disclosure" open><summary class="roster-table-summary"><h2>${escapeHtml(title)}</h2><span class="roster-table-toggle" aria-hidden="true"></span></summary>
    <div class="roster-table-toolbar"><label>Show <select data-table-size aria-label="Rows per page for ${escapeHtml(title)}"><option>10</option><option>25</option><option>50</option><option>100</option></select> entries</label><label>Search <input type="search" data-table-search aria-label="Search ${escapeHtml(title)}" placeholder="Search this table"></label><button type="button" data-table-clear hidden>Clear search</button><details class="table-columns"><summary>Columns</summary><div>${columns.map((column,index)=>`<label><input type="checkbox" data-table-column="${index}" checked ${index === 0 || column === 'Actions' ? 'disabled' : ''}>${escapeHtml(column)}</label>`).join('')}</div></details><label>Spacing <select data-table-density aria-label="Row spacing for ${escapeHtml(title)}"><option value="comfortable">Comfortable</option><option value="compact">Compact</option></select></label></div>
    <div class="roster-table-scroll" tabindex="0" role="region" aria-label="${escapeHtml(title)} table, scroll horizontally for more columns"><table><caption class="visually-hidden">${escapeHtml(title)}</caption><thead><tr>${columns.map((column, index) => `<th scope="col" ${column === 'Actions' ? '' : 'aria-sort="none"'}>${column === 'Actions' ? column : `<button type="button" data-table-sort="${index}">${escapeHtml(column)} <span aria-hidden="true">↕</span></button>`}</th>`).join('')}</tr></thead><tbody>${rows}<tr data-table-empty hidden><td colspan="${columns.length}">No records match this view. Clear the search or change the filters.</td></tr></tbody></table></div>
    <div class="roster-table-footer"><span data-table-info role="status" aria-live="polite"></span><div class="roster-table-pages" aria-label="${escapeHtml(title)} pagination"><button type="button" data-table-prev>Previous</button><span data-table-page></span><button type="button" data-table-next>Next</button></div></div></details></section>`;
}

export function cardsToTable(root, selector, key, title, source) {
  const first = root.querySelector(selector);
  if (!first) return;
  const holder = document.createElement('div');
  holder.innerHTML = rosterTable(key, title, ['Record', 'Summary', 'Status', 'Actions'], '');
  first.parentElement.replaceWith(holder);
  setupRosterTables(root, {
    [key]: {
      url: source.url,
      renderRows(records) {
        const content = document.createElement('div');
        content.innerHTML = source.render(records);
        return [...content.querySelectorAll(selector)].map((card, index) => {
          const record = records[index];
          const label = card.querySelector('h2,h3')?.textContent || 'Record';
          const summary = card.querySelector('.assignment-current-summary,.portal-kicker,p')?.textContent || '';
          const version = card.querySelector('.species-card-topline small')?.textContent || '';
          const id = `${key}-record-${Number(record.id)}`;
          const action = source.detailLabel?.(record) || 'View details';
          return `<tr data-table-row><td>${escapeHtml(label)} <small>${escapeHtml(version)}</small></td><td>${escapeHtml(summary)}</td><td>${escapeHtml(record.status || '')}</td><td><button type="button" class="portal-secondary" data-table-expand aria-expanded="false" aria-controls="${id}">${escapeHtml(action)}</button></td></tr><tr data-table-detail id="${id}" hidden><td colspan="4">${card.outerHTML}</td></tr>`;
        }).join('');
      },
      afterRender: source.afterRender,
    },
  });
}

// Preferences last for the current page, including refreshes after an action.
const views = new WeakMap();
export function setupRosterTables(root, sources) {
  if (!views.has(root)) views.set(root, new Map());
  const preferences = views.get(root);
  root.querySelectorAll('[data-roster-table]').forEach(panel => {
    const key = panel.dataset.rosterTable;
    const source = sources[key];
    if (!source || panel.dataset.tableReady) return;
    panel.dataset.tableReady = 'true';
    if (!preferences.has(key)) preferences.set(key, { query: '', size: 10, page: 1, sort: null, descending: false, columns: [], density: 'comfortable' });
    const view = preferences.get(key);
    const table = panel.querySelector('table');
    const body = table.tBodies[0];
    const headers = [...table.tHead.rows[0].cells];
    const search = panel.querySelector('[data-table-search]');
    const size = panel.querySelector('[data-table-size]');
    const previous = panel.querySelector('[data-table-prev]');
    const next = panel.querySelector('[data-table-next]');
    const info = panel.querySelector('[data-table-info]');
    const pageLabel = panel.querySelector('[data-table-page]');
    let requestNumber = 0, timer, controller;
    search.maxLength = 160;
    search.value = view.query;
    size.value = String(view.size);
    const own = selector => [...panel.querySelectorAll(selector)].filter(el => el.closest('[data-roster-table]') === panel);
    function format() {
      panel.dataset.density = view.density;
      panel.querySelector('[data-table-density]').value = view.density;
      panel.querySelector('[data-table-clear]').hidden = !view.query;
      own('[data-table-column]').forEach(input => { input.checked = !view.columns.includes(Number(input.dataset.tableColumn)); });
      headers.forEach((cell, index) => {
        cell.hidden = view.columns.includes(index);
        const button = cell.querySelector('[data-table-sort]');
        if (!button) return;
        const active = view.sort === index;
        cell.setAttribute('aria-sort', active ? (view.descending ? 'descending' : 'ascending') : 'none');
        button.querySelector('span').textContent = active ? (view.descending ? '↓' : '↑') : '↕';
      });
      for (const row of body.rows) {
        if (row.hasAttribute('data-table-detail') || row.hasAttribute('data-table-empty')) {
          row.cells[0].colSpan = headers.length - view.columns.length;
        } else {
          [...row.cells].forEach((cell, index) => { cell.hidden = view.columns.includes(index); });
        }
      }
    }

    async function load() {
      clearTimeout(timer);
      const number = ++requestNumber;
      controller?.abort();
      controller = new AbortController();
      table.setAttribute('aria-busy', 'true');
      previous.disabled = next.disabled = true;
      const url = new URL(source.url, location.origin);
      // source.url is application-relative. The request helper applies its installation base.
      url.searchParams.set('page', view.page);
      url.searchParams.set('perPage', view.size);
      if (view.query) url.searchParams.set('q', view.query);
      if (view.sort !== null) {
        url.searchParams.set('sortColumn', view.sort);
        url.searchParams.set('direction', view.descending ? 'desc' : 'asc');
      }
      try {
        const data = await request(url.pathname + url.search, { signal: controller.signal });
        if (number !== requestNumber || !panel.isConnected) return;
        view.page = data.page;
        body.innerHTML = data.rows.length ? source.renderRows(data.rows) : '<tr data-table-empty><td>No records match this view.</td></tr>';
        const start = data.total ? (data.page - 1) * view.size + 1 : 0;
        info.textContent = `Showing ${start} to ${Math.min(data.page * view.size, data.total)} of ${data.total} entries`;
        pageLabel.textContent = `Page ${data.page} of ${data.lastPage}`;
        previous.disabled = data.page <= 1;
        next.disabled = data.page >= data.lastPage;
        format();
        source.afterRender?.(panel);
        document.dispatchEvent(new CustomEvent('aquadissect-refresh-icons'));
      } catch (error) {
        if (number !== requestNumber || error.name === 'AbortError' || !panel.isConnected) return;
        body.innerHTML = '<tr data-table-empty><td><button type="button" data-table-retry>Try again</button></td></tr>';
        info.textContent = 'Could not load records. ' + error.message;
        pageLabel.textContent = '';
        format();
      } finally {
        if (number === requestNumber) table.removeAttribute('aria-busy');
      }
    }
    search.addEventListener('input', () => {
      view.query = search.value.trim(); view.page = 1;
      controller?.abort(); requestNumber++; clearTimeout(timer);
      previous.disabled = next.disabled = true;
      panel.querySelector('[data-table-clear]').hidden = !search.value;
      timer = setTimeout(load, 200);
    });
    size.addEventListener('change', () => { view.size = Number(size.value); view.page = 1; void load(); });
    panel.addEventListener('change', event => {
      if (event.target.closest('[data-roster-table]') !== panel) return;
      if (event.target.matches('[data-table-column]')) {
        const index = Number(event.target.dataset.tableColumn);
        view.columns = event.target.checked ? view.columns.filter(value => value !== index) : [...new Set([...view.columns, index])];
      } else if (event.target.matches('[data-table-density]')) view.density = event.target.value;
      format();
    });
    panel.addEventListener('click', event => {
      const button = event.target.closest('button');
      if (!button || button.closest('[data-roster-table]') !== panel) return;
      if (button.matches('[data-table-expand]')) {
        const row = document.getElementById(button.getAttribute('aria-controls'));
        if (!row) return;
        const show = row.hidden;
        row.hidden = !show;
        button.setAttribute('aria-expanded', String(show));
        button.textContent = show ? 'Close details' : 'View details';
        if (show) source.afterExpand?.(row);
        if (show) source.afterRender?.(row);
        return;
      }
      if (button.matches('[data-table-prev]')) view.page--;
      else if (button.matches('[data-table-next]')) view.page++;
      else if (button.matches('[data-table-sort]')) {
        const column = Number(button.dataset.tableSort);
        view.descending = view.sort === column && !view.descending;
        view.sort = column; view.page = 1;
      } else if (button.matches('[data-table-clear]')) {
        view.query = ''; search.value = ''; view.page = 1; search.focus();
      } else if (!button.matches('[data-table-retry]')) return;
      void load();
    });
    format();
    void load();
  });
}
