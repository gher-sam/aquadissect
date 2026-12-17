import test from 'node:test';
import assert from 'node:assert/strict';
import { staffLessonVersions } from '../../resources/js/portal/speciesFocus.js';
import { roleLabel } from '../../resources/js/portal/format.js';
import { managerView, speciesLibrary } from '../../resources/js/portal/dashboards.js';
test('only administrators can start a species and instructors can still import revisions', () => {
  const admin = managerView([], 'admin', { role: 'admin' });
  assert.match(admin, /data-add-species/);
  assert.match(admin, /packageImportForm/);
  const instructor = managerView([], 'instructor', { role: 'instructor' });
  assert.doesNotMatch(instructor, /data-add-species/);
  assert.match(instructor, /Import a revision of an existing lesson/);
  for (const role of ['student','program_head']) {
    assert.doesNotMatch(managerView([], role, {role}), /data-add-species|packageImportForm/);
  }
});
const old = {id:1,slug:'rabbitfish',version:'1.0.0',status:'review',commonName:'Rabbitfish'};
const latest = {...old,id:2,version:'1.1.0'};
test('staff lessons select the newest review version, retaining source records', () => {
  const records=[old,latest];
  assert.deepEqual(staffLessonVersions(records),[latest]);
  assert.equal(records.length,2);
  assert.equal((speciesLibrary(records,{singleSpecies:true}).match(/data-package-card=/g)||[]).length,1);
  assert.match(speciesLibrary(records,{ singleSpecies: true, currentUser: { role: 'program_head' }, managerUrl: '/species-content' }),/Version history \(2\)/);
});
test('numeric versions, active publication and archives are handled correctly', () => {
  const active={...old,status:'published',isCurrent:true};
  assert.deepEqual(staffLessonVersions([latest,active]),[active]);
  assert.deepEqual(staffLessonVersions([{...old,version:'1.9.0'},{...latest,version:'1.10.0'}]),[{...latest,version:'1.10.0'}]);
  assert.deepEqual(staffLessonVersions([{...latest,status:'archived'}]),[]);
});
test('student assigned versions and content management remain separate entries', () => {
  assert.equal((speciesLibrary([old,latest]).match(/data-package-card=/g)||[]).length,2);
  assert.equal((speciesLibrary([old,latest],{manager:true,singleSpecies:true}).match(/data-package-card=/g)||[]).length,2);
});

test('an unprepared offline species copy has no lesson-open or details action', () => {
  const html=speciesLibrary([{...latest,status:'published',offlineUnavailable:true,naturalImageUrl:null}],{offline:true});
  assert.doesNotMatch(html,/data-open-package=|data-fish-manifest=/);
  assert.match(html,/Prepare this lesson while connected/);
});

test('account labels use the four display names without exposing internal keys', () => {
  assert.deepEqual(['student', 'instructor', 'program_head', 'admin'].map(role => roleLabel(role)),
    ['Student', 'Instructor', 'Program Head', 'Administrator']);
  assert.equal(roleLabel('constructor'), 'Unknown role');
  assert.equal(roleLabel('Faculty Reviewer', 'Independent reviewer'), 'Independent reviewer');
});

test('another species gets a scoped version link and a preview only for permitted staff', () => {
  const draft = { ...latest, id: 31, importedBy: 6, slug: 'another-fish', commonName: 'QA <Fish>', status: 'draft' };
  const packages = [old, { ...draft, id: 30, version: '1.0.0' }, draft];
  const view = currentUser => speciesLibrary(packages, { singleSpecies: true, currentUser, managerUrl: '/campus/species-content' });
  const admin = { role: 'admin', id: 6 };
  assert.match(view(admin), /data-open-package="31">Preview draft/);
  assert.match(view(admin), /href="\/campus\/species-content\?species=another-fish"/);
  assert.doesNotMatch(view(admin), /data-open-package="30"|<Fish>|Not started/);
  assert.match(view({ role: 'program_head' }), /data-open-package="1">Preview version/);
  for (const role of ['student', 'program_head', 'instructor']) {
    assert.doesNotMatch(view({ role, id: 2 }), /data-open-package="31"/);
  }
  assert.match(managerView(packages, 'admin', admin, draft.slug), /value="another-fish" selected>QA &lt;Fish&gt;/);
  assert.match(view({ role: 'instructor', id: 6 }), /data-open-package="31"/);
  assert.doesNotMatch(speciesLibrary([draft], { offline: true, currentUser: admin }), /data-open-package/);
});
