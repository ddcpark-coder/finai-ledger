'use strict';
const byId = id => document.getElementById(id);
const form = document.querySelector('form');
const fields = form.elements;
const channels = {commerce:'Spletna trgovina',pos:'Blagajna',rma:'Vračilo'};
const eur = new Intl.NumberFormat('sl-SI', {style:'currency', currency:'EUR'});
const money = cents => eur.format(cents / 100);
let companyId;
let cursor = 0;
let busy = false;
let shopEnabled = false;

function toggleSource() {
  const receive = fields.channel.value === 'receive';
  byId('warehouseLabel').hidden = byId('warehouseId').disabled = !receive || !shopEnabled;
  byId('serial').disabled = receive;
  const serialized = !receive && !!byId('serial').value;
  fields.lot.required = receive || (serialized && fields.channel.value !== 'rma');
  if (fields.quantity) {
    fields.quantity.max = serialized ? 1 : 10000;
    if (serialized) fields.quantity.value = '1';
  }
  fields.lot.parentElement.hidden = fields.lot.disabled = fields.channel.value === 'rma';
  fields.source_key.parentElement.hidden = fields.source_key.disabled = fields.channel.value !== 'rma';
}
fields.channel.onchange = toggleSource;
byId('serial').oninput = toggleSource;
toggleSource();

