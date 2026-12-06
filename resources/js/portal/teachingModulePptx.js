import pptxgen from 'pptxgenjs';

const WIDTH = 13.333;
const HEIGHT = 7.5;
const INK = '18384A';
const TEAL = '145A70';

// Conservative glyph widths keep long labels and unbroken terms inside editable boxes.
function widthOf(char) {
  if (/\s/u.test(char)) return 0.32;
  if (/[ilI1.,'!|:;]/u.test(char)) return 0.32;
  if (/[MW@%]/u.test(char)) return 0.93;
  if (/[\u2E80-\uFFFF]/u.test(char)) return 1;
  return /[A-Z0-9]/u.test(char) ? 0.72 : 0.62;
}

function linesFor(text, width, points) {
  const max = width * 72 / points * 0.92;
  const lines = [];
  for (const paragraph of String(text || '').split(/\r\n?|\n/u)) {
    let line = '';
    let used = 0;
    for (const word of paragraph.trim().split(/\s+/u)) {
      const letters = [...word];
      const wordWidth = letters.reduce((sum, c) => sum + widthOf(c), 0);
      if (line && used + 0.32 + wordWidth > max) {
        lines.push(line);
        line = '';
        used = 0;
      }
      if (line) {
        line += ' ';
        used += 0.32;
      }
      for (const char of letters) {
        if (line && used + widthOf(char) > max) {
          lines.push(line);
          line = '';
          used = 0;
        }
        line += char;
        used += widthOf(char);
      }
    }
    lines.push(line);
  }
  return lines;
}

function addPage(deck, heading) {
  const slide = deck.addSlide();
  slide.background = { color: 'FFFFFF' };
  slide.addText(heading, { objectName: 'Module heading', x: 0.7, y: 0.35, w: 11.9, h: 0.95, margin: 0,
    fontFace: 'Calibri', color: TEAL, bold: true, fontSize: heading.length > 85 ? 23 : 30, fit: 'shrink', valign: 'mid' });
  slide.addText('AquaDissect', { objectName: 'Module footer', x: 0.7, y: 7.03, w: 4, h: 0.25, margin: 0, color: '506673', fontSize: 11 });
  slide.slideNumber = { x: 11.7, y: 7.03, w: 0.9, h: 0.25, margin: 0, align: 'right', fontFace: 'Calibri', color: '506673', fontSize: 11 };
  return slide;
}

function addTextPages(deck, heading, body) {
  const lines = linesFor(body, 11.8, 21);
  for (let offset = 0; offset < lines.length; offset += 13) {
    const slide = addPage(deck, heading);
    slide.addText(lines.slice(offset, offset + 13).join('\n'), { x: 0.75, y: 1.53, w: 11.8, h: 5.15,
      margin: 0, fontFace: 'Calibri', color: INK, fontSize: 21, lineSpacingMultiple: 1, breakLine: false, valign: 'top', fit: 'shrink' });
  }
}

function addTablePages(deck, heading, rows) {
  if (!rows.length) return;
  const columns = Math.max(...rows.map(row => row.length), 1);
  const fontSize = columns > 7 ? 12 : 15;
  const colWidth = 11.8 / columns;
  const wrap = row => Array.from({ length: columns }, (_, i) => linesFor(row[i] || '', colWidth - 0.14, fontSize));
  // Very long header cells get their own continued rows, just like long course material.
  const physicalRows = [];
  rows.forEach((row, index) => {
    const cells = wrap(row);
    const length = Math.max(1, ...cells.map(cell => cell.length));
    for (let start = 0; start < length; start += 5) {
      const chunk = cells.map(cell => cell.slice(start, start + 5).join('\n'));
      physicalRows.push({ values: chunk, lines: Math.min(5, length - start), header: index === 0 });
    }
  });
  const first = physicalRows[0];
  let pending = [], used = 0;
  const rowHeight = row => 0.18 + row.lines * fontSize / 72 * 1.35;
  const flush = () => {
    const slide = addPage(deck, heading);
    slide.addTable(pending.map(row => row.values.map(text => ({ text, options: { bold: row.header, fill: row.header ? 'E8F2F4' : 'FFFFFF' } }))), {
      x: 0.75, y: 1.48, w: 11.8, colW: colWidth, autoPage: false, color: INK, fontFace: 'Calibri', fontSize,
      border: { type: 'solid', color: 'AFBEC4', pt: 0.6 }, margin: [0.045, 0.055, 0.045, 0.055], valign: 'middle',
    });
  };
  for (const row of physicalRows) {
    if (pending.length && used + rowHeight(row) > 5.12) {
      flush();
      pending = row.header || physicalRows.filter(r => r.header).length > 1 ? [] : [first];
      used = pending.length ? rowHeight(first) : 0;
    }
    pending.push(row);
    used += rowHeight(row);
  }
  if (pending.length) flush();
}

function addFigure(deck, heading, figure) {
  const slide = addPage(deck, heading);
  const scale = Math.min(11.8 / figure.width, 4.2 / figure.height);
  const w = figure.width * scale, h = figure.height * scale;
  slide.addImage({ data: figure.dataUrl, x: (WIDTH - w) / 2, y: 1.45 + (4.2 - h) / 2, w, h, altText: figure.caption || heading });
  const credit = [figure.caption, figure.source ? 'Source: ' + figure.source : ''].filter(Boolean).join('\n');
  const lines = linesFor(credit, 11.8, 15);
  const shown = lines.slice(0, 4).join('\n');
  if (shown) slide.addText(shown, { x: 0.75, y: 5.77, w: 11.8, h: 1.05, margin: 0, fontFace: 'Calibri', fontSize: 15, fit: 'shrink', color: INK });
  if (lines.length > 4) addTextPages(deck, heading, lines.slice(4).join('\n'));
}

/** Receives only the edition released by the authorized export endpoint. */
export function buildTeachingModulePptx(payload) {
  const deck = new pptxgen();
  deck.layout = 'LAYOUT_WIDE';
  deck.author = 'AquaDissect';
  deck.company = 'AquaDissect';
  deck.title = payload.title;
  deck.subject = 'Learning module';
  deck.theme = { headFontFace: 'Calibri', bodyFontFace: 'Calibri', lang: 'en-US' };
  const cover = deck.addSlide();
  cover.background = { color: '135367' };
  cover.addText('AquaDissect / Learning module', { x: 0.8, y: 0.65, w: 11.7, h: 0.5, fontFace: 'Calibri', margin: 0, color: 'E7F2F4', fontSize: 19 });
  cover.addText(payload.title, { objectName: 'Module heading', x: 0.8, y: 1.9, w: 11.6, h: 2.9, fontFace: 'Calibri', bold: true, margin: 0,
    color: 'FFFFFF', fontSize: 42, fit: 'shrink', valign: 'mid' });
  const label = [payload.edition ? 'AquaDissect ' + payload.edition + ' edition' : '', payload.version ? 'Version ' + payload.version : '', payload.status].filter(Boolean).join('   ');
  if (label) cover.addText(label, { x: 0.8, y: HEIGHT - 1.3, w: 11.7, h: 0.5, margin: 0, fontSize: 17, color: 'E7F2F4' });
  for (const block of payload.blocks) {
    if (block.body || (!block.tables?.length && !block.images?.length)) addTextPages(deck, block.heading, block.body);
    for (const table of block.tables || []) addTablePages(deck, block.heading, table.rows);
    for (const figure of block.images || []) addFigure(deck, block.heading, figure);
  }
  return deck;
}

export async function downloadTeachingModulePptx(payload) {
  await buildTeachingModulePptx(payload).writeFile({ fileName: payload.filename, compression: true });
}
