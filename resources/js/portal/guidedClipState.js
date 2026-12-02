import { createUuid } from '../uuid.js';

export function editableClipSteps(steps) {
  return steps.map(({ id, title, description, prompt, action, videoAsset }) => ({ id, title, description, prompt, action, videoAsset: videoAsset || null }));
}

export function moveClipStep(steps, id, direction) {
  const index = steps.findIndex(step => step.id === id);
  if (index < 0 || !(steps[index].clipOnly || steps[index].readingOnly) || ![-1, 1].includes(direction)) return steps;
  const target = index + direction;
  if (target < 0 || target >= steps.length || steps[target].terminal) return steps;
  const moved = [...steps];
  [moved[index], moved[target]] = [moved[target], moved[index]];
  return moved;
}

export function addReviewedReadingSteps(steps, reviewed, makeUuid = createUuid) {
  if (!Array.isArray(reviewed) || reviewed.length < 1 || reviewed.length > 6) {
    throw new Error('Choose one to six reading steps.');
  }
  if (steps.length + reviewed.length > 150) {
    throw new Error('A lesson can contain up to 150 steps. Choose fewer steps or remove an optional step first.');
  }
  const additions = reviewed.map(suggestion => {
    const reading = {};
    for (const [field, limit] of Object.entries({ title: 200, description: 5000, prompt: 2000 })) {
      const value = suggestion?.[field];
      if (typeof value !== 'string' || !value.trim() || value.trim().length > limit) {
        throw new Error('Enter a title, instructions and a learner task within the field limits for each selected step.');
      }
      reading[field] = value.trim();
    }
    return { ...reading, id: 'r-' + makeUuid().replaceAll('-', ''), action: 'Continue',
      readingOnly: true, clipOnly: false, videoAsset: null };
  });
  const terminal = steps.findIndex(step => step.terminal);
  const index = terminal < 0 ? steps.length : terminal;
  return [...steps.slice(0, index), ...additions, ...steps.slice(index)];
}

export function facultyWordingPrompt(step) {
  return `Rephrase the faculty-authored instructions below for MB 304L students. Use clear, detailed, plain English based only on the supplied facts. Preserve the actions, their order, anatomical terms, measurements, specimen position, tools and every safety warning. Do not invent procedural actions or claim scientific validation. Flag missing or ambiguous details for faculty clarification. Return suggested wording for the instructions only. A faculty member will compare and accept the suggestion before saving.\n\nStep: ${step.title}\nFaculty instructions:\n${step.description}\n\nLearner task: ${step.prompt}\nNext action: ${step.action}`;
}

export function acceptFacultySuggestion(steps, id, suggestion) {
  if (!suggestion.trim() || suggestion.length > 5000) throw new Error('Paste a suggestion of no more than 5,000 characters.');
  return steps.map(step => step.id === id ? { ...step, description: suggestion.trim() } : step);
}
