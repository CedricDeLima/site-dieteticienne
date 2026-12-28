'use strict';
// Synthetic DOM and HTTP responses; no actual network or personal data.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const source = fs.readFileSync(path.join(__dirname, '../questionnaire.js'), 'utf8');

function fakeElement(extra = {}) {
  return {disabled: false, textContent: '', hidden: false, focus() {}, ...extra};
}
function createApp(available, postResults = [], women = false) {
  const handlers = {};
  const inputs = [
    fakeElement({name: 'nom', type: 'text', value: ''}),
    fakeElement({name: 'q1_5', type: 'checkbox', value: 'A', checked: false}),
    fakeElement({name: 'q1_5', type: 'checkbox', value: 'B', checked: false}),
    fakeElement({name: 'q2_1', type: 'radio', value: 'Oui', checked: false}),
    fakeElement({name: 'q2_1', type: 'radio', value: 'Non', checked: false}),
    fakeElement({name: 'privacy_read', type: 'checkbox', value: 'on', checked: false})
  ];
  if (women) {
    inputs[1].name = inputs[2].name = 'situation';
    inputs[2].dataset = {exclusive: 'true'};
    inputs[3].name = inputs[4].name = 'diagnostic';
  }
  inputs.privacy_read = inputs[5];
  const sections = [inputs.slice(0, 3), inputs.slice(3, 5)].map(controls => ({querySelectorAll: () => controls}));
  const form = {
    elements: inputs,
    dataset: women ? {endpoint: 'api/questionnaire-sante-femme.php'} : {},
    querySelectorAll: selector => selector.startsWith('.questionnaire-section') ? sections : inputs,
    addEventListener: (event, handler) => {handlers[event] = handler;},
    reportValidity: () => true,
    reset: () => {for (const input of inputs) {if (['checkbox','radio'].includes(input.type)) input.checked = false; else input.value = '';}}
  };
  const dom = {
    'questionnaire-form': form, 'questionnaire-fields': fakeElement({disabled: true}),
    'questionnaire-send': fakeElement({disabled: true}), 'questionnaire-status': fakeElement(),
    'questionnaire-availability': fakeElement(), 'questionnaire-privacy-extra': fakeElement({hidden: true}),
    'questionnaire-progress': fakeElement({value: 0, parentElement: {hidden: true}}),
    'questionnaire-progress-text': fakeElement(), 'date_naissance': fakeElement()
  };
  const sent = [];
  const fetch = async (endpoint, opts) => {
    assert.equal(endpoint, women ? 'api/questionnaire-sante-femme.php' : 'api/questionnaire.php');
    if (opts.method === 'POST') {
      sent.push(JSON.parse(opts.body));
      const reply = postResults.shift();
      return {ok: reply === 'accepted', json: async () => ({code: reply})};
    }
    return {ok: available, json: async () => ({available, privacy_notice: 'Notice fictive'})};
  };
  vm.runInNewContext(source, {document: {getElementById: id => dom[id]}, fetch, Date});
  return {handlers, inputs, dom, sent};
}
(async () => {
  const closed = createApp(false);
  await new Promise(setImmediate);
  assert.equal(closed.dom['questionnaire-send'].disabled, true);
  assert.equal(closed.dom['questionnaire-fields'].disabled, true);
  await closed.handlers.submit({preventDefault() {}});
  assert.equal(closed.sent.length, 0);
  const app = createApp(true, ['send_failed', 'accepted']);
  await new Promise(setImmediate);
  assert.equal(app.dom['questionnaire-send'].disabled, false);
  assert.equal(app.dom['questionnaire-privacy-extra'].hidden, false);
  app.inputs[0].value = 'Exemple';
  app.inputs[1].checked = app.inputs[2].checked = true;
  app.inputs[4].checked = app.inputs[5].checked = true;
  app.handlers.input();
  assert.equal(app.dom['questionnaire-progress'].value, 2);
  const event = {preventDefault() {}};
  await app.handlers.submit(event);
  assert.equal(app.inputs[0].value, 'Exemple');
  assert.equal(app.dom['questionnaire-send'].disabled, false);
  assert.deepEqual(app.sent[0], {version: 1, privacy_read: true, answers: {nom: 'Exemple', q1_5: ['A','B'], q2_1: 'Non'}});
  await app.handlers.submit(event);
  assert.equal(app.inputs[0].value, '');
  assert.equal(app.dom['questionnaire-send'].disabled, true);
  assert.match(app.dom['questionnaire-status'].textContent, /Merci/);
  await app.handlers.submit(event);
  assert.equal(app.sent.length, 2);
  const unavailableWomen = createApp(false, [], true);
  await new Promise(setImmediate);
  assert.equal(unavailableWomen.dom['questionnaire-send'].disabled, true);
  await unavailableWomen.handlers.submit(event);
  assert.equal(unavailableWomen.sent.length, 0);
  const female = createApp(true, ['send_failed', 'accepted'], true);
  await new Promise(setImmediate);
  assert.equal(female.dom['questionnaire-send'].disabled, false);
  female.inputs[0].value = 'Exemple';
  female.inputs[1].checked = true;
  female.inputs[2].checked = true;
  female.handlers.input({target: female.inputs[2]});
  assert.equal(female.inputs[1].checked, false);
  female.inputs[1].checked = true;
  female.handlers.input({target: female.inputs[1]});
  assert.equal(female.inputs[2].checked, false);
  female.inputs[4].checked = female.inputs[5].checked = true;
  await female.handlers.submit(event);
  assert.equal(female.inputs[0].value, 'Exemple');
  assert.deepEqual(female.sent[0], {version: 1, privacy_read: true, answers: {nom: 'Exemple', situation: ['A'], diagnostic: 'Non'}});
  await female.handlers.submit(event);
  assert.equal(female.dom['questionnaire-send'].disabled, true);
  assert.equal(female.inputs[0].value, '');
  console.log('Questionnaire client checks passed (both profiles)');
})().catch(err => {console.error(err); process.exitCode = 1;});
