const {test,expect}=require("@playwright/test");

test("field app shell works without network after first visit and isolates synthetic tenants",async({page,context})=>{
 await page.goto("/field/");
 await expect(page.getByRole("heading",{name:"Dobavnica na terenu"})).toBeVisible();
 await expect(page.getByRole("button",{name:"Preveri testno različico"})).toBeDisabled();
 await expect(page.getByRole("button",{name:"Ročno pošlji šifriran demo"})).toBeDisabled();
 await expect(page.getByRole("button",{name:"Ročno obnovi iz testnega API-ja"})).toBeDisabled();
 await expect(page.getByText("Sinhronizacija je varnostno izključena.",{exact:false})).toBeVisible();
 await expect(page).toHaveTitle(/FinAI/i);
 await page.waitForFunction(async()=>{
   if(!("serviceWorker" in navigator))return false;
   await navigator.serviceWorker.ready;
   return true;
 });
 await page.reload();
 await page.waitForFunction(() => Boolean(navigator.serviceWorker.controller));
 const company=page.getByLabel("Podjetje");
 await expect(page.getByText("SYNTH-DOB-2026-0048")).toBeVisible();
 await company.selectOption("2");
 await expect(page.getByText("SYNTH-DOB-2026-B001")).toBeVisible();
 await expect(page.getByText("SYNTH-DOB-2026-0048")).toHaveCount(0);
 await context.setOffline(true);
 await page.goto("/field/");
 await expect(page.getByRole("heading",{name:"Dobavnica na terenu"})).toBeVisible();
 await expect(page.getByRole("status",{name:"Stanje omrežja"})).toContainText("brez povezave");
 await expect(page.getByLabel("Podjetje")).toHaveValue("1");
 await page.getByLabel("Podjetje").selectOption("3");
 await expect(page.getByText("SYNTH-DOB-2026-C001")).toBeVisible();
 await expect(page.getByRole("button",{name:"Shrani šifrirano"})).toBeDisabled();
 await company.selectOption("1");
 await expect(page.getByText("SYNTH-DOB-2026-0048")).toBeVisible();
 const review=page.locator("details").filter({hasText:"Preveri količine s prepoznavo"});
 await review.locator("summary").click();
 const guide=page.locator("details").filter({hasText:"FinAI Academy · pomoč pri dobavi"});
 await guide.locator(":scope > summary").click();
 await guide.getByRole("button",{name:"Napredno",exact:true}).click();
 await expect(guide.getByText(/Vsak dogodek ima UUID/)).toBeVisible();
 const capture=review.locator('input[type="file"]').first();
 async function raster(blank){
  const png=await review.locator('svg').first().evaluate((svg,blank)=>{
   const canvas=document.createElement("canvas");
   canvas.width=480;canvas.height=240;
   const ctx=canvas.getContext("2d");
   ctx.fillStyle="white";ctx.fillRect(0,0,480,240);
   if(!blank){
    ctx.scale(10,10);ctx.fillStyle="black";
    ctx.fill(new Path2D(svg.querySelector("path").getAttribute("d")));
   }
   return canvas.toDataURL("image/png").split(",")[1];
  },blank);
  return {name:"synthetic.png",mimeType:"image/png",buffer:Buffer.from(png,"base64")};
 }
 await capture.setInputFiles(await raster(true));
 await expect(review.getByText(/Zajem zavrnjen/)).toBeVisible();
 await expect(review.getByRole("button",{name:"Preberi količine"})).toHaveCount(0);
 await capture.setInputFiles(await raster(false));
 await expect(review.getByText(/Slika preverjena/)).toBeVisible();
 await review.getByRole("button",{name:"Preberi količine"}).click();
 await expect(review.getByText("Predlog · 2 kos")).toBeVisible();
 await review.getByText("Zavrni predlog").click();
 await expect(review.getByText("Predlog · 2 kos")).toHaveCount(0);
 await review.getByRole("button",{name:"Preberi količine"}).click();
 const area=review.getByRole("combobox",{name:"Enota za pregled 2"});
 await area.selectOption("cm²");
 const measured=review.getByRole("textbox",{name:/Preverjena količina 2/});
 await measured.fill("49999");
 await review.getByText("Preveril sem vse količine in jih potrjujem").click();
 await expect(review.getByText(/Predlog ni potrjen/)).toBeVisible();
 await expect(review.getByText("Potrjeno · 2 kos")).toHaveCount(0);
 await measured.fill("50000");
 await review.getByText("Preveril sem vse količine in jih potrjujem").click();
 await expect(review.getByText("Potrjeno · 2 kos")).toBeVisible();
 await company.selectOption("2");
 await expect(review.getByText("Potrjeno · 2 kos")).toHaveCount(0);
 await context.setOffline(false);
});

