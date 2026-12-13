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
    await page.route('**/*', async route => {
      const req = route.request();
      const url = new URL(req.url()).pathname;
      const send = data => route.fulfill({json:{data}});
      if (/^\/sp01\/(index.html|commerce.js|screen.css)$/.test(url))
        return route.fulfill({path:path.join(__dirname,'../public',url)});
      if (url === '/api/me/active-company') return send({id:company,name:'Demo'});
      if (url === '/sanctum/csrf-cookie') return route.fulfill({status:204,headers:{'set-cookie':'XSRF-TOKEN=demo%3D; Path=/'}});
      const api = '/api/companies/7/demo/sp01';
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
      if (url === api+'/reconcile') return send({lots:2,movements:4,entries:6});
      if (url === api) return send({items,net_cents:items[0]?.signed_cents || 0,errors:[]});
      if (![api+'/events',api+'/retry'].includes(url)) return route.abort();
      assert.equal(req.headers()['x-xsrf-token'],'demo=');
      if (url.endsWith('events')) {
        const data = req.postDataJSON();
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
    }
    await page.setViewportSize({width:1366,height:768});
    assert(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth));
    company++;
    await page.getByText('Osveži podatke').click();
    await page.getByText(/Podjetje se je spremenilo/).waitFor();
    assert.equal(await page.locator('#planResult').textContent(),'');
    assert.equal(await page.locator('details').count(),0);
    console.log('SP01 UI synthetic HTTP fixture PASS');
  } finally { await browser.close(); }
})().catch(error => {console.error(error);process.exitCode=1;});