async function call(path, body) {
  const headers = {Accept:'application/json'};
  const options = {headers, credentials:'same-origin', cache:'no-store', redirect:'error'};
  if (body) {
    await fetch('/sanctum/csrf-cookie', options).then(check);
    const token = document.cookie.split('; ').find(x => x.startsWith('XSRF-TOKEN='));
    if (!token) throw new Error('CSRF');
    headers['X-XSRF-TOKEN'] = decodeURIComponent(token.slice(11));
    headers['Content-Type'] = 'application/json';
    options.method = 'POST';
    options.body = JSON.stringify(body);
  }
  const response = await fetch(path, options);
  check(response);
  return (await response.json()).data;
}
function check(response) {
  if (!response.ok) throw new Error(String(response.status));
}
function add(parent, type, text) {
  const el = document.createElement(type);
  el.textContent = text;
  parent.append(el);
  return el;
}
function show(report, focusKey) {
  byId('first').hidden = !cursor;
  byId('next').hidden = !report.next_cursor;
  byId('next').onclick = () => run('', null, report.next_cursor);
  byId('first').onclick = () => run('', null, 0);
  const items = byId('items');
  items.replaceChildren();
  byId('net').textContent = money(report.net_cents);
  if (!report.items.length) add(items,'p','Še ni dogodkov.');
  for (const row of report.items) {
    const card = add(items, 'details', '');
    card.id = 'event-' + row.event_key;
    const failed = row.status === 'failed';
    const summary = add(card, 'summary', [row.event_key, channels[row.channel],
      failed ? 'Neuspešno' : money(row.signed_cents)].join(' · '));
    add(card,'p',row.sku + ' · ' + row.quantity + ' × ' + money(row.unit_cents) + ' · Število poskusov ' + row.attempts);
    if (row.serial) {
      const trace = add(card,'button','Sled izdelka ' + row.serial);
      trace.onclick = () => run('/traceSerial',{serial:row.serial});
      if (Number.isSafeInteger(row.margin_cents)) {
        add(card,'p','Strošek ' + money(row.cost_cents) + ' · marža ' + money(row.margin_cents));
      }
    }
    if (row.lot) add(card,'p','LOT · ' + row.lot);
    if (row.source_key) {
      const link = add(card,'a','Izvorna prodaja ' + row.source_key);
      link.href = '#event-' + encodeURIComponent(row.source_key);
      link.onclick = () => {
        const original = byId('event-' + row.source_key);
        if (original) {
          original.open = true;
          original.querySelector('summary').focus();
        } else byId('status').textContent = 'Izvor ni v trenutnem prikazu.';
      };
    }
    if (failed) {
      add(card,'p','Napaka · ' + row.error_code);
      if (row.attempts < 3 && ['SOURCE_PENDING','LEDGER_REJECTED'].includes(row.error_code)) {
        const retry = add(card,'button','Ponovi ' + row.event_key);
        retry.onclick = () => run('/retry', {event_key:row.event_key});
      }
    }
    if (row.event_key === focusKey) {
      card.open = true;
      summary.focus();
    }
  }
  const errors = byId('errors');
  errors.replaceChildren();
  if (!report.errors.length) add(errors,'li','Brez napak.');
  for (const entry of report.errors) {
    add(errors,'li',entry.event_key + ' · poskus ' + entry.attempt + ' · ' + entry.error_code);
  }
}
const plan = byId('plan');
const resultPanel = byId('planResult');
const more = byId('more');
const materials = byId('materials');
function clearPlan() {
  resultPanel.replaceChildren();
}
function refreshTree(container=materials,prefix='') {
  const full=materials.querySelectorAll('fieldset').length>=100;
  more.disabled=full || materials.children.length>=30;
  Array.from(container.children).forEach((row,i)=>{
    const code=prefix+(i+1);
    row.querySelector('legend').textContent=(prefix?'Komponenta ':'Material ')+code;
    const sub=row.querySelector(':scope > .components');
    const plus=row.querySelector(':scope > .addPart');
    if (plus) {
      plus.disabled=full;
      plus.setAttribute('aria-label','Dodaj komponento v vrstico '+code);
    }
    const remove=row.querySelector(':scope > .removePart');
    if (remove) remove.textContent=(prefix?'Odstrani komponento ':'Odstrani material ')+code;
    if (sub) refreshTree(sub,code+'.');
  });
}
function addMaterial(container=materials,depth=1,origin=more) {
  if ((depth===1 && materials.children.length>=30) || materials.querySelectorAll('fieldset').length>=100) return;
  clearPlan();
  const row=add(container,'fieldset','');
  row.className='grid';
  add(row,'legend','');
  const sku=add(add(row,'label','Oznaka SKU'),'input','');
  Object.assign(sku,{required:true,maxLength:64,pattern:'[A-Za-z0-9_\\-]{1,64}'});
  const amount=add(add(row,'label',depth===1?'Poraba na izdelek':'Poraba na sestav'),'input','');
  Object.assign(amount,{required:true,type:'number',min:1,max:10000});
  if (depth>1 || container.children.length>1) {
    const remove=add(row,'button','');
    remove.type='button';
    remove.className='removePart';
    remove.onclick=()=>{
      row.remove();
      clearPlan();
      refreshTree();
      origin.focus();
    };
  }
  if (depth<5) {
    const plus=add(row,'button','Dodaj komponento');
    plus.type='button';
    plus.className='addPart';
    const sub=add(row,'div','');
    sub.className='components';
    plus.onclick=()=>addMaterial(sub,depth+1,plus);
  }
  refreshTree();
  if (depth>1 || container.children.length>1) sku.focus();
}
function materialLines(container) {
  return Array.from(container.children,row=>{
    const [sku,amount]=row.querySelectorAll(':scope > label > input');
    const line={sku:sku.value,per_unit:Number(amount.value)};
    const sub=row.querySelector(':scope > .components');
    if (sub?.children.length) line.components=materialLines(sub);
    return line;
  });
}
more.onclick=()=>addMaterial();
addMaterial();
plan.oninput=clearPlan;
plan.onsubmit=event=>{
  event.preventDefault();
  const lines=materialLines(materials);
  run('/plan',{units:Number(byId('units').value),lines});
};
function showPlan(data, saved) {
  add(resultPanel,'h3',data.complete ? 'Material je na voljo' : 'Primanjkljaj materiala');
  add(resultPanel,'strong','Strošek razpoložljivega materiala · ' + money(data.cost_cents));
  for (const item of data.items) {
    add(resultPanel,'h4',item.sku + ' · ' + money(item.cost_cents));
    add(resultPanel,'p','Potrebno ' + item.required + ' · razpoložljivo ' + item.allocated + ' · manjka ' + item.shortage);
    const list = add(resultPanel,'ul','');
    for (const lot of item.lots) {
      add(list,'li','LOT ' + lot.lot + ' · prevzem ' + lot.source + ' · ' + lot.quantity + ' × ' + money(lot.unit_cents));
    }
  }
  if (!saved) {
    const save = add(resultPanel,'form','');
    save.className = 'grid';
    const key = add(add(save,'label','Oznaka načrta'),'input','');
    Object.assign(key,{required:true,maxLength:64,pattern:'[A-Za-z0-9_\\-]{1,64}',autocomplete:'off'});
    add(save,'button','Shrani načrt');
    save.onsubmit = event => {
      event.preventDefault();
      run('/savePlan',{units:data.units,lines:data.lines,digest:data.digest,document:key.value});
    };
  } else {
    add(resultPanel,'p','Shranjen načrt · ' + saved.document);
    if (saved.changed) {
      add(resultPanel,'strong','Zaloga se je spremenila. Ponovite izračun in uporabite novo oznako načrta.');
    } else {
      const action = add(resultPanel,'button',data.complete ? 'Izdaj material' : 'Pripravi osnutek nabave');
      action.type = 'button';
      action.onclick = () => run(data.complete ? '/issue' : '/purchase',{document:saved.document});
    }
  }
  resultPanel.focus();
}
function showDocument(path, result) {
  add(resultPanel,'h3',(path === '/issue' ? 'Izdaja materiala' : 'Osnutek nabave') + ' · ' + result.document);
  if (path === '/issue' && Number.isSafeInteger(result.material_cents)) {
    add(resultPanel,'strong','Strošek materiala · ' + money(result.material_cents));
  }
  const lines = add(resultPanel,'ul','');
  for (const line of result.lines) {
    add(lines,'li',[line.sku, line.lot, line.source, line.quantity ?? line.shortage].filter(v => v != null).join(' · '));
  }
  resultPanel.focus();
}
const production = byId('production');
const lookup = byId('lookup');
const documentKey = byId('documentKey');
const orderPaths = ['/order','/startOrder','/inspectOrder','/finishOrder'];
lookup.onsubmit = event => {
  event.preventDefault();
  run(event.submitter?.value || '/order',{document:documentKey.value});
};
documentKey.oninput = () => production.replaceChildren();
function orderForm(title, parent = production) {
  const box = add(parent,'form','');
  box.autocomplete = 'off';
  const group = add(box,'fieldset','');
  add(group,'legend',title);
  group.className = 'grid';
  return {box,group};
}
function codeField(parent,label,required=true) {
  const field = add(add(parent,'label',label),'input','');
  return Object.assign(field,{required,maxLength:64,pattern:'[A-Za-z0-9_\\-]{1,64}'});
}
function startForm(doc) {
  documentKey.value = doc;
  const {box,group} = orderForm('Nova proizvodnja · ' + doc);
  const sku = codeField(group,'SKU končnega izdelka');
  const partner = codeField(group,'Šifra kooperanta (neobvezno)',false);
  const cost = add(add(group,'label','Strošek kooperanta (centi EUR)'),'input','');
  Object.assign(cost,{type:'number',min:0,max:1000000000,disabled:true});
  partner.oninput = () => {
    cost.disabled = !partner.value;
    cost.required = !cost.disabled;
    if (cost.disabled) cost.value = '';
  };
  add(group,'button','Začni proizvodnjo');
  box.onsubmit = event => {
    event.preventDefault();
    const data = {document:doc,sku:sku.value};
    if (partner.value) Object.assign(data,{partner:partner.value,external_cents:Number(cost.value)});
    run('/startOrder',data);
  };
}
function showOrder(order) {
  documentKey.value = order.document;
  const status = {started:'V izdelavi',hold:'Zadržano',pass:'Kakovost potrjena',finished:'Zaključeno'};
  add(production,'h3',order.document + ' · ' + status[order.status]);
  add(production,'p',order.sku + ' · ' + order.units + ' kos · ' + money(order.total_cents));
  if (order.partner) add(production,'p','Kooperant · ' + order.partner);
  const doc = order.document;
  if (order.status === 'started' || order.status === 'hold') {
    add(production,'p','Kontrolo opravi drug uporabnik. Za novo odločitev vnesite oznako kontrolnega zapisnika.');
    const {box,group} = orderForm('Kontrola kakovosti');
    const reference = codeField(group,'Oznaka zapisnika');
    const choice = add(add(group,'label','Odločitev kontrole'),'select','');
    choice.required = true;
    add(choice,'option','Izberite odločitev').value = '';
    if (order.status === 'started') add(choice,'option','Zadrži').value = 'hold';
    add(choice,'option','Potrdi kakovost').value = 'pass';
    add(group,'button','Zabeleži kontrolo');
    box.onsubmit = event => {
      event.preventDefault();
      run('/inspectOrder',{document:doc,decision:choice.value,reference:reference.value});
    };
  } else if (order.status === 'pass') {
    const {box,group} = orderForm('Zaključek proizvodnje');
    const input = add(add(group,'label','Serijske številke (vsaka v svoji vrstici)'),'textarea','');
    Object.assign(input,{required:true,rows:4});
    input.oninput = () => input.setCustomValidity('');
    add(group,'button','Zaključi proizvodnjo');
    box.onsubmit = event => {
      event.preventDefault();
      const serials = input.value.trim().split(/\r?\n/).map(x => x.trim());
      if (serials.length !== order.units || new Set(serials.map(x => x.toUpperCase())).size !== serials.length ||
          serials.some(x => !/^[A-Za-z0-9_-]{1,64}$/.test(x))) {
        input.setCustomValidity('Vnesite ' + order.units + ' različnih oznak do 64 znakov (A–Z, a–z, 0–9, _ ali -).');
        input.reportValidity();
        return;
      }
      run('/finishOrder',{document:doc,serials});
    };
  } else if (order.status === 'finished') {
    add(production,'h4','Serijske številke');
    const serialList = add(production,'ul','');
    for (const serial of order.serials) {
      const button = add(add(serialList,'li',''),'button',serial);
      button.type = 'button';
      button.onclick = () => run('/traceSerial',{serial});
    }
  }
  production.focus();
}
const procurement = byId('procurementResult');
const journal = byId('journal');
const purchaseKey = byId('purchaseKey');
const procurementPaths = ['/partner','/purchaseOrder','/goodsReceipt','/procurement'];
byId('partnerForm').onsubmit = event => {
  event.preventDefault();
  run('/partner',{partner:byId('partnerKey').value,kind:byId('partnerKind').value});
};
byId('purchaseLookup').onsubmit = event => {
  event.preventDefault();
  run(event.submitter?.value || '/procurement',{document:purchaseKey.value});
};
purchaseKey.oninput = () => procurement.replaceChildren();
function purchaseForm(doc) {
  purchaseKey.value = doc;
  const {box,group} = orderForm('Novo naročilo · ' + doc,procurement);
  const partner = codeField(group,'Šifra dobavitelja');
  add(group,'button','Ustvari naročilo');
  box.onsubmit = event => {
    event.preventDefault();
    run('/purchaseOrder',{document:doc,partner:partner.value});
  };
}
function showPurchase(data) {
  purchaseKey.value = data.document;
  const status = {open:'Odprto',partial:'Delno prevzeto',received:'Prevzeto'};
  add(procurement,'h3',data.document + ' · ' + status[data.status]);
  add(procurement,'p',data.partner + ' · vrednost prevzemov ' + money(data.total_cents));
  for (const row of data.lines) {
    add(procurement,'p',row.sku + ' · naročeno ' + row.quantity + ' · prevzeto ' + row.received + ' · ostane ' + row.remaining);
    if (!row.remaining) continue;
    const {box,group} = orderForm('Prevzem · ' + row.sku,procurement);
    const receipt = codeField(group,'Oznaka prevzema');
    const lot = codeField(group,'Prevzeti LOT');
    const qty = add(add(group,'label','Število kosov'),'input','');
    Object.assign(qty,{type:'number',min:1,max:Math.min(row.remaining,10000),required:true});
    const price = add(add(group,'label','Nabavna vrednost enote (centi EUR)'),'input','');
    Object.assign(price,{type:'number',min:1,max:100000000,required:true});
    add(group,'button','Potrdi prevzem ' + row.sku);
    box.onsubmit = event => {
      event.preventDefault();
      run('/goodsReceipt',{document:data.document,receipt:receipt.value,sku:row.sku,
        lot:lot.value,quantity:Number(qty.value),unit_cents:Number(price.value)});
    };
  }
  for (const entry of data.receipts) {
    add(procurement,'p',[entry.receipt,entry.sku,entry.lot,entry.quantity + ' × ' + money(entry.unit_cents),entry.source].join(' · '));
    if (data.status !== 'received') continue;
    const {box,group} = orderForm('Vračilo dobavitelju · ' + entry.receipt,procurement);
    if (entry.serial) add(group,'p','Serijska številka: ' + entry.serial);
    const invoice = codeField(group,'Izvorni knjiženi račun');
    const credit = codeField(group,'Oznaka dobropisa');
    credit.maxLength = 60;
    const qty = add(add(group,'label','Količina za vračilo'),'input','');
    Object.assign(qty,{type:'number',min:1,max:Math.min(entry.quantity,10000),required:true,value:1});
    add(group,'button','Pripravi vračilo');
    box.onsubmit = event => {
      event.preventDefault();
      if (!period.reportValidity()) return;
      const request = {document:data.document,receipt:entry.receipt,sku:entry.sku,lot:entry.lot,
        invoice:invoice.value,credit:credit.value,quantity:Number(qty.value),period:period.value};
      if (entry.serial) request.serial = entry.serial;
      run('/supplierReturnPreview',request);
    };
    add(procurement,'button','Odpri arhiv naročila').onclick = () => run('/document',{document:data.document});
  }
}
byId('ledger').onclick = () => run('/ledger');
byId('postLedger').onclick = () => run('/postLedger',{});
byId('trialBalance').onclick = () => run('/trialBalance');
byId('recovery').onclick = () => run('/recovery',{});
function showLedger(data, trial) {
  add(journal,'h3',trial ? 'Bruto bilanca' : 'Glavna knjiga');
  if (trial) add(journal,'p','Poknjiženo ' + data.posted + ' · čaka ' + data.pending);
  add(journal,'strong','V breme ' + money(data.debit_cents) + ' · v dobro ' + money(data.credit_cents));
  if (data.debit_cents !== data.credit_cents) add(journal,'p','Opozorilo · promet se ne ujema.');
  const accounts = add(journal,'ul','');
  for (const row of data.chart || data.accounts) {
    add(accounts,'li',(row.code ? row.code + ' ' + row.label : [row.account,row.label].filter(Boolean).join(' ')) + ' · breme ' + money(row.debit_cents) + ' · dobro ' + money(row.credit_cents) +
      (Number.isSafeInteger(row.balance_cents) ? ' · saldo ' + money(row.balance_cents) : ''));
  }
  if (trial) return journal.focus();
  add(journal,'h4','Knjižbe po izvoru');
  for (const row of data.sources) {
    const card = add(journal,'details','');
    add(card,'summary',row.source);
    for (const entry of row.entries) {
      add(card,'p','V breme ' + entry.debit + ' · v dobro ' + entry.credit + ' · ' + money(entry.amount_cents));
    }
  }
  journal.focus();
}
function showSerialSales(data) {
  if (!data.availability) return;
  const sold = data.availability === 'sold';
  add(production,'h4',sold ? 'Prodano' : 'Na zalogi');
  add(production,'p','Neto prodaja ' + money(data.net_cents) + ' · strošek ' + money(data.cost_cents) + ' · marža ' + money(data.margin_cents));
  for (const row of data.sales) {
    add(production,'p',[row.event_key,channels[row.channel],row.source_key,money(row.signed_cents),
      'strošek ' + money(row.cost_cents),'marža ' + money(row.margin_cents)].filter(Boolean).join(' · '));
  }
  const sale = data.sales.find(row => row.event_key === data.active_sale);
  if (sold && !sale) return;
  const button = add(production,'button',sold ? 'Pripravi vračilo izdelka' : 'Pripravi prodajo izdelka');
  button.onclick = () => {
    form.reset();
    fields.channel.value = sold ? 'rma' : 'pos';
    fields.sku.value = data.sku;
    fields.lot.value = sold ? '' : data.lot;
    fields.source_key.value = sold ? sale.event_key : '';
    fields.unit_cents.value = sold ? sale.signed_cents : '';
    byId('serial').value = data.serial;
    toggleSource();
    fields.event_key.focus();
  };
}
const docView = byId('docView');
const docQuery = byId('docQuery');
const docPaths = ['/documents','/document','/annotate'];
docQuery.oninput = () => docView.replaceChildren();
function searchDocuments(cursor = 0) {
  const filter = docQuery.value ? {q:docQuery.value} : {};
  if (cursor) filter.after_id = cursor;
  return run('/documents',filter);
}
byId('searchDocs').onsubmit = event => {
  event.preventDefault();
  searchDocuments();
};
function showDocuments(data) {
  add(docView,'h3',data.items.length ? 'Najdeni dokumenti' : 'Ni zadetkov');
  for (const row of data.items) {
    const button = add(docView,'button',row.document + ' · različica ' + row.version);
    button.onclick = () => run('/document',{document:row.document});
    add(docView,'p',row.created_at + ' · ' + row.digest);
  }
  if (data.next_cursor) add(docView,'button','Naslednji dokumenti').onclick = () => searchDocuments(data.next_cursor);
}
function showArchived(data,company) {
  add(docView,'h3',data.document + ' · različica ' + data.version);
  add(docView,'p',data.created_at + ' · ' + data.digest);
  const details = add(docView,'details','');
  add(details,'summary','Izvorni dokument');
  const snapshot = add(details,'pre',JSON.stringify(data.snapshot,null,2));
  snapshot.className = 'snapshot';
  add(docView,'h4','Revizijska sled opomb');
  for (const note of data.notes) {
    add(docView,'strong',note.version + ' · ' + note.key + ' · uporabnik ' + note.actor + ' · ' + note.created_at);
    add(docView,'p',note.note);
  }
  if (company?.permissions?.includes('orders.write')) {
    const {box,group} = orderForm('Nova opomba',docView);
    const key = codeField(group,'Enolični ključ opombe');
    const note = add(add(group,'label','Testna opomba (do 500 znakov)'),'textarea','');
    Object.assign(note,{required:true,maxLength:500});
    add(group,'button','Dodaj opombo');
    box.onsubmit = event => {
      event.preventDefault();
      run('/annotate',{document:data.document,key:key.value,version:data.version,note:note.value.trim()});
    };
  }
  add(docView,'button','Nazaj na zadetke').onclick = () => searchDocuments();
}
const financeView = byId('financeView');
const financePaths = ['/finance','/crmInvoice','/invoice','/closePeriod','/statements','/statement','/openItems'];
const period = byId('financePeriod');
const kinds = {issued:'Izdani račun',received:'Prejeti račun',advance:'Predplačilo',credit:'Dobropis'};
const invoice = byId('invoiceForm');
const kind = byId('invoiceKind');
const taxMode = byId('taxMode');
taxMode.onchange = invoiceMode;
function invoiceMode() {
  const auto = taxMode.value === 'auto';
  byId('rateLabel').hidden = byId('vatRate').disabled = !auto;
  byId('taxLabel').hidden = byId('invoiceTax').disabled = auto;
  byId('creditLabel').hidden = byId('creditSource').disabled = kind.value !== 'credit';
  byId('refundLabel').hidden = byId('refundCredit').disabled = kind.value !== 'credit';
  if (kind.value !== 'credit') byId('refundCredit').checked=false;
  byId('advanceLabel').hidden = byId('advanceKey').disabled = kind.value !== 'issued';
}
kind.onchange = invoiceMode;
invoiceMode();
period.oninput = () => financeView.replaceChildren();
invoice.oninput = () => financeView.replaceChildren();
byId('finance').onclick = () => {
  if (period.reportValidity()) run('/finance',{period:period.value});
};
invoice.onsubmit = event => {
  event.preventDefault();
  if (!period.reportValidity()) return;
  const data = {period:period.value,kind:kind.value,document:byId('invoiceId').value,
    net_cents:Number(byId('invoiceNet').value)};
  if (taxMode.value === 'auto') data.vat_bps = Math.round(Number(byId('vatRate').value) * 100);
  else data.tax_cents = Number(byId('invoiceTax').value);
  if (kind.value === 'credit') {
    data.source = byId('creditSource').value;
    if (byId('refundCredit').checked) data.refund=true;
  }
  if (kind.value === 'issued' && byId('advanceKey').value) data.advance = byId('advanceKey').value;
  run('/invoice',data);
};
for (const name of ['statements','openItems']) {
  byId(name).onclick = () => {
    if (period.reportValidity()) run('/' + name,{period:period.value});
  };
}
const bankForm = byId('bankForm');
const bankLines = byId('bankLines');
bankLines.oninput = () => bankLines.setCustomValidity('');
bankForm.oninput = () => financeView.replaceChildren();
bankForm.onsubmit = event => {
  event.preventDefault();
  if (!period.reportValidity()) return;
  const lines = [];
  for (const raw of bankLines.value.trim().split(/\r?\n/)) {
    const parts = raw.split(';').map(value => value.trim());
    const [reference,direction,cents] = parts;
    if (lines.length >= 100 || Number(cents) > 2000000000 || parts.length !== 3 || !/^[A-Za-z0-9_-]{1,64}$/.test(reference) ||
        !['in','out'].includes(direction) || !/^\d+$/.test(cents) ||
        !Number.isSafeInteger(Number(cents)) || Number(cents) <= 0) {
      bankLines.setCustomValidity('Preverite vrstico ' + (lines.length + 1) + '.');
      bankLines.reportValidity();
      return;
    }
    lines.push({reference,direction,amount_cents:Number(cents)});
  }
  run('/statement',{period:period.value,statement:byId('bankKey').value,lines});
};
function showStatements(data) {
  add(financeView,'h3','Bilanca stanja · ' + data.period);
  add(financeView,'p','Sredstva ' + money(data.assets_cents) + ' · obveznosti ' + money(data.liabilities_cents) + ' · kapital ' + money(data.equity_cents));
  if (data.refund_receivable_cents || data.refund_payable_cents) {
    add(financeView,'p','V saldih so vključena vračila dobaviteljev '+money(data.refund_receivable_cents)+
      ' in vračila kupcem '+money(data.refund_payable_cents)+'.');
  }
  add(financeView,'h3','Izkaz poslovnega izida');
  add(financeView,'p','Prihodki ' + money(data.revenue_cents) + ' · odhodki ' + money(data.expense_cents) + ' · izid ' + money(data.result_cents));
  const list = add(financeView,'ul','');
  for (const row of data.accounts) add(list,'li',row.account + ' · saldo ' + money(row.balance_cents));
}
function showOpenItems(data,company) {
  add(financeView,'h3','Odprte postavke · ' + data.period);
  add(financeView,'strong','Terjatve ' + money(data.receivable_cents) + ' · obveznosti ' + money(data.payable_cents));
  for (const item of data.items) {
    add(financeView,'p',item.document + ' · ' + (item.refund_of ?
      (item.kind==='issued'?'Vračilo dobavitelja (in)':'Vračilo kupcu (out)')+' · račun '+item.refund_of : kinds[item.kind]) + ' · dolgovano ' + money(item.due_cents) +
      ' · plačano ' + money(item.paid_cents) + ' · odprto ' + money(item.open_cents));
    if (item.refund_of && ['orders.read','ledger.read'].every(p=>company?.permissions?.includes(p))) {
      add(financeView,'button','Sled vračila '+item.document).onclick=()=> {
        if (period.value===data.period && companyId===company.id)
          run('/unifiedPreview',{period:data.period,links:[]},cursor,undefined,company.id,item.document);
      };
    }
  }
  const list = add(financeView,'ul','');
  for (const row of data.entries) add(list,'li',[row.statement,row.reference,'breme ' + row.debit,'dobro ' + row.credit,money(row.amount_cents)].join(' · '));
}
function showInvoice(data, expanded) {
  const panel = add(financeView,'details','');
  panel.open = expanded;
  add(panel,'summary',[kinds[data.kind],data.document,money(data.gross_cents)].join(' · '));
  add(panel,'p','Osnova ' + money(data.net_cents) + ' · DDV ' + money(data.tax_cents) + ' · za plačilo ' + money(data.due_cents));
  if (data.source) add(panel,'p','Prvotni račun · ' + data.source);
  if (data.refund_cents) add(panel,'strong','Za vračilo · '+money(data.refund_cents)+' · sklic '+data.document);
  if (data.advance) add(panel,'p','Predplačilo · ' + data.advance);
  for (const entry of data.entries) {
    add(panel,'p','Breme ' + entry.debit + ' · dobro ' + entry.credit + ' · ' + money(entry.amount_cents));
  }
}
function showFinance(data,company) {
  add(financeView,'h3',data.period + (data.closed ? ' · zaključeno' : ' · odprto'));
  add(financeView,'strong','Poslovni izid · ' + money(data.result_cents));
  add(financeView,'p','Prihodki ' + money(data.revenue_cents) + ' · odhodki ' + money(data.expense_cents));
  add(financeView,'p','Breme ' + money(data.debit_cents) + ' · dobro ' + money(data.credit_cents));
  const accounts = add(financeView,'ul','');
  for (const row of data.chart || data.accounts) {
    add(accounts,'li',(row.code ? row.code + ' ' + row.label : [row.account,row.label].filter(Boolean).join(' ')) + ' · breme ' + money(row.debit_cents) + ' · dobro ' + money(row.credit_cents) +
      (Number.isSafeInteger(row.balance_cents) ? ' · saldo ' + money(row.balance_cents) : ''));
  }
  if (data.tax_register) {
    add(financeView,'h4','Evidenca DDV');
    add(financeView,'p','Izhodni DDV ' + money(data.output_tax_cents) + ' · vstopni DDV ' + money(data.input_tax_cents) + ' · razlika ' + money(data.tax_due_cents));
    const register = add(financeView,'ul','');
    for (const row of data.tax_register) {
      const rate = row.vat_bps == null ? 'ročni vnos' : (row.vat_bps / 100).toLocaleString('sl-SI') + ' %';
      add(register,'li',[row.document,kinds[row.kind],rate,'osnova ' + money(row.net_cents),
        'izhodni ' + money(row.output_tax_cents),'vstopni ' + money(row.input_tax_cents)].join(' · '));
    }
  }
  for (const item of data.items) showInvoice(item,false);
  if (!data.closed && data.crm_import_available &&
      ['crm.read','invoices.write','orders.write','ledger.post'].every(key => company?.permissions?.includes(key))) {
    const form = add(financeView,'form','');
    add(form,'h4','Račun iz prodaje CRM');
    add(form,'p','Najprej sprostite dobavnico in izdajte testni račun. Prodajni dogodek mora imeti ključ SP02CRM_ in ID naročila. Račun prenese drug uporabnik.');
    const input = add(add(form,'label','ID izdanega računa'),'input','');
    Object.assign(input,{type:'number',min:'1',max:'999999999999',step:'1',required:true});
    add(form,'button','Prenesi potrjeni račun');
    form.onsubmit = e => {
      e.preventDefault();
      if (period.value === data.period && companyId === company.id && form.reportValidity()) {
        run('/crmInvoice',{period:data.period,invoice_id:input.valueAsNumber});
      }
    };
  }
  if (!data.closed && data.unified_close_required) {
    add(financeView,'p','Za zaključek uporabite skupni predogled in zaklenite obe knjigi.');
  } else if (!data.closed && data.items.length && data.debit_cents === data.credit_cents) {
    const confirm = add(financeView,'form','');
    const label = add(confirm,'label','Potrjujem zaključek obdobja ' + data.period + ' in blokado nadaljnjih knjižb.');
    const check = add(label,'input','');
    Object.assign(check,{type:'checkbox',required:true});
    add(confirm,'button','Zaključi testno obdobje');
    confirm.onsubmit = event => {
      event.preventDefault();
      if (check.checked && period.value === data.period) run('/closePeriod',{period:data.period});
    };
  }
}
const unifiedPaths = ['/unifiedPreview','/unifiedPost','/unifiedClose'];
const integrated = byId('integratedReport');
const linksBox = byId('sourceLinks');
const accountNames = {
  bank:'Denar', receivable:'Terjatve', payable:'Obveznosti', revenue:'Prihodki',
  customer_advances:'Prejeti avansi', inventory:'Zaloga', wip:'Nedokončana proizvodnja',
  input_tax:'Vstopni DDV', output_tax:'Izstopni DDV', expense:'Stroški',
  labor_accrual:'Obračunano delo', overhead_accrual:'Obračunana režija', cost_of_sales:'Stroški prodanega blaga'
};
function clearUnified() {
  integrated.replaceChildren();
  linksBox.setCustomValidity?.('');
}
linksBox.oninput = clearUnified;
period.oninput = () => { clearUnified(); financeView.replaceChildren(); };
byId('unifiedPreview').onclick = () => {
  if (!period.reportValidity()) return;
  const links = [];
  const seen = new Set();
  for (const line of linksBox.value.split(/\r?\n/).map(x=>x.trim()).filter(Boolean)) {
    const pair = line.split(';').map(x=>x.trim());
    const [stock,invoice] = pair;
    if (pair.length!==2 || !/^[a-zA-Z0-9._:-]{1,96}$/.test(stock) ||
        !/^[a-zA-Z0-9_-]{1,64}$/.test(invoice) || seen.has('s'+stock) || seen.has('i'+invoice)) {
      linksBox.setCustomValidity('Vsak premik in listino navedite le enkrat. Primer GR:R1;N1.');
      linksBox.reportValidity();
      return;
    }
    seen.add('s'+stock); seen.add('i'+invoice);
    links.push({stock,invoice});
  }
  run('/unifiedPreview',{period:period.value,links});
};

