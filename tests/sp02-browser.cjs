const { chromium } = require('playwright-core');
const { execFileSync } = require('node:child_process');
const assert = require('node:assert/strict');
const password = require('node:crypto').randomBytes(32).toString('hex');
const expected = require('./fixtures/sp02-paid-sale.json').expected;
const base = 'http://127.0.0.1:8765';
(async()=>{
  const {c,period,order} = JSON.parse(execFileSync('php',[__dirname+'/sp02-seed.php'],{input:password,encoding:'utf8'}));
  const browser = await chromium.launch({executablePath:process.env.CHROMIUM_PATH});
  try {
    async function login(who,width) {
      const page = await browser.newPage({viewport:{width,height:844}});
      page.setDefaultTimeout(10000);
      await page.goto(base+'/up');
      const statuses = await page.evaluate(async ({who,password,c})=>{
        async function send(method,url,body) {
          const headers={Accept:'application/json','Content-Type':'application/json'};
          if (body) headers['X-XSRF-TOKEN']=decodeURIComponent(document.cookie.split('; ').find(x=>x.startsWith('XSRF-TOKEN=')).slice(11));
          const response=await fetch(url,{headers,method,body:JSON.stringify(body)});
          return response.status;
        }
        return [await send('GET','/sanctum/csrf-cookie'),await send('POST','/login',{email:who+'@example.test',password}),
          await send('GET','/sanctum/csrf-cookie'),await send('PUT','/api/me/active-company',{company_id:c})];
      },{who,password,c});
      assert.deepEqual(statuses,[204,200,204,200]);
      await page.goto(base+'/sp01/index.html');
      await page.locator('#workspace').waitFor();
      return page;
    }
    const pages = await Promise.all([login('one',390),login('two',1366)]);
    async function openShop(page) {
      await page.locator('#shopId').fill(String(order));
      await page.getByRole('button',{name:'Odpri spletno naročilo'}).click();
      await page.locator('#shopDetails h3').waitFor();
    }
    const [buyer,checker]=pages;
    await openShop(buyer);
    await buyer.getByLabel('LOT za BOX',{exact:false}).fill('L1');
    await buyer.getByRole('button',{name:'Rezerviraj vse vrstice'}).click();
    await buyer.getByText('Rezervirano · SYN-7001-SHOPIFY').waitFor();
    await openShop(checker);
    await checker.getByRole('button',{name:'Potrdi izdajo'}).click();
    await checker.getByText('Izdano · SYN-7001-SHOPIFY').waitFor();
    await Promise.all(pages.map(async page=>{
      await page.locator('#financePeriod').fill(period);
      await page.locator('#sourceLinks').fill('GR1;P\nSHOP:'+order+':1;S');
      await page.locator('#unifiedPreview').press('Enter');
      await page.locator('#integratedReport h3').waitFor();
      assert.equal(await page.locator('meter').count(),3);
      assert.match(await page.locator('.kpis').innerText(),/50,00/);
      assert.equal(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),true);
      await page.locator('#integratedReport summary').first().click();
      await page.getByLabel('Tema',{exact:true}).selectOption({label:'Svetla'});
      await page.getByLabel('Podrobnost').selectOption({label:'Napredno'});
      await page.locator('.reportColumns section:last-child summary').first().press('Enter');
      await page.locator('#integratedReport input[type=checkbox]').check();
      assert.match(await page.locator('#integratedReport').textContent(),/SYN-7001-SHOPIFY/);
    }));
    const results = await Promise.all(pages.map(async page=>{
      const response=page.waitForResponse(r=>r.url().endsWith('/unifiedPost'));
      await page.getByRole('button',{name:'Knjiži v testno glavno knjigo'}).click();
      const r=await response;
      assert.equal(r.status(),200);
      const {data}=await r.json();
      for (const [field,value] of Object.entries(expected)) if (field!=='purchase_cents') assert.equal(data[field],value,field);
      assert.deepEqual([data.result_cents,data.net_cash_cents,data.tax_due_cents,data.assets.inventory],[5000,6100,1100,0]);
      await page.getByText('Knjiženo · '+period).waitFor();
      return data;
    }));
    assert.deepEqual(results.map(r=>r.new_journals).sort(),[0,5]);
    assert.deepEqual(results[0].journals,results[1].journals);
    const page=pages[0];
    await page.locator('#integratedReport input[type=checkbox]').check();
    await page.getByRole('button',{name:'Zakleni obdobje'}).click();
    await page.getByText('Zaključeno obdobje · '+period).waitFor();
    console.log('SP02 PASS: signed Shopify, warehouse reservation and independent approval, two signed-in Chromium sessions 390/1366, MariaDB replay [0,5], 5000/6100/1100 cents, lock');
  } finally { await browser.close(); }
})().catch(err=>{console.error(err.message); process.exitCode=1;});
