const test = require('node:test');
const assert = require('node:assert/strict');
const vm = require('node:vm');
const fs = require('node:fs');
const path = require('node:path');

test('SP01 session, typed POS, retry, source, tenant switch', async () => {
  function element() {
    return {
      children: [], append(child) { this.children.push(child); },
      replaceChildren() { this.children = []; }, focus() {}, reset() {},
      querySelector() { return element(); }
    };
  }
  const slots = {};
  const form = element();
  form.elements = {lot:{parentElement:{}},channel:{value:'pos'},source_key:{parentElement:{}}};
  const getElementById = id => slots[id] ??= element();
  let id = 4;
  const items = [];
  const ctx = vm.createContext({
    document:{querySelector:()=>form,getElementById,createElement:element,cookie:'XSRF-TOKEN=demo%3D'},
    FormData:class { *[Symbol.iterator]() { yield* Object.entries({channel:'pos',sku:'P',quantity:'3',unit_cents:'5',event_key:'E'}); }},
    async fetch(url, options) {
      const send = data => ({ok:true,json:async()=>({data})});
      if (url === '/api/me/active-company') return send({id,name:'QA'});
      if (url === '/sanctum/csrf-cookie') return send(null);
      const base = '/api/companies/4/demo/sp01';
      if (url === base) return send({items,net_cents:items[0]?.signed_cents || 0,errors:[]});
      assert.equal(options.headers['X-XSRF-TOKEN'],'demo=');
      const data = JSON.parse(options.body);
      if (url === base + '/events') {
        assert.deepEqual(data,{channel:'pos',sku:'P',quantity:3,unit_cents:5,event_key:'E'});
        items.push({...data,status:'failed',error_code:'LEDGER_REJECTED',attempts:1});
      } else {
        assert.equal(url,base+'/retry');
        assert.deepEqual(data,{event_key:'E'});
        Object.assign(items[0],{status:'processed',attempts:2,signed_cents:15});
      }
      return send(items[0]);
    }
  });
  const flush = () => new Promise(resolve=>setImmediate(resolve));
  vm.runInContext(fs.readFileSync(path.join(__dirname,'../public/sp01/commerce.js'),'utf8'),ctx);
  await flush();
  form.onsubmit({preventDefault(){}});
  await flush();
  const retry = slots.items.children[0].children.at(-1);
  assert.equal(retry.textContent,'Ponovi E');
  await retry.onclick();
  assert.match(slots.net.textContent,/0,15/);
  items.push({...items[0],event_key:'R',channel:'rma',source_key:'E',signed_cents:-15});
  await slots.refresh.onclick();
  assert.equal(slots.items.children[1].children.at(-1).href,'#event-E');
  id++;
  await slots.refresh.onclick();
  assert.equal(slots.workspace.hidden,true);
  assert.equal(slots.items.children.length,0);
});
