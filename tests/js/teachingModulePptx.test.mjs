import assert from 'node:assert/strict';
import { test } from 'node:test';
import JSZip from 'jszip';
import { buildTeachingModulePptx } from '../../resources/js/portal/teachingModulePptx.js';

test('projected material survives native PowerPoint pagination, tables and figures', async () => {
  const observations = Array.from({ length: 76 }, (_, i) => 'Observation item ' + String(i).padStart(3, '0'));
  const rows = [['Structure', 'Observation'], ...observations.map((note, i) => ['Gill cover ' + i, note])];
  const deck = buildTeachingModulePptx({
    filename: 'field-observations.pptx', title: 'Field observations', version: '2', status: 'approved',
    blocks: [{ heading: 'Observation guide', body: observations.join('\n'), tables: [{ rows }],
      images: [{ width: 1, height: 1, caption: 'Sample figure', source: 'Course diagram',
        dataUrl: 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMB/azduQAAAABJRU5ErkJggg==' }] }],
  });
  const bytes = await deck.write({ outputType: 'nodebuffer' });
  const file = await JSZip.loadAsync(bytes);
  const slides = await Promise.all(file.file(/^ppt\/slides\/slide\d+\.xml$/u).map(slide => slide.async('string')));
  const bodySlides = slides.filter(slide => slide.includes('Observation item') && !slide.includes('<a:tbl>'));
  const tableSlides = slides.filter(slide => slide.includes('<a:tbl>'));
  assert.ok(bodySlides.length > 1);
  assert.ok(tableSlides.length > 1);
  for (const note of observations) {
    assert.ok(bodySlides.some(slide => slide.includes(note)), note);
    assert.ok(tableSlides.some(slide => slide.includes(note)), note);
  }
  assert.ok(slides.some(slide => slide.includes('Sample figure') && slide.includes('<p:pic>')));
  assert.ok(file.file(/^ppt\/media\/.*\.png$/u).length > 0);
  assert.ok(!slides.join('').includes('Teacher verdict'));
  assert.match(await file.file('docProps/core.xml').async('string'), /AquaDissect/u);
});

test('teacher-edition marker is written as visible cover text', async () => {
  const deck = buildTeachingModulePptx({title:'Study material',edition:'teacher',blocks:[]});
  const file = await JSZip.loadAsync(await deck.write({outputType:'nodebuffer'}));
  assert.match(await file.file('ppt/slides/slide1.xml').async('string'), /<a:t>AquaDissect teacher edition<\/a:t>/u);
});
