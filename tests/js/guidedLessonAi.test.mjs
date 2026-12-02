import test from 'node:test';
import assert from 'node:assert/strict';
import { addReviewedReadingSteps, editableClipSteps, moveClipStep } from '../../resources/js/portal/guidedClipState.js';

const source = [
  { id: 's0', title: 'Faculty instructions', clipOnly: false },
  { id: 's1', title: 'Original clip', clipOnly: true, videoAsset: 'clip-01' },
  { id: 's2', title: 'Knowledge check', clipOnly: false, terminal: true },
];
const proposal = {
  title: ' Compare observations ',
  description: ' Read the two entries. ',
  prompt: ' Write one similarity. ',
};

test('reviewed text becomes a separate editable reading before the knowledge check', () => {
  const revised = addReviewedReadingSteps(source, [proposal, { ...proposal, title: 'Revisit the observations' }]);
  assert.deepEqual(revised.filter(step => !step.readingOnly), source);
  assert.deepEqual(revised.map(step => step.title), [
    source[0].title, source[1].title, 'Compare observations', 'Revisit the observations', source[2].title,
  ]);
  const reading = revised[2];
  assert.match(reading.id, /^r-[a-f0-9]{32}$/);
  assert.notEqual(reading.id, revised[3].id);
  assert.equal(reading.clipOnly, false);
  assert.equal(reading.readingOnly, true);
  assert.equal(reading.videoAsset, null);
  assert.equal(reading.action, 'Continue');
  assert.equal(reading.description, proposal.description.trim());
  assert.equal(reading.prompt, proposal.prompt.trim());
  assert.deepEqual(source.map(step => step.id), ['s0', 's1', 's2']);
  assert.equal(moveClipStep(revised, reading.id, -1)[1].id, reading.id);
  assert.equal(moveClipStep(revised, revised[3].id, 1), revised);
  assert.equal(editableClipSteps(revised)[2].id, reading.id);
});

test('empty, incomplete and oversized selections never partially alter a lesson', () => {
  const longLesson = Array.from({ length: 150 }, (_, index) => ({ id: 's' + index }));
  for (const reviewed of [[], [proposal, { ...proposal, description: ' ' }], Array(7).fill(proposal)]) {
    assert.throws(() => addReviewedReadingSteps(source, reviewed));
    assert.equal(source.length, 3);
  }
  assert.throws(() => addReviewedReadingSteps(longLesson, [proposal]));
  assert.equal(longLesson.length, 150);
});