function configureView(user,company) {
  const panel = byId('unified');
  const key = ['finai','sp02',user,company,'ledger','report'].join('.');
  const menu = add(integrated,'details','');
  add(menu,'summary','Prilagodi prikaz');
  let saved = {};
  try { saved = JSON.parse(localStorage.getItem(key)) || {}; } catch {}
  const selects = {};
  const prefs = add(menu,'div','');
  prefs.className = 'grid';
  const options = {
    level:['Podrobnost','Običajno','Osnovno','Napredno'],
    layout:['Razpored','Vzporedno','Zaporedno','Viri najprej','Širši izkazi'],
    scale:['Velikost besedila','Običajna','Večja','Največja'],
    spacing:['Razmik','Običajen','Strnjeno'],
    chart:['Grafikon','Prikaži','Skrij'],
    theme:['Tema','Temna','Svetla']
  };
  function update() {
    const values = {};
    for (const [k,v] of Object.entries(selects)) panel.dataset[k] = values[k] = v.value;
    document.body.dataset.theme = values.theme;
    try { localStorage.setItem(key,JSON.stringify(values)); } catch {}
  }
  for (const [name,[label,...choices]] of Object.entries(options)) {
    const select = selects[name] = add(add(prefs,'label',label),'select','');
    select.setAttribute('aria-label',label);
    for (const value of choices) add(select,'option',value).value = value;
    select.value = choices.includes(saved[name]) ? saved[name] : choices[0];
    select.onchange = update;
  }
  add(menu,'button','Ponastavi prikaz').onclick = () => {
    for (const select of Object.values(selects)) select.selectedIndex = 0;
    update();
  };
  update();
}

