const { chromium } = require('playwright-core');
const { execFileSync } = require('node:child_process');
const assert = require('node:assert/strict');
const fs = require('node:fs/promises');
const path = require('node:path');
const password = require('node:crypto').randomBytes(32).toString('hex');
const expected = require('./fixtures/sp02-paid-sale.json').expected;
const base = 'http://127.0.0.1:8765';
(async()=>{
  const {c,period,order,returnCompany} = JSON.parse(execFileSync('php',[__dirname+'/sp02-seed.php'],{input:password,encoding:'utf8'}));
  const browser = await chromium.launch({executablePath:process.env.CHROMIUM_PATH});
  try {
    async function login(who,width,tenant=c) {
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
      },{who,password,c:tenant});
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
    const dir=path.join(process.env.RUNNER_TEMP,'sp02-evidence');
    await fs.mkdir(dir,{recursive:true});
    await Promise.all(pages.map(async (page,index)=>{
      const width=page.viewportSize().width;
      const panel=page.locator('#integratedReport');
      const buttons=panel.locator('.kpis button');
      const detail=panel.locator('#metricSources');
      assert.equal(await buttons.count(),9);
      assert.match(await panel.innerText(),/Prilivi 183,00.*odlivi 122,00.*razlika 61,00/);
      assert.match(await panel.innerText(),/stanje znašalo 61,00/);
      assert.equal(await page.evaluate(data=>{
        data.tax_due_cents+=1;
        try { reconcileMetrics(data); } catch (e) { return e.message==='document'; }
        return false;
      },results[index]),true);
      for (let i=0;i<9;i++) {
        await buttons.nth(i).press('Enter');
        assert.equal(await detail.locator('h4:focus').count(),1);
        assert.equal(await detail.locator('li').count()>0,true);
        assert.match(await detail.innerText(),/temeljnica/);
        if (i===4) {
          assert.match(await detail.innerText(),/183,00/);
          const filter=detail.getByRole('searchbox');
          await filter.fill('NO-SUCH-REFERENCE');
          assert.equal(await detail.locator('li:visible').count(),0);
          await filter.fill('temeljnica');
          assert.match(await detail.locator('[role=status]').innerText(),/61,00/);
          await filter.fill('');
        }
        if (i===8) assert.match(await detail.innerText(),/22,00/);
        await page.keyboard.press('Escape');
        assert.equal(await detail.isHidden(),true);
        assert.equal(await buttons.nth(i).evaluate(b=>document.activeElement===b),true);
      }
      await page.addScriptTag({path:require.resolve('axe-core/axe.min.js')});
      for (const theme of ['Temna','Svetla']) {
        const prefs=panel.locator('summary').first();
        await prefs.click();
        await page.getByLabel('Tema',{exact:true}).selectOption({label:theme});
        await prefs.click();
        await buttons.nth(index ? 8 : 4).press('Enter');
        assert.equal(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),true);
        assert.equal(await page.locator('body').getAttribute('data-theme'),theme);
        // Independent numeric checks of the critical solid-color text and focus pairs.
        const contrast=await page.evaluate(()=>{
          const rgb=c=>c.match(/[\d.]+/g).map(Number);
          const paint=el=>{
            for (let node=el;node;node=node.parentElement) {
              const c=rgb(getComputedStyle(node).backgroundColor);
              if (c.length===3 || c[3]===1) return c;
              if (c[3]!==0) throw Error('Unexpected non-solid background');
            }
            throw Error('No painted background');
          };
          const luminance=c=>c.slice(0,3).map(v=>v/255).map(v=>v<=0.04045?v/12.92:((v+0.055)/1.055)**2.4)
            .reduce((sum,v,i)=>sum+v*[.2126,.7152,.0722][i],0);
          const ratio=(a,b)=>{const x=luminance(a),y=luminance(b);return (Math.max(x,y)+.05)/(Math.min(x,y)+.05)};
          const selectors=['#integratedReport h3','.kpis button','#metricSources li','#metricSources [role=status]',
            '#metricSources input','#unifiedPreview','#sourceLinks'];
          const samples=selectors.flatMap(selector=>{
            const nodes=[...document.querySelectorAll(selector)].filter(el=>el.getClientRects().length && !el.disabled);
            if (!nodes.length && selector!=='#unifiedPreview') throw Error('Missing contrast sample '+selector);
            return nodes.map(el=>({selector,ratio:ratio(rgb(getComputedStyle(el).color),paint(el)),min:4.5}));
          });
          const focused=document.querySelector('#metricSources h4:focus');
          if (!focused) throw Error('Missing keyboard focus');
          const style=getComputedStyle(focused);
          samples.push({selector:'focus outline',ratio:ratio(rgb(style.outlineColor),paint(focused.parentElement)),
            min:3,visible:style.outlineStyle!=='none' && parseFloat(style.outlineWidth)>=2});
          return samples;
        });
        for (const sample of contrast) assert.ok(sample.ratio>=sample.min && sample.visible!==false,JSON.stringify(sample));
        const scan=await page.evaluate(async ()=>{
          const r=await window.axe.run(document.querySelector('#unified'),{
            runOnly:{type:'tag',values:['wcag2a','wcag2aa','wcag21a','wcag21aa']}});
          return {passes:r.passes.length,incomplete:r.incomplete.map(x=>x.id),
            violations:r.violations.map(v=>[v.id,v.nodes.map(n=>n.target)])};
        });
        scan.contrast=contrast;
        console.log(width,theme,JSON.stringify(scan));
        assert.ok(scan.passes>0);
        assert.deepEqual(scan.violations,[]);
        const file=path.join(dir,width+'-'+theme);
        await fs.writeFile(file+'.json',JSON.stringify(scan,null,2));
        await panel.screenshot({path:file+'.png',animations:'disabled'});
        await detail.locator('button').click();
      }
    }));
    const page=pages[0];
    await page.locator('#integratedReport input[type=checkbox]').check();
    await page.getByRole('button',{name:'Zakleni obdobje'}).click();
    await page.getByText('Zaključeno obdobje · '+period).waitFor();
    await page.locator('#invoiceKind').selectOption('credit');
    await page.locator('#refundCredit').check();
    await page.locator('#invoiceKind').selectOption('issued');
    assert.equal(await page.locator('#refundCredit').isChecked(),false);
    assert.equal(await page.locator('#refundCredit').isDisabled(),true);
    await page.locator('#units').fill('2');
    const material=page.locator('#materials');
    await material.locator('.addPart').first().press('Enter');
    const fields=material.locator('input');
    for (const [i,value] of ['KIT','3','PART','2'].entries()) await fields.nth(i).fill(value);
    const calc=page.waitForResponse(r=>r.url().endsWith('/plan'));
    await page.getByRole('button',{name:'Izračunaj potrebe'}).click();
    const response=await calc;
    assert.equal(response.status(),200);
    assert.equal((await response.json()).data.items[0].required,12);
    assert.equal(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),true);
    const returns=await login('one',390,returnCompany);
    await returns.locator('#financePeriod').fill(period);
    await returns.locator('#purchaseKey').fill('RETPO');
    await returns.getByRole('button',{name:'Odpri nabavno naročilo'}).click();
    await returns.getByLabel('Izvorni knjiženi račun').fill('RETP');
    await returns.getByLabel('Oznaka dobropisa').fill('RETCN');
    await returns.getByLabel('Količina za vračilo').fill('1');
    await returns.getByRole('button',{name:'Pripravi vračilo'}).click();
    await returns.getByRole('button',{name:'Potrdi vračilo in knjiženje'}).waitFor();
    const returned=returns.waitForResponse(r=>r.url().endsWith('/supplierReturn'));
    await returns.getByRole('button',{name:'Potrdi vračilo in knjiženje'}).press('Enter');
    const rr=await returned;
    assert.equal(rr.status(),200);
    const rd=(await rr.json()).data;
    assert.equal(rd.assets.inventory,500);
    assert.equal(rd.open_items.payable,0);
    // First return offsets the unpaid half: one credit-note journal.
    assert.equal(rd.new_journals,1,'Unpaid supplier return: new journal count');
    assert.equal(rd.debit_cents,rd.credit_cents,'Supplier return: balanced ledger');
    assert.equal(rd.assets_cents,rd.liabilities_cents+rd.result_cents,'Supplier return: accounting equation');
    await returns.getByText('Vračilo knjiženo · RETCN').waitFor();
    assert.equal(await returns.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),true);
    await returns.getByRole('button',{name:'Odpri arhiv naročila'}).click();
    await returns.locator('#docView').getByText(/RETCN/).first().waitFor();
    // The remaining receipt quantity is paid, so this second return creates a refund receivable.
    await returns.getByRole('button',{name:'Odpri nabavno naročilo'}).click();
    await returns.getByLabel('Izvorni knjiženi račun').fill('RETP');
    await returns.getByLabel('Oznaka dobropisa').fill('RETCN2');
    await returns.getByLabel('Količina za vračilo').fill('1');
    await returns.getByRole('button',{name:'Pripravi vračilo'}).click();
    await returns.getByRole('button',{name:'Potrdi vračilo in knjiženje'}).press('Enter');
    await returns.getByText('Vračilo knjiženo · RETCN2').waitFor();
    await returns.getByRole('button',{name:'Odprte postavke',exact:true}).last().click();
    await returns.getByRole('button',{name:'Sled vračila RETCN2'}).press('Enter');
    const trace=returns.locator('#refundTraces details');
    await trace.locator('summary:focus').waitFor();
    assert.equal(await trace.getAttribute('open'),'');
    assert.match(await trace.innerText(),/Prvotni račun RETP/);
    assert.match(await trace.innerText(),/Dobropis RETCN2/);
    assert.match(await trace.innerText(),/Terjatev do dobavitelja/);
    assert.match(await trace.innerText(),/Za vračilo 6,10.*poravnano 0,00.*odprto 6,10/);
    await returns.locator('#bankKey').fill('RETREFUND');
    await returns.locator('#bankLines').fill('RETCN2;in;610');
    const statement=returns.waitForResponse(r=>r.url().endsWith('/statement'));
    await returns.locator('#bankForm button').click();
    assert.equal((await statement).status(),200);
    await returns.getByRole('button',{name:'Sled vračila RETCN2'}).press('Enter');
    await trace.locator('summary:focus').waitFor();
    assert.match(await trace.innerText(),/poravnano 6,10.*odprto 0,00/);
    assert.match(await trace.innerText(),/Bančni izpisek RETREFUND/);
    assert.equal(await returns.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),true);
    const viewer=await login('reader',1366,returnCompany);
    await viewer.locator('#financePeriod').fill(period);
    await viewer.locator('#openItems').press('Enter');
    await viewer.getByRole('button',{name:'Sled vračila RETCN2'}).press('Enter');
    await viewer.locator('#refundTraces summary:focus').waitFor();
    assert.equal(await viewer.getByRole('button',{name:'Knjiži v testno glavno knjigo'}).count(),0);
    await viewer.getByRole('button',{name:'Odpri arhiv naročila RETPO'}).press('Enter');
    await viewer.locator('#docView').getByText(/RETCN2/).first().waitFor();
    assert.equal(await viewer.getByRole('button',{name:'Dodaj opombo'}).count(),0);
    // The test reader can inspect a previously recorded synthetic POS attempt,
    // but no payment/retry/ledger command is exposed in the audit panel.
    const posAttempt='SYN-BROWSER-AUDIT';
    const observe=await returns.evaluate(async ({tenant,attempt})=>{
      const response=await fetch('/api/companies/'+tenant+'/demo/sp01/posObserve',{
        method:'POST',headers:{Accept:'application/json','Content-Type':'application/json',
        'X-XSRF-TOKEN':decodeURIComponent(document.cookie.split('; ').find(x=>x.startsWith('XSRF-TOKEN=')).slice(11))},
        body:JSON.stringify({attempt,amount_cents:123,outcome:'timeout'})});
      return response.status;
    },{tenant:returnCompany,attempt:posAttempt});
    assert.equal(observe,200);
    await viewer.locator('#posKey').fill(posAttempt);
    await viewer.getByRole('button',{name:'Preglej testni poskus'}).press('Enter');
    await viewer.locator('#posResult:focus').waitFor();
    assert.match(await viewer.locator('#posResult').innerText(),/Čaka na neodvisni pregled/);
    assert.match(await viewer.locator('#posResult').innerText(),/1,23/);
    assert.equal(await viewer.locator('#posResult button').count(),0);
    assert.match(await viewer.locator('#posResult').innerText(),/knjiženje niso dovoljeni/);
    const forbidden=await viewer.evaluate(async ({tenant,other,attempt,period})=>{
      const headers={Accept:'application/json','Content-Type':'application/json',
        'X-XSRF-TOKEN':decodeURIComponent(document.cookie.split('; ').find(x=>x.startsWith('XSRF-TOKEN=')).slice(11))};
      const requests=[
        [tenant,'posObserve',{attempt:'SYN-FORBIDDEN-ATTEMPT',amount_cents:123,outcome:'timeout'}],
        [other,'posObserve',{attempt,amount_cents:123,outcome:'timeout'}],
        [tenant,'unifiedPost',{period,links:[],digest:'0'.repeat(64)}]
      ];
      return Promise.all(requests.map(async ([company,action,body])=>(await fetch('/api/companies/'+company+'/demo/sp01/'+action,
        {method:'POST',headers,body:JSON.stringify(body)})).status));
    },{tenant:returnCompany,other:c,attempt:posAttempt,period});
    assert.deepEqual(forbidden,[403,403,403]);
    await viewer.locator('#posResult summary').press('Enter');
    assert.match(await viewer.locator('#posResult').innerText(),/SHA256/);
    await viewer.getByRole('button',{name:'Osveži podatke'}).press('Enter');
    await viewer.getByText('Podatki osveženi.',{exact:true}).waitFor();
    assert.equal(await viewer.locator('#posResult').innerText(),'');
    console.log('SP03 synthetic POS read-only browser audit PASS');
    await viewer.close();
    await returns.close();
    console.log('SP03 refund trace: partial paid receipt, exact credit, settlement, keyboard focus and read-only archive PASS');
    console.log('SP02 supplier return browser PASS');
    console.log('SP03 PASS: nested BOM, refund toggle, filtered KPI subtotal');
    console.log('SP02 PASS: signed Shopify, warehouse reservation and independent approval, two signed-in Chromium sessions 390/1366, MariaDB replay [0,5], 5000/6100/1100 cents, lock');
  } finally { await browser.close(); }
})().catch(err=>{console.error(err.stack || err.message); process.exitCode=1;});
