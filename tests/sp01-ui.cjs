// node tests/sp01-ui.cjs with Playwright and Chromium (set CHROMIUM_PATH if needed).
const {chromium} = require('playwright-core');
const assert = require('node:assert/strict');
const path = require('node:path');
(async () => {
  const browser = await chromium.launch({executablePath:process.env.CHROMIUM_PATH});
  try {
    const page = await browser.newPage({viewport:{width:390,height:844}});
    page.setDefaultTimeout(3000);
    const items = [];
    let company = 7;
    let complete = false;
    let preview;
    let actor = 1;
    let posted = 0;
    const period = '2026-12';
    const invoices = [];
    const documents = [
      {period,kind:'advance',document:'AD',net_cents:100,vat_bps:2200},
      {period,kind:'issued',document:'IS',net_cents:500,tax_cents:110,advance:'AD'},
      {period,kind:'received',document:'RC',net_cents:200,tax_cents:44},
      {period,kind:'credit',document:'CR',net_cents:50,tax_cents:11,source:'IS'}
    ];
    const archiveDoc = {id:1,document:'D2',version:0,digest:'f'.repeat(64),created_at:'2026-12-14',snapshot:{sku:'FG'},notes:[]};
    let order;
    const receipts = [];
    const sales = [];
    await page.route('**/*', async route => {
      const req = route.request();
      const url = new URL(req.url()).pathname;
      const send = data => route.fulfill({json:{data}});
      if (/^\/sp01\/(index.html|commerce.js|screen.css)$/.test(url))
        return route.fulfill({path:path.join(__dirname,'../public',url)});
      if (url === '/api/me/active-company') return send({id:company,name:'Demo',permissions:['orders.read','orders.write','ledger.read']});
      if (url === '/sanctum/csrf-cookie') return route.fulfill({status:204,headers:{'set-cookie':'XSRF-TOKEN=demo%3D; Path=/'}});
      const api = '/api/companies/7/demo/sp01';
      if (url === api+'/archive' || url === api+'/restoreCheck') {
        assert.deepEqual(req.postDataJSON(),{document:'D2'});
        return send({document:'D2',digest:'synthetic',verified:true,documents:3,postings:7});
      }
      if (url === api+'/invoice') {
        const input = req.postDataJSON();
        assert.deepEqual(input,documents[invoices.length]);
        input.tax_cents ??= 22;
        const gross = input.net_cents + input.tax_cents;
        const row = {...input,gross_cents:gross,due_cents:gross-(input.advance ? 122 : 0),
          entries:[{debit:'120',credit:'760',amount_cents:input.net_cents}]};
        invoices.push(row);
        return send(row);
      }
      if (url === api+'/statements') {
        assert.deepEqual(req.postDataJSON(),{period});
        return send({period,assets_cents:349,liabilities_cents:99,equity_cents:250,
          revenue_cents:450,expense_cents:200,result_cents:250,accounts:[{account:'bank',balance_cents:305}]});
      }
      if (url === api+'/statement' || url === api+'/openItems') {
        const paid = url.endsWith('/statement');
        assert.deepEqual(req.postDataJSON(),paid ? {period,statement:'S1',lines:[
          {reference:'IS',direction:'in',amount_cents:427},{reference:'RC',direction:'out',amount_cents:244}]} : {period});
        return send({period,receivable_cents:paid?0:427,payable_cents:paid?0:244,
          items:[{document:'IS',kind:'issued',due_cents:427,paid_cents:paid?427:0,open_cents:paid?0:427}],
          entries:paid?[{statement:'S1',reference:'IS',debit:'bank',credit:'receivable',amount_cents:427}]:[]});
      }
      if (url === api+'/finance' || url === api+'/closePeriod') {
        assert.deepEqual(req.postDataJSON(),{period});
        assert.equal(invoices.length,4);
        return send({period,items:invoices,closed:url.endsWith('closePeriod'),accounts:[],
          output_tax_cents:99,input_tax_cents:44,tax_due_cents:55,
          tax_register:[{...invoices[0],output_tax_cents:22,input_tax_cents:0}],
          debit_cents:1159,credit_cents:1159,revenue_cents:450,expense_cents:200,result_cents:250});
      }
      if (url === api+'/documents') {
        assert.deepEqual(req.postDataJSON(),{q:'D'});
        return send({items:[archiveDoc],next_cursor:null});
      }
      if (url === api+'/document') {
        assert.deepEqual(req.postDataJSON(),{document:'D2'});
        return send(archiveDoc);
      }
      if (url === api+'/annotate') {
        const input = req.postDataJSON();
        assert.deepEqual(input,{document:'D2',version:0,key:'N1',note:'Pregledano'});
        archiveDoc.version++;
        archiveDoc.notes.push({...input,version:1,actor,created_at:'2026-12-14'});
        return send(archiveDoc);
      }
      if (url === api+'/recovery') {
        assert.deepEqual(req.postDataJSON(),{});
        return send({verified:true,tables:4,rows:18,digest:'a'.repeat(64)});
      }
      if (url === api+'/postLedger' || url === api+'/trialBalance') {
        if (url.endsWith('postLedger')) {
          assert.deepEqual(req.postDataJSON(),{});
          posted = 1;
        } else assert.equal(req.method(),'GET');
        return send({posted,pending:1-posted,debit_cents:posted*20,credit_cents:posted*20,
          accounts:[{account:'310',debit_cents:posted*20,credit_cents:0},{account:'220',debit_cents:0,credit_cents:posted*20}]});
      }
      if (url === api+'/ledger') {
        assert.equal(req.method(),'GET');
        return send({debit_cents:20,credit_cents:20,accounts:[
          {account:'310',debit_cents:20,credit_cents:0},{account:'220',debit_cents:0,credit_cents:20}],
          sources:[{source:'PO-R1',entries:[{debit:'310',credit:'220',amount_cents:20}]}]});
      }
      if (url === api+'/partner') {
        const input = req.postDataJSON();
        assert.equal(input.kind,input.partner === 'SUP' ? 'supplier' : 'subcontractor');
        return send(input);
      }
      if (url === api+'/purchaseOrder' || url === api+'/goodsReceipt') {
        const data = req.postDataJSON();
        if (url.endsWith('purchaseOrder')) assert.deepEqual(data,{partner:'SUP',document:'D1'});
        else {
          const n = receipts.length + 1;
          assert.deepEqual(data,{document:'D1',sku:'B',receipt:'R'+n,lot:'B'+n,quantity:1,unit_cents:10});
          receipts.push({...data,source:'PO-R'+n});
        }
        const received = receipts.length;
        return send({document:'D1',partner:'SUP',status:['open','partial','received'][received],
          lines:[{sku:'B',quantity:2,received,remaining:2-received}],receipts,total_cents:received*10});
      }
      if (url === api+'/plan') {
        assert.equal(req.headers()['x-xsrf-token'],'demo=');
        assert.deepEqual(req.postDataJSON(),{units:2,lines:[{sku:'A',per_unit:3},{sku:'B',per_unit:1}]});
        preview = {...req.postDataJSON(),digest:(complete ? 'a' : 'b').repeat(64),complete,cost_cents:complete ? 140 : 120,items:[
          {sku:'A',required:6,allocated:6,shortage:0,cost_cents:120,lots:[{lot:'L1',source:'R1',quantity:6,unit_cents:20}]},
          complete ? {sku:'B',required:2,allocated:2,shortage:0,cost_cents:20,lots:[{lot:'L2',source:'R2',quantity:2,unit_cents:10}]} :
            {sku:'B',required:2,allocated:0,shortage:2,cost_cents:0,lots:[]}
        ]};
        return send(preview);
      }
      if (url === api+'/savePlan') {
        const {units,lines,digest} = preview;
        const document = complete ? 'D2' : 'D1';
        assert.deepEqual(req.postDataJSON(),{units,lines,digest,document});
        return send({plan:preview,current:preview,document,changed:false});
      }
      if (url === api+(complete ? '/issue' : '/purchase')) {
        const document = complete ? 'D2' : 'D1';
        assert.deepEqual(req.postDataJSON(),{document});
        return send({document,kind:complete ? 'issue' : 'purchase',material_cents:complete ? 140 : 0,
          lines:[{sku:'B',quantity:2}]});
      }
      if (url === api+'/startOrder') {
        assert.equal(actor,1);
        assert.deepEqual(req.postDataJSON(),{document:'D2',sku:'FG',partner:'EXT',external_cents:60});
        order = {document:'D2',sku:'FG',partner:'EXT',units:2,total_cents:200,status:'started',serials:[]};
        return send(order);
      }
      if (url === api+'/traceSerial') {
        assert.deepEqual(req.postDataJSON(),{serial:'SN2'});
        return send({serial:'SN2',document:'D2',sku:'FG',lot:'FG_D2_1',unit_cents:100,
          active_sale:sales.length === 1 ? 'SL' : null,availability:sales.length === 1 ? 'sold' : 'available',sales,
          net_cents:sales.length === 1 ? 250 : 0,cost_cents:sales.length === 1 ? 100 : 0,
          margin_cents:sales.length === 1 ? 150 : 0,
          materials:[{sku:'A',lot:'L1',source:'R1',quantity:6}],history:[{reference:'QA2',status:'pass'}]});
      }
      if (url === api+'/order') {
        assert.deepEqual(req.postDataJSON(),{document:'D2'});
        return send(order);
      }
      if (url === api+'/inspectOrder') {
        assert.equal(actor,2);
        const decision = order.status === 'started' ? 'hold' : 'pass';
        assert.deepEqual(req.postDataJSON(),{document:'D2',decision,reference:'QC-'+decision});
        order.status = decision;
        return send(order);
      }
      if (url === api+'/finishOrder') {
        assert.equal(order.status,'pass');
        assert.equal(actor,1);
        assert.deepEqual(req.postDataJSON(),{document:'D2',serials:['SN1','SN2']});
        order.status = 'finished';
        order.serials = ['SN1','SN2'];
        return send(order);
      }
      if (url === api+'/reconcile') return send({lots:2,movements:4,entries:6});
      if (url === api) return send({items,net_cents:items[0]?.signed_cents || 0,errors:[]});
      if (![api+'/events',api+'/retry'].includes(url)) return route.abort();
      assert.equal(req.headers()['x-xsrf-token'],'demo=');
      if (url.endsWith('events')) {
        const data = req.postDataJSON();
        if (data.serial) {
          const rma = sales.length === 1;
          const sign = rma ? -1 : 1;
          assert.deepEqual(data,{serial:'SN2',sku:'FG',quantity:1,unit_cents:250,...(rma ?
            {event_key:'RT',channel:'rma',source_key:'SL'} : {event_key:'SL',channel:'pos',lot:'FG_D2_1'})});
          const row = {...data,signed_cents:sign*250,cost_cents:sign*100,margin_cents:sign*150,status:'processed',attempts:1};
          sales.push(row);
          items.push(row);
          return send(row);
        }
        assert.deepEqual(data,{event_key:'P-1',channel:'pos',sku:'SKU',quantity:2,unit_cents:130});
        items.push({...data,status:'failed',error_code:'LEDGER_REJECTED',attempts:1});
      } else {
        assert.deepEqual(req.postDataJSON(),{event_key:'P-1'});
        Object.assign(items[0],{status:'processed',attempts:2,signed_cents:260,error_code:null});
      }
      return send(items[0]);
    });
    await page.goto('https://finai.test/sp01/index.html');
    await page.getByLabel('Kanal').selectOption('rma');
    assert(await page.getByLabel('Ključ izvorne prodaje').isVisible());
    await page.getByLabel('Kanal').selectOption('pos');
    for (const [label,value] of [['Ključ dogodka','P-1'],['Artikel','SKU'],['Količina','2'],['Cena','130']])
      await page.getByLabel(label).fill(value);
    await page.getByText('Pošlji dogodek').click();
    await page.getByText('Ponovi P-1').click();
    await page.locator('#net').filter({hasText:'2,60'}).waitFor();
    assert(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth));
    await page.getByText('Preveri zalogo in knjižbe').click();
    await page.getByText(/Usklajeno.*knjižbe 6/).waitFor();
    for (const [partner,kind] of [['SUP','supplier'],['EXT','subcontractor']]) {
      await page.getByLabel('Šifra partnerja').fill(partner);
      await page.getByLabel('Vloga partnerja').selectOption(kind);
      await page.getByText('Dodaj partnerja').click();
      await page.getByText('Partner dodan · ' + partner).waitFor();
    }
    await page.getByLabel('Število izdelkov').fill('2');
    await page.getByText('Dodaj material').click();
    for (const [i,sku,quantity] of [[0,'A','3'],[1,'B','1']]) {
      await page.getByLabel('Oznaka SKU').nth(i).fill(sku);
      await page.getByLabel('Poraba na izdelek').nth(i).fill(quantity);
    }
    await page.getByText('Izračunaj potrebe').click();
    await page.getByText(/LOT L1.*prevzem R1/).waitFor();
    assert.match(await page.locator('#planResult').innerText(),/1,20.*manjka 2/s);
    assert(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth));
    await page.getByLabel('Število izdelkov').fill('3');
    assert.equal(await page.locator('#planResult').innerText(),'');
    await page.getByLabel('Število izdelkov').fill('2');
    await page.getByText('Izračunaj potrebe').click();
    await page.getByText('Primanjkljaj materiala').waitFor();
    for (const available of [false,true]) {
      complete = available;
      if (complete) await page.getByText('Izračunaj potrebe').click();
      await page.getByLabel('Oznaka načrta').fill(complete ? 'D2' : 'D1');
      await page.getByText('Shrani načrt').click();
      await page.getByText(complete ? 'Izdaj material' : 'Pripravi osnutek nabave').click();
      await page.getByText(complete ? 'Izdaja materiala · D2' : 'Osnutek nabave · D1').waitFor();
      if (!complete) {
        await page.getByLabel('Šifra dobavitelja').fill('SUP');
        await page.getByText('Ustvari naročilo').click();
        for (const n of [1,2]) {
          await page.getByLabel('Oznaka prevzema').fill('R'+n);
          await page.getByLabel('Prevzeti LOT').fill('B'+n);
          await page.getByLabel('Število kosov').fill('1');
          await page.getByLabel('Nabavna vrednost enote').fill('10');
          await page.getByText('Potrdi prevzem B').click();
          await page.getByText(n===1 ? 'D1 · Delno prevzeto' : 'D1 · Prevzeto').waitFor();
        }
      }
    }
    assert.equal(await page.getByLabel('Oznaka izdaje').inputValue(),'D2');
    await page.getByLabel('SKU končnega izdelka').fill('FG');
    await page.getByLabel('Šifra kooperanta').fill('EXT');
    await page.getByLabel('Strošek kooperanta').fill('60');
    await page.getByText('Začni proizvodnjo').click();
    await page.getByText('D2 · V izdelavi').waitFor();
    actor = 2;
    await page.reload();
    await page.getByLabel('Oznaka izdaje').fill('D2');
    await page.getByText('Odpri nalog').click();
    for (const decision of ['hold','pass']) {
      await page.getByLabel('Oznaka zapisnika').fill('QC-' + decision);
      await page.getByLabel('Odločitev kontrole').selectOption(decision);
      await page.getByText('Zabeleži kontrolo').click();
      await page.getByText(decision === 'hold' ? 'D2 · Zadržano' : 'D2 · Kakovost potrjena').waitFor();
    }
    actor = 1;
    await page.reload();
    await page.getByLabel('Oznaka izdaje').fill('D2');
    await page.getByText('Odpri nalog').click();
    const serials = page.getByLabel('Serijske številke');
    await serials.fill('SN1\nSN1');
    await page.getByText('Zaključi proizvodnjo').click();
    assert(await serials.evaluate(el => !el.validity.valid));
    await serials.fill('SN1\nSN2');
    await page.getByText('Zaključi proizvodnjo').click();
    await page.getByText('D2 · Zaključeno').waitFor();
    await page.getByText('SN2').click();
    await page.getByText('Sled izdelka · SN2').waitFor();
    await page.getByText('A · L1 · R1 · 6').waitFor();
    assert(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth));
    await page.getByText('Pripravi prodajo izdelka').click();
    await page.getByLabel('Ključ dogodka').fill('SL');
    await page.getByLabel('Cena enote').fill('250');
    await page.getByText('Pošlji dogodek').click();
    await page.locator('#event-SL').getByText(/marža 1,50/).waitFor();
    await page.locator('#event-SL').getByText('Sled izdelka SN2').click();
    await page.getByText('Pripravi vračilo izdelka').click();
    await page.getByLabel('Ključ dogodka').fill('RT');
    await page.getByText('Pošlji dogodek').click();
    await page.locator('#event-RT').getByText('Sled izdelka SN2').click();
    await page.getByText(/Neto prodaja.*marža 0,00/).waitFor();
    await page.getByText('Prikaži glavno knjigo').click();
    await page.locator('#journal summary').click();
    await page.getByText(/V breme 310.*v dobro 220/).waitFor();
    await page.getByLabel('Oznaka izdaje').fill('D2');
    await page.getByText('Arhiviraj dokumente').click();
    await page.getByText('Arhivirano · D2').waitFor();
    await page.getByText('Preveri obnovitev').click();
    await page.getByText('Obnovitev preverjena · D2').waitFor();
    await page.getByText('Prikaži bruto bilanco').click();
    await page.getByText('Poknjiženo 0 · čaka 1').waitFor();
    await page.getByText('Poknjiži čakajoče testne zapise').click();
    await page.getByText('Poknjiženo 1 · čaka 0').waitFor();
    await page.getByText('Preizkusi obnovo podatkov').click();
    await page.getByText('Tabele · 4 · vrstice · 18').waitFor();
    await page.getByLabel('Del oznake dokumenta').fill('D');
    await page.getByText('Poišči dokumente').click();
    await page.getByText('D2 · različica 0').click();
    await page.getByText('Izvorni dokument').click();
    await page.locator('#docView pre').filter({hasText:'FG'}).waitFor();
    await page.getByLabel('Enolični ključ opombe').fill('N1');
    await page.getByLabel('Testna opomba').fill('Pregledano');
    await page.getByText('Dodaj opombo').click();
    await page.getByText('D2 · različica 1').waitFor();
    await page.getByText('Pregledano',{exact:true}).waitFor();
    assert(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth));
    await page.getByLabel('Obračunsko obdobje').fill(period);
    for (const row of documents) {
      await page.getByLabel('Vrsta listine').selectOption(row.kind);
      await page.getByLabel('Oznaka listine').fill(row.document);
      await page.getByLabel('Osnova (centi EUR)').fill(String(row.net_cents));
      if (row.vat_bps) {
        await page.getByLabel('Obračun DDV').selectOption('auto');
        await page.getByLabel('Stopnja DDV').fill('22');
      } else await page.getByLabel('DDV (centi EUR)').fill(String(row.tax_cents));
      if (row.advance) await page.getByLabel('Oznaka predplačila').fill(row.advance);
      if (row.source) await page.getByLabel('Oznaka prvotnega računa').fill(row.source);
      await page.getByText('Knjiži testno listino').click();
      await page.locator('#financeView summary').filter({hasText:' · ' + row.document + ' · '}).waitFor();
      if (row.advance) await page.getByText(/za plačilo 4,88/).waitFor();
    }
    await page.getByText('Odprte postavke',{exact:true}).click();
    await page.getByText(/Terjatve 4,27/).waitFor();
    await page.getByLabel('Oznaka izpiska').fill('S1');
    await page.getByLabel('Vrstice izpiska').fill('IS;in;427\nRC;out;244');
    await page.getByText('Uvozi izpisek').click();
    await page.getByText(/Terjatve 0,00/).waitFor();
    await page.getByText(/S1 · IS · breme bank/).waitFor();
    await page.getByText('Finančni izkazi').click();
    await page.getByText(/Sredstva 3,49.*kapital 2,50/).waitFor();
    await page.getByText('Preglej obdobje').click();
    await page.getByText(/Izhodni DDV 0,99.*razlika 0,55/).waitFor();
    await page.getByText(/AD · Predplačilo · 22 %/).waitFor();
    await page.getByText(/Poslovni izid · 2,50/).waitFor();
    await page.getByLabel('Potrjujem zaključek obdobja').check();
    await page.getByText('Zaključi testno obdobje').click();
    await page.getByText('2026-12 · zaključeno').waitFor();
    assert.equal(await page.locator('#financeView summary').count(),4);
    assert(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth));
    await page.setViewportSize({width:1366,height:768});
    assert(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth));
    company++;
    await page.getByText('Osveži podatke').click();
    await page.getByText(/Podjetje se je spremenilo/).waitFor();
    assert.equal(await page.locator('#planResult').textContent(),'');
    assert.equal(await page.locator('#production').textContent(),'');
    assert.equal(await page.locator('#financeView').textContent(),'');
    assert.equal(await page.locator('#financePeriod').inputValue(),'');
    assert.equal(await page.locator('#docView').textContent(),'');
    assert.equal(await page.locator('#docQuery').inputValue(),'');
    assert.equal(await page.locator('#journal').textContent(),'');
    assert.equal(await page.locator('details').count(),0);
    console.log('SP01 UI synthetic HTTP fixture PASS');
  } finally { await browser.close(); }
})().catch(error => {console.error(error);process.exitCode=1;});