function reconcileMetrics(data) {
  const checked = n => {
    if (!Number.isSafeInteger(n)) throw new Error('document');
    return n;
  };
  const margin = ['revenue','cost_of_sales'];
  const result = [...margin,'expense'];
  const metrics = [
    ['Prihodki',data.revenue_cents,['revenue'],-1],
    ['Marža',data.margin_cents,margin,-1],
    ['Izid do konca obdobja',data.result_cents,result,-1],
    ['Izid meseca',data.month_result_cents,result,-1,true],
    ['Denar',data.net_cash_cents,['bank'],1],
    ['Zaloga',data.assets.inventory,['inventory'],1],
    ['Terjatve',data.open_items.receivable,['receivable'],1],
    ['Obveznosti iz računov in vračil',data.open_items.payable,['payable'],-1],
    ['Razlika DDV',data.tax_due_cents,['input_tax','output_tax'],-1]
  ];
  let receipts=0, payments=0, turnover=0;
  for (const row of data.sources) for (const line of row.entries) {
    const n=checked(line.amount_cents);
    if (n<=0 || line.debit===line.credit) throw new Error('document');
    turnover=checked(turnover+n);
    if (line.debit==='bank') receipts=checked(receipts+n);
    if (line.credit==='bank') payments=checked(payments+n);
  }
  if (turnover!==data.debit_cents) throw new Error('document');
  const details = metrics.map(([label,value,accounts,sign,monthly])=>{
    let total=0;
    const parts=[];
    for (const row of data.sources) {
      if (monthly && row.period!==data.period) continue;
      for (const line of row.entries) {
        const weight=Number(accounts.includes(line.debit))-Number(accounts.includes(line.credit));
        if (!weight) continue;
        const effect=weight*sign*line.amount_cents;
        total=checked(total+effect);
        parts.push({row,line,effect});
      }
    }
    if (total!==value) throw new Error('document');
    return [label,value,parts];
  });
  const settled=checked(checked(data.net_cash_cents+data.open_items.receivable)-data.open_items.payable);
  return {details,receipts,payments,settled};
}