test("field offline shell never serves a fabricated API response",async({page,context})=>{
 await page.goto("/field/");
 await page.waitForFunction(async()=>{
   if(!navigator.serviceWorker)return false;
   await navigator.serviceWorker.ready;
   return true;
 });
 await page.reload();
 await page.waitForFunction(()=>Boolean(navigator.serviceWorker.controller));
 await context.setOffline(true);
 const result=await page.evaluate(async()=>{
  try{const r=await fetch("/api/me",{credentials:"include"});return r.status}
  catch{return "offline-error"}
 });
 expect(result).toBe("offline-error");
 await context.setOffline(false);
});


test("reviewed event and both sealed records survive IndexedDB reload",async({page:p})=>{
 const fs=require("node:fs");
 await p.route('**/*',r=>{
  const path=new URL(r.request().url()).pathname;
  if(path==='/synthetic-idb/')return r.fulfill({contentType:'text/html',body:'<title>FinAI IDB</title>'});
  if(path==='/lib/sha256Sync.mjs')return r.fulfill({contentType:'text/javascript',body:fs.readFileSync('app/lib/sha256Sync.mjs')});
  if(['/demoReceiptOutbox.mjs','/demoDeliveryProof.mjs','/mobileProofVault.mjs'].includes(path))return r.fulfill({contentType:'text/javascript',body:fs.readFileSync('app/documents'+path)});
  return r.abort();
 });
 await p.goto('/synthetic-idb/');
 const ids=await p.evaluate(async()=>{
  const q=await import('/demoReceiptOutbox.mjs'),d=await import('/demoDeliveryProof.mjs'),v=await import('/mobileProofVault.mjs');
  const phrase='demo-browser-test-only-2026';
  async function seal(signer){return v.encryptDemoProof(await d.finalizeDemoDelivery({companyId:1,document:d.deliverySample(1),signer,accepted:true,signature:'data:image/png;base64,iVBORw0KGgo'+'A'.repeat(100)}),1,phrase)}
  const a=await q.queueEncryptedDemoProof(await seal('Demo A'),1,0,phrase);
  const c=await q.updateDemoOutbox(q.markSyncConflict(a,1,1),1,phrase);
  const remote={company_id:1,document_id:a.documentId,demo_only:true,real_sync_enabled:false,version:1,envelope:await seal('Demo B')};
  const n=await q.requeueReviewedConflict(c,1,phrase,{latest:async()=>remote},()=>true);
  return [a.clientEventId,n.clientEventId];
 });
 await p.reload();
 const result=await p.evaluate(async([old,id])=>{
  const q=await import('/demoReceiptOutbox.mjs'),v=await import('/mobileProofVault.mjs');
  const n=await q.readDemoOutbox(1);
  if(n.clientEventId!==id||n.expectedVersion!==1||id===old||n.state!=='queued'||await q.readDemoOutbox(2))throw Error('queue');
  const history=await new Promise((resolve,reject)=>{
    const db=indexedDB.open('finai-synthetic-receipt-outbox-v2',1);
    db.onsuccess=()=>{const req=db.result.transaction('pending').objectStore('pending').get(n.id+':review:'+id);req.onsuccess=()=>resolve(req.result.value);req.onerror=reject};
  });
  const decrypt=e=>v.decryptDemoProof(e,1,'demo-browser-test-only-2026');
  if(history.prior.clientEventId!==old||(await decrypt(history.prior.envelope)).signer!=='Demo A'||(await decrypt(history.serverEnvelope)).signer!=='Demo B')throw Error('history');
  return 'Chromium IDB reload, isolation and both sealed records PASS';
 },ids);
 expect(result).toContain("PASS");
});
