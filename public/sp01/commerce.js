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

function toggleSource() {
  fields.lot.required = fields.channel.value === 'receive';
  fields.lot.parentElement.hidden = fields.lot.disabled = fields.channel.value === 'rma';
  fields.source_key.parentElement.hidden = fields.source_key.disabled = fields.channel.value !== 'rma';
}
fields.channel.onchange = toggleSource;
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
async function run(path, body, after = cursor) {
  if (busy) return;
  busy = true;
  byId('refresh').disabled = form.querySelector('fieldset').disabled = true;
  byId('status').textContent = 'Povezovanje …';
  let receipt = '';
  try {
    const company = await call('/api/me/active-company');
    if (!company || !Number.isSafeInteger(company.id)) throw new Error('company');
    if (companyId && companyId !== company.id) {
      form.reset();
      toggleSource();
      throw new Error('changed');
    }
    companyId = company.id;
    byId('company').textContent = company.name + ' · ID ' + company.id;
    const api = '/api/companies/' + company.id + '/demo/sp01';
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
    show(report,body?.event_key);
    byId('status').textContent = receipt || 'Podatki osveženi.';
  } catch (error) {
    byId('workspace').hidden = true;
    byId('company').textContent = '';
    byId('items').replaceChildren();
    byId('errors').replaceChildren();
    byId('net').textContent = '';
    const notices = {company:'Najprej izberite podjetje.',changed:'Podjetje se je spremenilo. Osvežite podatke.',
      401:'Prijavite se.',403:'Dostop zavrnjen.',404:'Preverite dostopnost testnega modula.',
      409:path === '/reconcile' ? 'Zaloga in knjižbe se ne ujemajo. Preverite izvorne premike.' : 'Konflikt dogodka. Preverite ključ in podatke.',422:'Preverite vnesene podatke.',429:'Počakajte pred ponovnim poskusom.'};
    byId('status').textContent = receipt + ' ' + (notices[error.message] || 'Preverite sejo in povezavo. Pred ponovitvijo osvežite stanje.');
    if (error.message === 'changed') { companyId = undefined; cursor = 0; }
  } finally {
    byId('refresh').disabled = form.querySelector('fieldset').disabled = busy = false;
  }
}
form.onsubmit = event => {
  event.preventDefault();
  const data = Object.fromEntries(new FormData(form));
  data.quantity = Number(data.quantity);
  data.unit_cents = Number(data.unit_cents);
  if (!data.lot) delete data.lot;
  if (data.channel === 'receive') {
    const {channel,event_key,...rest} = data;
    run('/receive',{source:event_key,...rest});
  } else run('/events',data);
};
byId('reconcile').onclick = () => run('/reconcile');
byId('refresh').onclick = () => run();
run();