function refundTrace(data,credit) {
  const refund=data.sources.find(r=>r.event==='refundDue:'+credit);
  if (!refund || !['receivable','payable'].includes(refund.refund_account)) throw new Error('document');
  const original=data.sources.find(r=>r.event==='invoice:'+refund.reference);
  const correction=data.sources.find(r=>r.event==='invoice:'+credit);
  if (!original || !correction || correction.reference!==refund.reference) throw new Error('document');
  const total=refund.entries.reduce((sum,line)=>sum+line.amount_cents,0);
  const payments=data.sources.filter(r=>r.event.startsWith('payment:') && r.reference===credit);
  const paid=payments.reduce((sum,r)=>sum+r.entries.reduce((n,line)=>n+line.amount_cents,0),0);
  if (!Number.isSafeInteger(total) || total<=0 || !Number.isSafeInteger(paid) || paid<0 || paid>total)
    throw new Error('document');
  return {refund,original,correction,payments,total,paid};
}

function showRefundTraces(parent,data,company,user,focusCredit) {
  const refunds=data.sources.filter(r=>r.event.startsWith('refundDue:'));
  if (!refunds.length && !focusCredit) return;
  const section=add(parent,'section','');
  section.id='refundTraces';
  const heading=add(section,'h4','Sled vračil');
  heading.tabIndex=-1;
  let focused=false;
  for (const row of refunds) {
    const credit=row.credit_note;
    const {refund,original,correction,payments,total,paid}=refundTrace(data,credit);
    const card=add(section,'details','');
    const summary=add(card,'summary','Vračilo '+credit+' · '+money(total-paid)+' odprto');
    add(card,'p',refund.refund_account==='receivable'?'Terjatev do dobavitelja':'Obveznost do kupca');
    add(card,'p','Prvotni račun '+original.document+' · '+original.period);
    add(card,'p','Dobropis '+correction.document+' · '+correction.period);
    add(card,'p','Za vračilo '+money(total)+' · poravnano '+money(paid)+' · odprto '+money(total-paid));
    for (const payment of payments) {
      add(card,'p','Bančni izpisek '+payment.statement+' / '+payment.line+' · '+payment.period+' · '+
        money(payment.entries.reduce((n,line)=>n+line.amount_cents,0)));
    }
    const proof=correction.link?.supplier_return;
    if (proof && company.permissions?.includes('orders.read')) {
      add(card,'button','Odpri arhiv naročila '+proof.document).onclick=()=>
        run('/document',{document:proof.document},cursor,user,company.id);
    }
    if (credit===focusCredit) {
      card.open=true;
      summary.focus();
      focused=true;
    }
  }
  if (focusCredit && !focused) {
    add(section,'p','Izbrano vračilo ni v preverjenem poročilu za to obdobje.');
    heading.focus();
  }
}

