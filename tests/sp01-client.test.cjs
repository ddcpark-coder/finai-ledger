const test = require('node:test');
const assert = require('node:assert/strict');
const vm = require('node:vm');
const fs = require('node:fs');
const path = require('node:path');

test('SP01 session, typed POS, retry, MRP, production and serials, source, tenant switch', async () => {
  function element(tag='') {
    return {
      children: [], append(child) { this.children.push(child); },
      replaceChildren() { this.children = []; }, focus() {}, reset() {},
      tag, setAttribute(name,value) { this[name]=value; },
      querySelector(selector) {
        if (selector.startsWith(':scope > .')) return this.children.find(c=>c.className===selector.slice(10)) || null;
        return this.children.find(c=>c.tag===selector) || element(selector);
      },
      querySelectorAll(selector) {
        if (selector===':scope > label > input') return this.children.filter(c=>c.tag==='label').map(c=>c.children[0]);
        return this.children.flatMap(c=>[...(c.tag===selector?[c]:[]),...c.querySelectorAll(selector)]);
      }
    };
  }
  const slots = {};
  const form = element();
  form.elements = {lot:{parentElement:{}},channel:{value:'pos'},source_key:{parentElement:{}}};
  const getElementById = id => slots[id] ??= element();
  const bom = {units:2,lines:[{sku:'A',per_unit:3}]};
  let complete = false;
  let id = 4;
  const items = [];
  const ctx = vm.createContext({
    document:{querySelector:()=>form,getElementById,createElement:element,cookie:'XSRF-TOKEN=demo%3D'},
    FormData:class { *[Symbol.iterator]() { yield* Object.entries({channel:'pos',sku:'P',quantity:'3',unit_cents:'5',event_key:'E'}); }},
    async fetch(url, options) {
      const send = data => ({ok:true,json:async()=>({data})});
      if (url === '/api/me/active-company') return send({id,name:'QA',permissions:['orders.read','ledger.read']});
      if (url === '/api/me') return send({id:9});
      if (url === '/sanctum/csrf-cookie') return send(null);
      const base = '/api/companies/4/demo/sp01';
      if (url === base + '/trialBalance') return send({debit_cents:0,credit_cents:0,pending:1,posted:0,accounts:[]});
      if (url === base + '/ledger') return send({debit_cents:50,credit_cents:50,
        accounts:[{account:'310',debit_cents:50,credit_cents:0}],
        sources:[{source:'GR:R',entries:[{debit:'310',credit:'220',amount_cents:50}]}]});
      if (url === base) return send({items,net_cents:items[0]?.signed_cents || 0,errors:[]});
      assert.equal(options.headers['X-XSRF-TOKEN'],'demo=');
      const data = JSON.parse(options.body);
      const preview = {...bom,items:[],complete,cost_cents:0,digest:'a'.repeat(64)};
      if (url === base + '/posAttempt') {
        assert.deepEqual(data,{attempt:'SYN-CHECK'});
        return send({attempt:data.attempt,amount_cents:123,status:'pending_review',next_action:'reconcile_original',
          demo_only:true,automatic_payment_retry:false,posting_authorized:false,
          history:[{actor:9,outcome:'timeout',digest:'a'.repeat(64)}]});
      }
      if (url === base + '/statement') {
        assert.deepEqual(data,{period:'2026-12',statement:'S1',lines:[{reference:'IS',direction:'in',amount_cents:488}]});
        return send({period:data.period,receivable_cents:0,payable_cents:0,items:[],entries:[]});
      }
      if (url === base + '/statements') return send({...data,assets_cents:488,liabilities_cents:188,equity_cents:300,
        revenue_cents:500,expense_cents:200,result_cents:300,accounts:[]});
      if (url === base + '/invoice') {
        assert.deepEqual(data,{period:'2026-12',document:'IS',kind:'issued',advance:'AD',net_cents:500,vat_bps:2200});
        return send({...data,tax_cents:110,gross_cents:610,due_cents:488,entries:[]});
      }
      if (url === base + '/closePeriod') return send({...data,closed:true,items:[],accounts:[],
        revenue_cents:500,expense_cents:200,result_cents:300,debit_cents:610,credit_cents:610});
      if (url === base + '/postLedger') return send({debit_cents:50,credit_cents:50,pending:0,posted:1,accounts:[]});
      if (url === base + '/recovery') return send({verified:true,tables:5,rows:17,digest:'f'.repeat(64)});
      if (url === base + '/documents') return send({items:[{document:'D1',version:0}]});
      if (url === base + '/document') return send({document:'D1',version:0,snapshot:{sku:'A'},notes:[]});
      if (url === base + '/procurement') return send({document:'D1',partner:'SUP',status:'partial',total_cents:50,
        lines:[{sku:'A',quantity:2,received:1,remaining:1}],
        receipts:[{receipt:'R',source:'GR:R',sku:'A',lot:'L1',quantity:1,unit_cents:50}]});
      if (url === base + '/traceSerial') return send({serial:'SN2',document:'D1',sku:'FG',lot:'FG1',
        sales:[{event_key:'P1',signed_cents:200,channel:'pos',cost_cents:60,margin_cents:140}],
        availability:'sold',active_sale:'P1',net_cents:200,cost_cents:60,margin_cents:140,
        materials:[],history:[],unit_cents:60});
      if (url === base + '/plan') return send(preview);
      if (url === base + '/savePlan') {
        assert.deepEqual(data,{...bom,digest:preview.digest,document:'D1'});
        return send({document:'D1',plan:preview,changed:false});
      }
      if (url === base + (complete ? '/issue' : '/purchase')) {
        assert.deepEqual(data,{document:'D1'});
        return send({document:'D1',material_cents:0,lines:[{sku:'A',quantity:6}]});
      }
      if (url === base + '/startOrder') {
        assert.deepEqual(data,{document:'D1',sku:'FG'});
        return send({document:'D1',sku:'FG',status:'started',units:2,total_cents:120});
      }
      if (url === base + '/inspectOrder') {
        assert.deepEqual(data,{document:'D1',decision:'pass',reference:'QC1'});
        return send({document:'D1',sku:'FG',status:'pass',units:2,total_cents:120});
      }
      if (url === base + '/finishOrder') {
        assert.deepEqual(data,{document:'D1',serials:['SN1','SN2']});
        return send({document:'D1',sku:'FG',status:'finished',units:2,total_cents:120,serials:data.serials});
      }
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
  const root=slots.materials.children[0];
  root.querySelector(':scope > .addPart').onclick();
  for (const [i,value] of ['KIT','2','X','3'].entries()) slots.materials.querySelectorAll('input')[i].value=value;
  assert.equal(JSON.stringify(ctx.materialLines(slots.materials)),
    JSON.stringify([{sku:'KIT',per_unit:2,components:[{sku:'X',per_unit:3}]}]));
  form.onsubmit({preventDefault(){}});
  await flush();
  const retry = slots.items.children[0].children.at(-1);
  assert.equal(retry.textContent,'Ponovi E');
  await retry.onclick();
  assert.match(slots.net.textContent,/0,15/);
  items.push({...items[0],event_key:'R',channel:'rma',source_key:'E',signed_cents:-15});
  await slots.refresh.onclick();
  assert.equal(slots.items.children[1].children.at(-1).href,'#event-E');
  for (const available of [false,true]) {
    complete = available;
    await ctx.run('/plan',bom);
    const save = slots.planResult.children.at(-1);
    save.children[0].children[0].value = 'D1';
    save.onsubmit({preventDefault(){}});
    await flush();
    await slots.planResult.children.at(-1).onclick();
    assert.equal(slots.planResult.children[0].textContent,
      complete ? 'Izdaja materiala · D1' : 'Osnutek nabave · D1');
  }
  const submit = async entries => {
    const box = slots.production.children.at(-1);
    entries.forEach((value,i) => box.children[0].children[i+1].children[0].value = value);
    box.onsubmit({preventDefault(){}});
    await flush();
  };
  await submit(['FG']);
  await submit(['QC1','pass']);
  await submit(['SN1\nSN2']);
  assert.equal(slots.production.children[0].textContent,'D1 · Zaključeno');
  assert.equal(slots.production.children.at(-1).children[1].children[0].textContent,'SN2');
  await ctx.run('/traceSerial',{serial:'SN2'});
  assert.match(slots.production.children[3].textContent,/marža 1,40/);
  assert.equal(slots.production.children[5].textContent,'Pripravi vračilo izdelka');
  await ctx.run('/procurement',{document:'D1'});
  assert.equal(slots.procurementResult.children[0].textContent,'D1 · Delno prevzeto');
  assert.match(slots.procurementResult.children.at(-1).textContent,/GR:R/);
  await slots.ledger.onclick();
  assert.match(slots.journal.children.at(-1).children[1].textContent,/V breme 310.*v dobro 220/);
  await slots.trialBalance.onclick();
  assert.match(slots.journal.children[1].textContent,/čaka 1/);
  await slots.postLedger.onclick();
  assert.match(slots.journal.children[1].textContent,/Poknjiženo 1/);
  await slots.recovery.onclick();
  assert.match(slots.journal.children[1].textContent,/vrstice · 17/);
  await ctx.searchDocuments();
  await slots.docView.children[1].onclick();
  assert.equal(slots.docView.children[0].textContent,'D1 · različica 0');
  slots.financePeriod.value = '2026-12';
  slots.financePeriod.reportValidity = () => true;
  slots.invoiceKind.value = 'issued';
  getElementById('invoiceId').value = 'IS';
  getElementById('invoiceNet').value = '500';
  slots.taxMode.value = 'auto';
  slots.vatRate.value = '22';
  slots.advanceKey.value = 'AD';
  slots.invoiceForm.onsubmit({preventDefault(){}});
  await flush();
  assert.match(slots.financeView.children[0].children[1].textContent,/za plačilo 4,88/);
  slots.bankLines.value = 'IS;in;488';
  getElementById('bankKey').value = 'S1';
  slots.bankForm.onsubmit({preventDefault(){}});
  await flush();
  assert.match(slots.financeView.children[1].textContent,/Terjatve 0,00/);
  slots.statements.onclick();
  await flush();
  assert.match(slots.financeView.children[1].textContent,/Sredstva 4,88/);
  await ctx.run('/closePeriod',{period:'2026-12'});
  assert.equal(slots.financeView.children[0].textContent,'2026-12 · zaključeno');
  assert.equal(slots.posPanel.hidden,false);
  slots.posKey.value='SYN-CHECK';
  await slots.posLookup.onsubmit({preventDefault(){}});
  assert.match(slots.posResult.children[0].textContent,/Čaka na neodvisni pregled/);
  assert.match(slots.posResult.children[1].textContent,/1,23/);
  assert.match(slots.posResult.children[3].textContent,/knjiženje niso dovoljeni/);
  id++;
  await slots.refresh.onclick();
  assert.equal(slots.posResult.children.length,0);
  assert.equal(slots.posKey.value,'');
  assert.equal(slots.posPanel.hidden,true);
  assert.equal(slots.workspace.hidden,true);
  assert.equal(slots.production.children.length,0);
  assert.equal(slots.journal.children.length,0);
  assert.equal(slots.docView.children.length,0);
  assert.equal(slots.financeView.children.length,0);
  assert.equal(slots.financePeriod.value,'');
  assert.equal(slots.purchaseKey.value,'');
  assert.equal(slots.documentKey.value,'');
  assert.equal(slots.planResult.children.length,0);
  assert.equal(slots.items.children.length,0);
});
