import test from 'node:test';
import assert from 'node:assert/strict';
import { applyMaterialSuggestion, generateMaterial, isVisibleVisual, materialContent, orderedNodes, canReparent, sectionIds } from '../../resources/js/portal/teachingModuleMaterials.js';

const moduleData = {
    title: 'Compare the labels', objectives: ['Recognize a label.'], activities: ['Compare two labels.'], references: ['Course diagram'],
    sections: [
        {id:'upper',heading:'Upper label',body:'Read the key.\nLook at the arrow.',studentVisible:true,tables:[],images:[
            {caption:'Upper diagram', source:'Course diagram',data:'data:image/png;base64,AA=='},
        ]},
        {id:'lower',heading:'Lower label',body:'Compare the arrows.',studentVisible:true,tables:[],images:[]},
        {id:'hidden',heading:'Private section marker',body:'Faculty debrief',studentVisible:false,tables:[],images:[]},
    ],
    teacherNotes:'Private facilitation marker',teacherVerdict:'Fictional model marker',
    simulation:{title:'Choose a label',nodes:[{id:'start',prompt:'Which label?',choices:[{label:'Upper',feedback:'Check its arrow.',next:null}]}]},
};

test('local drafts remain deterministic, follow selected sources and start private', () => {
    const map = generateMaterial('mindMap',moduleData,['upper','lower']);
    assert.deepEqual(map,generateMaterial('mindMap',moduleData,['upper','lower']));
    assert.equal(map.studentVisible,false);
    assert.deepEqual(map.sourceSectionIds,['upper','lower']);
    assert.ok(map.nodes.some(n => n.detail === 'Read the key.'));
    assert.ok(!JSON.stringify(map).includes('Private'));
    const enabled = {...map,studentVisible:true};
    assert.ok(isVisibleVisual(enabled,moduleData.sections));
    assert.equal(isVisibleVisual(enabled,moduleData.sections.filter(s=>s.id !== 'upper')),false);
    assert.equal(isVisibleVisual(enabled,moduleData.sections.map(s=>({...s,studentVisible:false}))),false);
    assert.throws(()=>generateMaterial('mindMap',moduleData,[]),/source section/);
    assert.equal(sectionIds({sections:[{heading:'Legacy'}]})[0].id,'section-1');
});

test('branch moves maintain a single connected tree and a text equivalent', () => {
    const map = generateMaterial('mindMap',moduleData,['upper','lower']);
    assert.ok(canReparent(map.nodes,'topic-2','topic-1'));
    assert.equal(canReparent(map.nodes,'topic-1','detail-1'),false);
    assert.equal(canReparent(map.nodes,'root','topic-2'),false);
    const branch = map.nodes.find(n=>n.id==='topic-2');
    branch.parentId = 'topic-1';
    assert.equal(orderedNodes(map.nodes).find(n => n.node === branch).depth,3);
    const html=materialContent('mindMap',map,moduleData.sections);
    assert.match(html,/Read the text outline/);assert.match(html,/<summary>/);
    assert.match(html,/part of Upper label/);
});

test('infographic figures use section and image position and keep credit text', () => {
    const infographic=generateMaterial('infographic',moduleData,['upper','lower']);
    assert.deepEqual(infographic.blocks[0].figure,{sectionId:'upper',index:0});
    assert.equal(infographic.blocks[1].figure,null);
    const html=materialContent('infographic',infographic,moduleData.sections);
    assert.match(html,/Source: Course diagram/);
    assert.doesNotMatch(html,/Private section marker/);
});

test('private guide covers all eight parts including branch feedback and fictional verdict', () => {
    const report=generateMaterial('teacherReport',moduleData,[]);
    assert.equal(report.sections.length,8);
    const html=materialContent('teacherReport',report,moduleData.sections);
    for (const text of ['Recognize a label.','Private section marker','Upper diagram','Compare two labels.',
        'Check its arrow.', 'end practice', 'Private facilitation marker', 'Fictional model marker','Course diagram']) assert.ok(html.includes(text),text);
    const updated = applyMaterialSuggestion('teacherReport', report, {
        title: 'Reviewed guide', sections:[{heading:'Teaching sequence', body:'Read the arrows first.'}],
    });
    assert.equal(updated.sections.length,8);
    assert.equal(updated.sections[1].body,'Read the arrows first.');
    assert.equal(updated.sections.find(s => s.heading === 'Facilitation notes').body,'Private facilitation marker');
});