function showUnified(data,body,company,user,focusCredit) {
  if (!Number.isSafeInteger(user) || data.period!==body.period || data.demo_only!==true ||
      !/^[0-9a-f]{64}$/.test(data.digest) || data.debit_cents!==data.credit_cents ||
      data.assets_cents!==data.liabilities_cents+data.result_cents ||
      (body.digest && (body.digest!==data.digest || !data.persistent))) throw new Error('document');
  const amount = n => {
    if (!Number.isSafeInteger(n)) throw new Error('document');
    return money(n);
  };
  const {details:metrics,receipts,payments,settled}=reconcileMetrics(data);
  const id = data.period;
  const title = data.closed ? 'Zaključeno obdobje' : data.persistent ? 'Knjiženo' : 'Predogled brez knjiženja';
  add(integrated,'h3',title+' · '+id);
  if (data.persistent) {
    linksBox.value = '';
    add(integrated,'p','Novih temeljnic v testni glavni knjigi · '+data.new_journals);
  }
  configureView(user,company.id);
  add(integrated,'p','Izberite kazalnik za pregled listin in vpliva posamezne knjižbe na znesek.');
  const kpis = add(integrated,'dl','');
  kpis.className = 'kpis';
  const detail=add(integrated,'section','');
  Object.assign(detail,{id:'metricSources',hidden:true});
  let selected;
  function closeMetric() {
    detail.hidden=true;
    selected.setAttribute('aria-expanded','false');
    selected.focus();
    selected=null;
  }
  detail.onkeydown=e=>{ if (e.key==='Escape') closeMetric(); };
  for (const [label,n,parts] of metrics) {
    const pair = add(kpis,'div','');
    const button=add(add(pair,'dt',''),'button',label);
    button.setAttribute('aria-expanded','false');
    button.setAttribute('aria-controls',detail.id);
    add(pair,'dd',amount(n));
    button.onclick=()=>{
      if (selected===button) return closeMetric();
      selected?.setAttribute('aria-expanded','false');
      selected=button;
      button.setAttribute('aria-expanded','true');
      detail.replaceChildren();
      const heading=add(detail,'h4',label+' · '+amount(n));
      heading.tabIndex=-1;
      add(detail,'button','Zapri razčlenitev').onclick=closeMetric;
      if (!parts.length) add(detail,'p','Za ta kazalnik ni knjižb.');
      else {
        const search=add(add(detail,'label','Filtriraj po listini, izpisku, LOT ali temeljnici'),'input','');
        search.type='search';
        const summary=add(detail,'p','');
        summary.setAttribute('role','status');
        const list=add(detail,'ol','');
        const rows=[];
        for (const {row,line,effect} of parts) {
          const item=add(list,'li','');
          const ref=data.journals?.[row.event];
          add(item,'strong',(effect>0?'+':'')+amount(effect));
          const source=row.link||row;
          const fields=[row.period,row.document,row.credit_note,row.reference!==row.document && row.reference,
            row.statement && (row.statement+' / '+row.line),source.stock,source.lot,row.crm?.invoice_number,
            ref && ('temeljnica '+ref)].filter(Boolean).join(' · ');
          rows.push({item,effect,key:fields.toLowerCase()});
          add(item,'span',' · '+fields);
          add(item,'div',(accountNames[line.debit] || line.debit)+' → '+(accountNames[line.credit] || line.credit));
        }
        search.oninput=()=>{
          const query=search.value.trim().toLowerCase();
          let count=0,total=0;
          for (const {item,effect,key} of rows) {
            item.hidden=!key.includes(query);
            if (!item.hidden) { count++; total+=effect; }
          }
          summary.textContent='Prikazano '+count+' od '+rows.length+' · vpliv izbranih knjižb '+amount(total);
        };
        search.oninput();
      }
      detail.hidden=false;
      heading.focus();
    };
  }
  add(integrated,'h4','Denarni tok do konca obdobja');
  add(integrated,'p','Prilivi '+amount(receipts)+' · odlivi '+amount(payments)+' · razlika '+amount(data.net_cash_cents));
  add(integrated,'p','Če bi danes poravnali vse odprte terjatve in obveznosti iz računov in vračil, bi stanje znašalo '+
    amount(settled)+'. Izračun ne vključuje drugih prihodnjih plačil ali poračuna DDV.');
  add(integrated,'p','Sredstva '+amount(data.assets_cents)+' · obveznosti '+amount(data.liabilities_cents)+
    ' · izid '+amount(data.result_cents));
  add(integrated,'strong','Debet '+amount(data.debit_cents)+' = kredit '+amount(data.credit_cents));
  const chart = add(integrated,'figure','');
  add(chart,'figcaption','Prihodki in stroški v EUR do konca obdobja');
  const series = [metrics[0],['Stroški prodanega blaga',data.cost_of_sales_cents],['Drugi stroški',data.expense_cents]];
  const max = Math.max(1,...series.map(([,n])=>n));
  for (const [label,n] of series) {
    const meter = add(add(chart,'label',label+' · '+amount(n)),'meter','');
    meter.min = 0; meter.max = max; meter.value = n;
  }
  const split = add(integrated,'div',''); split.className = 'reportColumns';
  const trial = add(split,'section','');
  add(trial,'h4','Bruto bilanca po saldih');
  for (const line of data.trial_balance) {
    add(trial,'p',(accountNames[line.account] || line.account)+' · D '+amount(line.debit_balance_cents)+
      ' · K '+amount(line.credit_balance_cents));
  }
  const tax = add(trial,'details','');
  add(tax,'summary','DDV za izbrani mesec');
  for (const row of data.tax_register) add(tax,'p',row.document+' · izstopni '+amount(row.output_tax_cents)+' · vstopni '+amount(row.input_tax_cents));
  const sources = add(split,'section','');
  add(sources,'h4','Izvor knjižb');
  for (const row of data.sources) {
    const doc = add(sources,'details','');
    const source = row.link || row;
    const label = [row.document,row.credit_note && ('Vračilo '+row.credit_note),row.statement && (row.statement+' / '+row.line),source.stock,row.reference!==row.document && row.reference].filter(Boolean).join(' · ');
    add(doc,'summary',label+(data.journals?.[row.event] ? ' · temeljnica '+data.journals[row.event] : ''));
    if (source.shop) add(doc,'p',source.shop.provider+' · '+source.shop.external_order_id+
      ' · enota '+source.shop.unit+' · skladišče '+source.shop.warehouse);
    if (row.crm) add(doc,'p','Enota '+row.crm.unit+' · ponudba '+row.crm.quote_id+
      ' · naročilo '+row.crm.order_id+' · dobavnica '+row.crm.delivery_id+' · račun '+row.crm.invoice_number);
    if (source.lot) add(doc,'p',[source.sku,source.lot,source.quantity+' kos'].join(' · '));
    for (const line of row.entries) add(doc,'p',(accountNames[line.debit] || line.debit)+' → '+
      (accountNames[line.credit] || line.credit)+' · '+amount(line.amount_cents));
    add(doc,'code',row.event+' · '+row.period).className='technical';
  }
  showRefundTraces(integrated,data,company,user,focusCredit);
  add(integrated,'code',data.digest).className='technical';
  add(integrated,'p','Samo sintetične listine. Brez oddaje na banko ali FURS.');
  const canWrite = ['orders.write','ledger.post'].every(p=>company.permissions?.includes(p));
  if (!data.closed && canWrite && (!data.persistent || company.permissions.includes('ledger.close_period'))) {
    const confirm = add(integrated,'form','');
    const label = add(confirm,'label',data.persistent ? 'Potrjujem zaklep obeh knjig za '+id : 'Preveril sem povezave in zneske za '+id);
    const check = add(label,'input','');
    Object.assign(check,{type:'checkbox',required:true});
    const action = data.persistent ? '/unifiedClose' : '/unifiedPost';
    const submit = add(confirm,'button',data.persistent ? 'Zakleni obdobje' : 'Knjiži v testno glavno knjigo');
    submit.disabled = true;
    check.onchange = () => { submit.disabled = !check.checked; };
    confirm.onsubmit = e => {
      e.preventDefault();
      if (check.checked && period.value===id && companyId===company.id)
        run(action,{period:id,links:data.persistent ? [] : body.links,digest:data.digest},cursor,user);
    };
  }
  if (!focusCredit) integrated.focus();
}

const shopDetails = byId('shopDetails');
const shopId = byId('shopId');
shopId.oninput = () => shopDetails.replaceChildren();
byId('shopForm').onsubmit = e => {
  e.preventDefault();
  run('/shopPreview',{order_id:shopId.valueAsNumber});
};
function showShop(data,company,user) {
  const states = {reviewed:'Pregledano',reserved:'Rezervirano',posted:'Izdano',reversed:'Vrnjeno'};
  if (!data.demo_only || data.id !== shopId.valueAsNumber || !states[data.status] ||
      !/^[a-f0-9]{64}$/.test(data.digest) || !Array.isArray(data.lines) ||
      data.lines.reduce((a,b)=>a+b.total_cents,0)!==data.total_cents) throw new Error('document');
  add(shopDetails,'h3',states[data.status]+' · '+data.external_order_id);
  add(shopDetails,'p',data.provider+' · enota '+data.unit+' · skladišče '+data.warehouse+' · '+money(data.total_cents));
  const form = add(shopDetails,'form','');
  const inputs = [];
  for (const row of data.lines) {
    add(form,'p',[row.source,row.sku,row.quantity+' kos',money(row.total_cents),row.lot,row.return_source].filter(Boolean).join(' · '));
    if (data.status==='reviewed') {
      const field = add(add(form,'label','LOT za '+row.sku+' · '+row.source),'input','');
      Object.assign(field,{required:true,maxLength:64,pattern:'[A-Za-z0-9_\\-]{1,64}'});
      inputs.push(field);
    }
  }
  const action = {reviewed:'/shopReserve',reserved:'/shopApprove',posted:'/shopReturn'}[data.status];
  if (action && company.permissions?.includes('orders.write') &&
      (data.status==='reviewed' || company.permissions.includes('orders.approve'))) {
    if (data.status==='posted') {
      add(form,'p','Za vračilo bo treba povezati še ločen dobropis za vsako vrstico.');
      const check=add(add(form,'label','Potrjujem vračilo vseh izdelkov'),'input','');
      Object.assign(check,{type:'checkbox',required:true});
    }
    add(form,'button',{reviewed:'Rezerviraj vse vrstice',reserved:'Potrdi izdajo',posted:'Vrni vse vrstice'}[data.status]);
  }
  form.onsubmit = e => {
    e.preventDefault();
    if (action && form.reportValidity() && company.id===companyId && data.id===shopId.valueAsNumber)
      run(action,{order_id:data.id,digest:data.digest,...(inputs.length?{lots:inputs.map(x=>x.value)}:{})},cursor,user);
  };
  shopDetails.focus();
}

