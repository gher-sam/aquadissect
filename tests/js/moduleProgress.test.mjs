import test from 'node:test';
import assert from 'node:assert/strict';
import { queuedModuleProgress, moduleSaveMessage } from '../../resources/js/portal/moduleProgress.js';

import { safetyWorkspace } from '../../resources/js/portal/safetyTools.js';
import { classCards } from '../../resources/js/portal/dashboards.js';

const requiredStepIds = ['orientation', 'handling', 'tool-selection'];
test('mixed section assignments keep each missing-assignment reason visible', () => {
  const sections = [
    { id: 1, name: 'Section A', status: 'active', prerequisiteStatus: { required: 1 } },
    { id: 2, name: 'Section B', status: 'active', prerequisiteStatus: { required: 0, safetyStatus: 'unassigned', lockReason: 'Ask staff to assign the published module.' } },
  ];
  const html = safetyWorkspace([{ id: 5, classId: 1, title: 'Safety & Tools', version: '1', progress: { completed: true, overrideActive: true } }], 'student', {}, { classes: sections });
  assert.match(html, /data-open-learning-module="5" data-module-class-id="1"/);
  assert.match(html, /Completed/);
  assert.match(html, /Exception active/);
  assert.match(html, /Section B · Safety &amp; Tools assignment needed/);
  assert.match(html, /Ask staff to assign the published module/);
});

test('staff see disjoint totals and identifiable exception targets for revocation', () => {
  const section = { id: 1, code: 'A', name: 'Section A', assignments: [], students: [{ id: 4, name: 'Test Learner', identityNumber: 'QA-4' }],
    safetySummary: { completed: 3, exception: 1, blocked: 2 }, studentCount: 6,
    moduleAssignments: [{ moduleId: 7, slug: 'lab-safety-tools', title: 'Safety & Tools', version: '1', required: true }],
    moduleOverrides: [{ id: 1, moduleId: 7, studentId: 4, reason: 'Test reason' }, { id: 2, moduleId: 7, studentId: null, reason: 'Test reason' }] };
  const html = classCards([section], 'instructor');
  assert.match(html, /Completed<\/dt><dd>3/);
  assert.match(html, /Incomplete with exception<\/dt><dd>1/);
  assert.match(html, /Incomplete and blocked<\/dt><dd>2/);
  assert.match(html, /data-exception-target="Test Learner \(QA-4\) · Section A"/);
  assert.match(html, /data-exception-target="Entire section · Section A"/);
  assert.doesNotMatch(classCards([section], 'student'), /Incomplete and blocked|data-exception-target/);
});

test('early offline activity never completes missing steps', () => {
  const result = queuedModuleProgress({ requiredStepIds, completedStepIds:['tool-selection'], answers:{q1:'x'} });
  assert.equal(result.completed, false);
  assert.equal(result.activitySubmitted, true);
  assert.equal(result.pendingSync, true);
  assert.doesNotMatch(moduleSaveMessage({progress:result}), /Module complete/);
});
test('all viewed steps still require an activity submission', () => {
  assert.equal(queuedModuleProgress({requiredStepIds, completedStepIds:requiredStepIds}).completed, false);
  const progress = queuedModuleProgress({requiredStepIds, completedStepIds:requiredStepIds, activitySubmitted:true, completedAt:'2026-10-20T00:00:00Z'});
  assert.equal(progress.completed, true);
  assert.match(moduleSaveMessage({queued:true,progress}), /Reconnect/);
  assert.doesNotMatch(moduleSaveMessage({queued:true,progress}), /Module complete/);
});
test('duplicate or unknown IDs cannot replace missing required steps', () => {
  assert.equal(queuedModuleProgress({requiredStepIds, completedStepIds:['orientation','orientation','unknown'],answers:{}}).completed,false);
});
test('zero score and incomplete status remain separate', () => {
  assert.match(moduleSaveMessage({attempt:{score:0,total:5},progress:{completed:false}}), /0 of 5.*Finish every remaining/);
  assert.match(moduleSaveMessage({attempt:{score:0,total:5},progress:{completed:true}}), /0 of 5.*Module complete/);
  assert.match(moduleSaveMessage({},false), /Preview only/);
});

test('a shared module version has distinct section controls in safety and offline lists', () => {
  const classes = [{ id: 11, name: 'Demo Section A' }, { id: 12, name: 'Demo Section B' }];
  const version = { id: 2, version: '0.2.0', title: 'Safety & Tools', description: 'Synthetic module' };
  const modules = classes.map(section => ({ ...version, classId: section.id }));
  const safety = safetyWorkspace(modules, 'student', null, { classes });
  const offline = safetyWorkspace(modules, 'student', null, { classes, offline: true });

  for (const section of classes) {
    assert.match(safety, new RegExp(section.name));
    assert.match(safety, new RegExp('data-open-learning-module="2" data-module-class-id="' + section.id + '"'));
    assert.match(offline, new RegExp('data-offline-module-toggle="2" data-module-class-id="' + section.id + '"'));
  }
});

test('unprepared offline safety content is not offered as an available module', () => {
  const html=safetyWorkspace([{id:2,classId:11,version:'0.2.0',title:'Synthetic Safety',description:'QA',offlineUnavailable:true}], 'student', null, {offline:true,classes:[{id:11,name:'QA Section'}]});
  assert.doesNotMatch(html,/data-open-learning-module=/);
  assert.match(html,/disabled>Prepare while connected/);
});

test('published Safety & Tools offers required assignment only to eligible staff and sections', () => {
  const module = { id: 8, moduleId: 2, version: '0.2.0', status: 'published', tools: [], title: 'Safety & Tools' };
  const active = { status: 'active', courseCode: 'MB-304L' };
  const classes = [
    { ...active, id: 11, name: 'Available section' },
    { ...active, id: 12, name: 'Assigned section', moduleAssignments: [{ moduleId: 2, versionId: 8, required: true }] },
    { ...active, id: 13, name: 'Archived section', status: 'archived' },
  ];
  for (const role of ['admin', 'instructor']) {
    const html = safetyWorkspace([module], role, { role }, { classes });
    assert.match(html, /data-assign-learning-module="8"/);
    assert.match(html, /<option value="11">Available section/);
    assert.match(html, /Assigned to Assigned section/);
    assert.doesNotMatch(html, /option value="12"|Archived section/);
  }
  assert.doesNotMatch(safetyWorkspace([module], 'program_head', {}, { classes }), /data-assign-learning-module/);
  assert.doesNotMatch(safetyWorkspace([module], 'student', {}, { classes }), /data-assign-learning-module/);
});
