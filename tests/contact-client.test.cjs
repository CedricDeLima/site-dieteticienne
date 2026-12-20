'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const source = fs.readFileSync(require('node:path').join(__dirname, '../contact.js'), 'utf8');
const flush = () => new Promise(resolve => setImmediate(resolve));

function setup(origin, responses) {
  const calls = [];
  const controls = {
    'contact-fields': { disabled: true },
    'contact-status': { hidden: false, textContent: '', dataset: {}, focus() { this.focused = true; } },
    'contact-success': { hidden: true, focus() { this.focused = true; } },
    'contact-ack': { hidden: true, textContent: '' }
  };
  const button = { disabled: false };
  const ack = { disabled: false, label: { hidden: false }, closest() { return this.label; } };
  const values = new Map([['name','Émilie Test'],['email','test@example.invalid'],['phone',''],['topic','ateliers'],['message','  Quels sont les tarifs ?\nMerci !  '],['website',''],['ack','1']]);
  const form = {
    elements: { namedItem: () => ack },
    querySelector: () => button,
    getAttribute: () => 'api/contact.php',
    addEventListener(_type, listener) { this.submit = listener; },
    reportValidity: () => true,
    setAttribute() {},
    removeAttribute() {},
    reset() { this.didReset = true; }
  };
  controls['contact-form'] = form;
  const response = (status, data, type='application/json') => ({ status, ok: status>=200&&status<300,
    headers: { get: () => type }, json: async () => data });
  vm.runInNewContext(source, {
    document: { getElementById: id => controls[id] },
    window: { location: { origin, href: origin+'/index.html' } },
    URL, AbortController, setTimeout, clearTimeout,
    FormData: class { get(key) { return ack.disabled && key==='ack' ? null : values.get(key); } },
    fetch: async (url, opts) => {
      calls.push({url, opts});
      const next = responses.shift();
      if (next instanceof Error) throw next;
      if (!next) throw new Error('unexpected network call');
      return response(...next);
    }
  });
  return { calls, controls, form, ack, submit: () => form.submit({preventDefault(){}}) };
}

(async () => {
  const good = [200,{ok:true,available:true,ack_enabled:true}];
  const preview = setup('https://cedricdelima.github.io', []);
  await flush(); await preview.submit();
  assert.equal(preview.calls.length,0);
  assert.equal(preview.controls['contact-fields'].disabled,true);

  const off = setup('https://www.emi-nutrition.fr', [[503,{ok:false,code:'unavailable'}]]);
  await flush(); await off.submit();
  assert.equal(off.calls.length,1);
  assert.equal(off.controls['contact-fields'].disabled,true);

  const successful = setup('https://www.emi-nutrition.fr',[good,[200,{ok:true,code:'accepted',ack_sent:true}]]);
  await flush();
  assert.equal(successful.controls['contact-fields'].disabled,false);
  await successful.submit();
  assert.equal(successful.calls.length,2);
  assert.equal(successful.calls[1].opts.method,'POST');
  assert.equal(successful.calls[1].url,'https://www.emi-nutrition.fr/api/contact.php');
  const body = JSON.parse(successful.calls[1].opts.body);
  assert.deepEqual(Object.keys(body),['name','email','phone','topic','message','website','ack']);
  assert.equal(body.ack,true);
  assert.equal(body.message,'Quels sont les tarifs ?\nMerci !');
  assert.equal(successful.controls['contact-success'].hidden,false);
  assert.equal(successful.form.didReset,true);

  const ackFailed = setup('https://www.emi-nutrition.fr',[good,[200,{ok:true,code:'accepted',ack_sent:false}]]);
  await flush(); await ackFailed.submit();
  assert.equal(ackFailed.controls['contact-success'].hidden,false);
  assert.match(ackFailed.controls['contact-ack'].textContent,/n’a pas pu/);

  const failed = setup('https://www.emi-nutrition.fr',[good,[502,{ok:false,code:'send_failed'}]]);
  await flush(); await failed.submit();
  assert.equal(failed.controls['contact-success'].hidden,true);
  assert.equal(failed.form.didReset,undefined);
  assert.match(failed.controls['contact-status'].textContent,/n’a pas pu être confirmé/);

  const limited = setup('https://www.emi-nutrition.fr',[good,[429,{ok:false,code:'rate_limited'}]]);
  await flush(); await limited.submit();
  assert.match(limited.controls['contact-status'].textContent,/Trop de tentatives/);

  const network = setup('https://www.emi-nutrition.fr',[good,new Error('network')]);
  await flush(); await network.submit();
  assert.equal(network.controls['contact-success'].hidden,true);
  assert.match(network.controls['contact-status'].textContent,/Ne renvoyez pas immédiatement/);

  const noAck = setup('https://emi-nutrition.fr',[[200,{ok:true,available:true,ack_enabled:false}],[200,{ok:true,code:'accepted',ack_sent:false}]]);
  await flush(); await noAck.submit();
  assert.equal(noAck.ack.disabled,true);
  assert.equal(JSON.parse(noAck.calls[1].opts.body).ack,false);
  assert.equal(noAck.controls['contact-ack'].hidden,true);
  console.log('8 scénarios client validés, sans aucun envoi réel.');
})().catch(err=>{ console.error(err); process.exitCode=1; });