const posPanel = byId('posPanel');
const posResult = byId('posResult');
const posKey = byId('posKey');
const posOutcomes = {approved:'Odobreno (test)',declined:'Zavrnjeno',cancelled:'Preklicano',disconnected:'Prekinjena povezava',timeout:'Časovna omejitev',unknown:'Neznan izid'};
const posStates = {pending_review:'Čaka na neodvisni pregled',closed:'Zaključeno',synthetic_approval_verified:'Testna odobritev preverjena'};
const posActions = {verify_approval:'Preverite prvotno odobritev.',reconcile_original:'Uskladite prvotni poskus.',none:'Nadaljnja obdelava ni predvidena.'};
const posAllowed = company => ['orders.read','ledger.read'].every(p => company?.permissions?.includes(p));
function showPosAttempt(data, attempt) {
  if (data?.attempt!==attempt || data.demo_only!==true || data.posting_authorized!==false ||
      data.automatic_payment_retry!==false || !Number.isSafeInteger(data.amount_cents) ||
      data.amount_cents<1 || !Object.hasOwn(posStates,data.status) ||
      !Object.hasOwn(posActions,data.next_action) || !Array.isArray(data.history) ||
      data.history.length<1 || data.history.length>2 ||
      data.history.some(row=>!Number.isSafeInteger(row.actor) || row.actor<1 ||
        !Object.hasOwn(posOutcomes,row.outcome) || !/^[a-f0-9]{64}$/.test(row.digest))) throw new Error('document');
  add(posResult,'h3',attempt + ' · ' + posStates[data.status]);
  add(posResult,'p','Znesek testnega poskusa · ' + money(data.amount_cents));
  add(posResult,'p',posActions[data.next_action]);
  add(posResult,'p','Plačilo, samodejna ponovitev in knjiženje niso dovoljeni.');
  const history=add(posResult,'ol','');
  for (const [index,row] of data.history.entries()) {
    const item=add(history,'li',(index===0?'Prvotni izid: ':'Neodvisni pregled: ') + posOutcomes[row.outcome]);
    const technical=add(item,'details','');
    add(technical,'summary','Revizijski podatki');
    add(technical,'p','Uporabnik ID ' + row.actor);
    if (row.evidence) add(technical,'p','Dokazilo · ' + row.evidence);
    add(technical,'p','SHA256 · ' + row.digest);
  }
  posResult.focus();
}
byId('posLookup').onsubmit = event => {
  event.preventDefault();
  if (busy || !/^SYN-[A-Z0-9_-]{1,48}$/.test(posKey.value)) return;
  return run('/posAttempt',{attempt:posKey.value});
};

async function run(path, body, after = cursor, expectedUser, expectedCompany, focusCredit) {
  if (busy) return;
  posResult.replaceChildren();
  byId('posFields').disabled = true;
  shopDetails.replaceChildren();
  shopId.disabled = true;
  clearUnified();
  byId('linkFields').disabled = true;
  clearPlan();
  production.replaceChildren();
  procurement.replaceChildren();
  journal.replaceChildren();
  docView.replaceChildren();
  financeView.replaceChildren();
  byId('financeFields').disabled = byId('docFields').disabled = byId('procurementFields').disabled = byId('lookupFields').disabled = byId('planFields').disabled = busy = true;
  byId('refresh').disabled = form.querySelector('fieldset').disabled = true;
  byId('status').textContent = 'Povezovanje …';
  let receipt = '';
  try {
    const company = await call('/api/me/active-company');
    if (!company || !Number.isSafeInteger(company.id)) throw new Error('company');
    if ((expectedCompany && expectedCompany !== company.id) || (companyId && companyId !== company.id)) {
      form.reset();
      plan.reset();
      materials.replaceChildren();
      addMaterial();
      toggleSource();
      throw new Error('changed');
    }
    companyId = company.id;
    byId('company').textContent = company.name + ' · ID ' + company.id;
    const api = '/api/companies/' + company.id + '/demo/sp01';
    posPanel.hidden = !posAllowed(company);
    if (path === '/posAttempt') {
      if (!posAllowed(company)) throw new Error('403');
      const me = await call('/api/me');
      if (!Number.isSafeInteger(me.id)) throw new Error('changed');
      const result = await call(api + path,body);
      const current = await call('/api/me/active-company');
      if (current?.id!==company.id || (await call('/api/me')).id!==me.id) throw new Error('changed');
      if (!posAllowed(current)) throw new Error('403');
      showPosAttempt(result,body.attempt);
      byId('status').textContent = 'Testni poskus pregledan.';
      return;
    }
    const shopPath = ['/shopPreview','/shopReserve','/shopApprove','/shopReturn'].includes(path);
    if (unifiedPaths.includes(path) || shopPath || ['/supplierReturnPreview','/supplierReturn'].includes(path)) {
      const me = await call('/api/me');
      if (!Number.isSafeInteger(me.id) || (expectedUser && expectedUser !== me.id)) throw new Error('changed');
      const returning = ['/supplierReturnPreview','/supplierReturn'].includes(path);
      if (returning && !['orders.read','orders.write','ledger.read','ledger.post'].every(p=>company.permissions?.includes(p))) throw new Error('403');
      const result = path === '/supplierReturnPreview'
        ? await call(api + '/unifiedPreview',{period:body.period,links:[]})
        : await call(api + path,body);
      const current = await call('/api/me/active-company');
      if (current?.id!==company.id || (await call('/api/me')).id!==me.id) throw new Error('changed');
      if (path === '/supplierReturnPreview') {
        if (result.period!==body.period || result.demo_only!==true ||
            !/^[0-9a-f]{64}$/.test(result.digest) || result.debit_cents!==result.credit_cents ||
            result.assets_cents!==result.liabilities_cents+result.result_cents) throw new Error('document');
        byId('status').textContent = 'Predogled glavne knjige pripravljen; zaloga in dobropis se preverita ob potrditvi.';
        add(procurement,'h3','Potrditev vračila');
        add(procurement,'p',[body.receipt,body.sku,body.lot,body.serial,body.quantity,body.invoice,body.credit].filter(x=>x!=null).join(' · '));
        if (!result.closed) add(procurement,'button','Potrdi vračilo in knjiženje').onclick = () =>
          run('/supplierReturn',{...body,digest:result.digest},cursor,me.id,company.id);
        else add(procurement,'p','Obdobje je zaključeno.');
        procurement.focus();
        return;
      }
      if (path === '/supplierReturn') {
        if (result.period!==body.period || result.demo_only!==true || !result.persistent ||
            result.debit_cents!==result.credit_cents || result.assets_cents!==result.liabilities_cents+result.result_cents)
          throw new Error('document');
        add(procurement,'h3','Vračilo knjiženo · ' + body.credit);
        add(procurement,'button','Odpri arhiv naročila').onclick = () => run('/document',{document:body.document});
        add(procurement,'button','Odprte postavke').onclick = () => run('/openItems',{period:body.period});
        add(procurement,'button','Osveži naročilo').onclick = () => run('/procurement',{document:body.document});
        procurement.focus();
        byId('status').textContent = 'Vračilo zaključeno.';
        return;
      }
      if (shopPath) {
        showShop(result,current,me.id);
        byId('status').textContent = 'Spletno naročilo je preverjeno.';
        return;
      }
      showUnified(result,body,current,me.id,focusCredit);
      byId('status').textContent = 'Uskladitev zaključena.';
      return;
    }
    if (['/archive','/restoreCheck','/traceSerial','/plan','/savePlan','/purchase','/issue','/workDocument','/ledger','/recovery','/trialBalance','/postLedger',...financePaths,...docPaths,...procurementPaths,...orderPaths].includes(path)) {
      if (expectedUser && (await call('/api/me')).id!==expectedUser) throw new Error('changed');
      const result = await call(api + path, body);
      const current = await call('/api/me/active-company');
      if (current?.id !== company.id || (expectedUser && (await call('/api/me')).id!==expectedUser)) {
        form.reset();
        plan.reset();
        materials.replaceChildren();
        addMaterial();
        toggleSource();
        throw new Error('changed');
      }
      if (path === '/archive' || path === '/restoreCheck') {
        if (result.document !== body.document || (path === '/restoreCheck' && result.verified !== true)) throw new Error('document');
        add(production,'h3',path === '/archive' ? 'Arhivirano · ' + result.document : 'Obnovitev preverjena · ' + result.document);
        add(production,'p',path === '/archive' ? result.digest : 'Dokumenti · ' + result.documents + ' · knjižbe · ' + result.postings);
        byId('status').textContent = 'Preverjanje zaključeno.';
        production.focus();
        return;
      }
      if (financePaths.includes(path)) {
        if (result.period !== body.period) throw new Error('document');
        if (path === '/crmInvoice') {
          if (result.crm?.invoice_id!==body.invoice_id || result.document!=='SP02CRM_'+body.invoice_id) throw new Error('document');
          showInvoice(result,true);
          add(financeView,'p','Povezava z dogodkom '+result.crm.stock+' je samodejna. Za plačilo uporabite sklic '+result.document+'.');
        } else if (path === '/invoice') {
          if (result.document !== body.document) throw new Error('document');
          showInvoice(result,true);
          invoice.reset();
          invoiceMode();
        } else if (path === '/statements') showStatements(result);
        else if (path === '/statement' || path === '/openItems') {
          showOpenItems(result,current);
          if (path === '/statement') bankForm.reset();
        } else showFinance(result,current);
        financeView.focus();
        byId('status').textContent = 'Finančni pregled osvežen.';
        return;
      }
      if (docPaths.includes(path)) {
        if (path === '/documents') showDocuments(result);
        else {
          if (result.document !== body.document) throw new Error('document');
          showArchived(result,current);
        }
        docView.focus();
        byId('status').textContent = 'Arhiv osvežen.';
        return;
      }
      if (path === '/recovery') {
        if (result.verified !== true) throw new Error('recovery');
        add(journal,'h3','Preizkus obnove uspešen');
        add(journal,'p','Tabele · ' + result.tables + ' · vrstice · ' + result.rows);
        add(journal,'p',result.digest);
        journal.focus();
        byId('status').textContent = 'Obnova testnih podatkov preverjena.';
        return;
      }
      if (['/ledger','/trialBalance','/postLedger'].includes(path)) {
        showLedger(result,path !== '/ledger');
        byId('status').textContent = path === '/ledger' ? 'Glavna knjiga osvežena.' : 'Bruto bilanca osvežena.';
        return;
      }
      if (procurementPaths.includes(path)) {
        if (path === '/partner') {
          add(procurement,'h3','Partner dodan · ' + result.partner);
          byId('partnerForm').reset();
        } else {
          if (result.document !== body.document) throw new Error('document');
          showPurchase(result);
        }
        procurement.focus();
        byId('status').textContent = 'Podatki nabave osveženi.';
        return;
      }
      if (path === '/traceSerial') {
        if (result.serial !== body.serial.toUpperCase()) throw new Error('document');
        add(production,'h3','Sled izdelka · ' + result.serial);
        add(production,'p',result.document + ' · ' + result.sku + ' · ' + result.lot + ' · ' + money(result.unit_cents));
        showSerialSales(result);
        add(production,'h4','Izvor materiala za nalog');
        for (const row of result.materials) add(production,'p',[row.sku,row.lot,row.source,row.quantity].join(' · '));
        for (const entry of result.history) if (entry.reference) add(production,'p',entry.reference + ' · ' + entry.status);
        const back = add(production,'button','Vrni se na nalog');
        back.type = 'button';
        back.onclick = () => run('/order',{document:result.document});
        production.focus();
        byId('status').textContent = 'Sled preverjena.';
        return;
      }
      if (orderPaths.includes(path)) {
        if (result.document !== body.document) throw new Error('document');
        showOrder(result);
        byId('status').textContent = 'Nalog osvežen.';
        return;
      }
      if (path === '/plan') showPlan(result);
      else if (path === '/savePlan') showPlan(result.plan, result);
      else {
        const issued = path === '/issue' || result.kind === 'issue';
        showDocument(issued ? '/issue' : '/purchase',result);
        if (issued) startForm(result.document);
        else purchaseForm(result.document);
      }
      byId('status').textContent = {
        '/plan':'Načrt pripravljen.', '/savePlan':'Načrt shranjen.',
        '/workDocument':'Dokument odprt.', '/purchase':'Osnutek pripravljen.', '/issue':'Material izdan.'
      }[path];
      return;
    }
    if (path === '/reconcile') {
      const audit = await call(api + path);
      receipt = 'Usklajeno · LOT ' + audit.lots + ' · premiki ' + audit.movements + ' · knjižbe ' + audit.entries;
    }
    if (body) {
      const result = await call(api + path, body);
      receipt = path === '/receive' ? 'Prevzem zabeležen · ' + body.source : result.event_key + ' · ' + (result.status === 'processed' ? 'Obdelano.' : 'Neuspešno · ' + result.error_code);
    }
    const report = await call(api + (after ? '?after_id=' + after : ''));
    cursor = after;
    byId('workspace').hidden = false;
    shopEnabled = report.shop_available===true;
    byId('shopPanel').hidden = !shopEnabled;
    toggleSource();
    show(report,body?.event_key);
    byId('status').textContent = receipt || 'Podatki osveženi.';
  } catch (error) {
    clearPlan();
    production.replaceChildren();
    documentKey.value = '';
    clearUnified();
    linksBox.value = '';
    docView.replaceChildren();
    docQuery.value = '';
    financeView.replaceChildren();
    period.value = '';
    bankForm.reset();
    bankLines.setCustomValidity?.('');
    invoice.reset();
    invoiceMode();
    purchaseKey.value = '';
    byId('partnerForm').reset();
    procurement.replaceChildren();
    journal.replaceChildren();
    posResult.replaceChildren();
    posKey.value = '';
    posPanel.hidden = true;
    shopId.value = '';
    byId('warehouseId').value = '';
    shopEnabled = false;
    byId('workspace').hidden = true;
    byId('company').textContent = '';
    byId('items').replaceChildren();
    byId('errors').replaceChildren();
    byId('net').textContent = '';
    const notices = {recovery:'Preizkus obnove ni uspel.',company:'Najprej izberite podjetje.',changed:'Podjetje se je spremenilo. Osvežite podatke.',
      401:'Prijavite se.',403:'Dostop zavrnjen.',404:'Preverite dostopnost testnega modula.',
      409:['/supplierReturn','/supplierReturnPreview'].includes(path) ? 'Vračilo ni potrjeno. Preverite dobropis, razpoložljivo zalogo in odprto obdobje; pred ponovitvijo preverite obstoječe knjižbe.' : unifiedPaths.includes(path) ? 'Preverite povezave, konto in odprto obdobje. Ponovite predogled.' : financePaths.includes(path) ? 'Preverite obdobje, zneske in povezane listine.' : docPaths.includes(path) ? 'Preverite različico dokumenta in ključ opombe.' : ['/trialBalance','/postLedger','/recovery'].includes(path) ? 'Preverjanje ni uspelo. Preverite skladnost knjižb in podatkov.' : procurementPaths.includes(path) ? 'Preverite dokument, partnerja in preostanek naročila.' : orderPaths.includes(path) ? 'Preverite izdajo, stanje naloga in uporabnika kontrole.' : ['/savePlan','/purchase','/issue'].includes(path) ? 'Preverite oznako načrta in ponovno izračunajte potrebe.' : path === '/plan' ? 'Preverite oznake materialov in količine.' : path === '/reconcile' ? 'Zaloga in knjižbe se ne ujemajo. Preverite izvorne premike.' : 'Konflikt dogodka. Preverite ključ in podatke.',422:'Preverite vnesene podatke.',429:'Počakajte pred ponovnim poskusom.'};
    byId('status').textContent = receipt + ' ' + (notices[error.message] || 'Preverite sejo in povezavo. Pred ponovitvijo osvežite stanje.');
    if (path === '/supplierReturn' && !['403','409','422'].includes(error.message)) {
      byId('status').textContent += ' Izid vračila ni potrjen; pred ponovnim vnosom preverite dobropis in arhiv naročila.';
    }
    if (error.message === 'changed') { companyId = undefined; cursor = 0; }
  } finally {
    byId('posFields').disabled = false;
    shopId.disabled = false;
    byId('linkFields').disabled = false;
    byId('refresh').disabled = form.querySelector('fieldset').disabled = byId('financeFields').disabled = byId('docFields').disabled = byId('procurementFields').disabled = byId('lookupFields').disabled = byId('planFields').disabled = busy = false;
  }
}
form.onsubmit = event => {
  event.preventDefault();
  const data = Object.fromEntries(new FormData(form));
  data.quantity = Number(data.quantity);
  data.unit_cents = Number(data.unit_cents);
  if (!data.lot) delete data.lot;
  if (!data.serial) delete data.serial;
  if (data.channel === 'receive') {
    if (data.warehouse_id) data.warehouse_id = Number(data.warehouse_id);
    else delete data.warehouse_id;
    const {channel,event_key,...rest} = data;
    run('/receive',{source:event_key,...rest});
  } else run('/events',data);
};
byId('reconcile').onclick = () => run('/reconcile');
byId('refresh').onclick = () => run();
run();
