const {test,expect}=require("@playwright/test");

async function signSynthetic(page){
 const canvas=page.getByLabel("Površina za demonstracijski podpis");
 await expect(canvas).toBeVisible();
 await canvas.scrollIntoViewIfNeeded();
 const box=await canvas.boundingBox();
 expect(box).toBeTruthy();
 if(page.viewportSize().width<=480){
  await canvas.evaluate(el=>{
   const rect=el.getBoundingClientRect();
   const point=(x,y)=>new Touch({identifier:1,target:el,
    clientX:rect.left+x,clientY:rect.top+y,
    pageX:rect.left+x,pageY:rect.top+y,
    screenX:rect.left+x,screenY:rect.top+y});
   const emit=(type,touch,active)=>el.dispatchEvent(new TouchEvent(type,{
    bubbles:true,cancelable:true,touches:active?[touch]:[],
    targetTouches:active?[touch]:[],changedTouches:[touch]
   }));
   emit("touchstart",point(20,40),true);
   for(let i=1;i<=8;i++)emit("touchmove",point(20+i*10,40+i*4),true);
   emit("touchend",point(100,72),false);
  });
 }else{
  await page.mouse.move(box.x+20,box.y+40);await page.mouse.down();
  await page.mouse.move(box.x+100,box.y+72,{steps:8});await page.mouse.up();
 }
 await page.getByRole("checkbox",{name:/Potrjujem, da sem pregledal/}).check();
 await expect(page.getByRole("button",{name:"Zaključi demo prevzem"})).toBeEnabled();
 await page.getByRole("button",{name:"Zaključi demo prevzem"}).click();
}
test("encrypted outbox persists offline, tenant switching cannot expose other queue",async({page,context})=>{
 const writes=[];
 page.on("request",r=>{if(["POST","PUT","PATCH","DELETE"].includes(r.method()))writes.push(r.url())});
 await page.goto("/field/");
 await signSynthetic(page);
 await page.getByLabel("Lokalno testno geslo").fill("SINTETICNO_TESTNO_2026");
 await page.getByRole("button",{name:"Shrani šifrirano"}).click();
 await expect(page.getByText("Šifrirana kopija obstaja na tej napravi.")).toBeVisible();
 await page.waitForFunction(async()=>{if(!navigator.serviceWorker)return false;await navigator.serviceWorker.ready;return true});
 await page.reload();await page.waitForFunction(()=>Boolean(navigator.serviceWorker.controller));
 await context.setOffline(true);
 const queue=page.getByRole("button",{name:"Uvrsti šifriran demo v vrsto"});
 await expect(queue).toBeDisabled();
 await page.getByLabel("Lokalno testno geslo").fill("wrong-synthetic-phrase-2026");
 await queue.click();
 await expect(page.getByText(/Obnova ni uspela: napačno geslo/)).toBeVisible();
 await expect(page.getByRole("status",{name:"Lokalna sinhronizacijska vrsta"})).toContainText("prazna");
 await page.getByLabel("Lokalno testno geslo").fill("SINTETICNO_TESTNO_2026");
 await queue.click();
 const state=page.getByRole("status",{name:"Lokalna sinhronizacijska vrsta"});
 await expect(state).toContainText("queued");
 const uuid=(await state.textContent()).match(/[a-f0-9]{8}-[a-f0-9-]{27}/i)?.[0];
 expect(uuid).toBeTruthy();
 await page.reload();
 await expect(page.getByRole("status",{name:"Lokalna sinhronizacijska vrsta"})).toContainText(uuid);
 await expect(page.getByRole("button",{name:"Ročno pošlji šifriran demo"})).toBeDisabled();
 await expect(page.getByRole("button",{name:"Ročno obnovi iz testnega API-ja"})).toBeDisabled();
 await page.getByLabel("Podjetje").selectOption("2");
 await expect(page.getByRole("status",{name:"Lokalna sinhronizacijska vrsta"})).toContainText("prazna");
 await page.getByLabel("Podjetje").selectOption("1");
 await expect(page.getByRole("status",{name:"Lokalna sinhronizacijska vrsta"})).toContainText(uuid);
 await page.getByLabel("Lokalno testno geslo").fill("wrong-synthetic-phrase-2026");
 page.once("dialog",d=>d.accept());
 await page.getByRole("button",{name:"Odstrani iz vrste"}).click();
 await expect(page.getByText(/Obnova ni uspela: napačno geslo/)).toBeVisible();
 await expect(state).toContainText(uuid);
 await page.getByLabel("Lokalno testno geslo").fill("SINTETICNO_TESTNO_2026");
 page.once("dialog",d=>d.accept());
 await page.getByRole("button",{name:"Odstrani iz vrste"}).click();
 await expect(page.getByRole("status",{name:"Lokalna sinhronizacijska vrsta"})).toContainText("prazna");
 await expect(page.getByText("Šifrirana kopija obstaja na tej napravi.")).toBeVisible();
 const pass=page.getByLabel("Lokalno testno geslo");
 await pass.fill("SINTETICNO_TESTNO_2026");
 await page.getByRole("button",{name:"Obnovi z geslom"}).click();
 const proofHash=await page.getByText(/SHA-256 dokazila:/).textContent();
 await page.getByRole("button",{name:"Zakleni lokalni pogled"}).click();
 await expect(page.getByText(/SHA-256 dokazila:/)).toHaveCount(0);
 await expect(page.getByRole("button",{name:"Prenesi demo PDF"})).toBeDisabled();
 await signSynthetic(page);
 await pass.fill("wrong-synthetic-phrase-2026");
 await page.getByRole("button",{name:"Shrani šifrirano"}).click();
 await expect(page.getByText(/Obnova ni uspela: napačno geslo/)).toBeVisible();
 page.once("dialog",d=>d.accept());
 await page.getByRole("button",{name:"Izbriši kopijo"}).click();
 await expect(page.getByText(/Obnova ni uspela: napačno geslo/)).toBeVisible();
 await expect(page.getByText("Šifrirana kopija obstaja na tej napravi.")).toBeVisible();
 await pass.fill("SINTETICNO_TESTNO_2026");
 await page.getByRole("button",{name:"Obnovi z geslom"}).click();
 await expect(page.getByText(/SHA-256 dokazila:/)).toHaveText(proofHash);
 expect(writes).toEqual([]);
 await context.setOffline(false);
});
test("public static preview has no enabled network sync, even when queue controls exist",async({page})=>{
 await page.goto("/field/");
 await expect(page.getByRole("button",{name:"Ročno pošlji šifriran demo"})).toBeDisabled();
 await expect(page.getByRole("button",{name:"Preveri testno različico"})).toBeDisabled();
 await expect(page.getByRole("button",{name:"Ročno preveri ujemanje konflikta"})).toBeDisabled();
});


test("offline portable v2 reimport requires correct phrase and preserves event UUID",async({page,context})=>{
 const writes=[];
 page.on("request",r=>{
  if(["POST","PUT","PATCH","DELETE"].includes(r.method()))writes.push(r.url());
 });
 const phrase="synthetic-mobile-portable-not-real-2026";
 await page.goto("/field/");
 await signSynthetic(page);
 await page.getByLabel("Lokalno testno geslo").fill(phrase);
 await page.getByRole("button",{name:"Shrani šifrirano"}).click();
 await expect(page.getByText("Šifrirana kopija obstaja na tej napravi.")).toBeVisible();
 await page.getByLabel("Lokalno testno geslo").fill(phrase);
 await page.getByRole("button",{name:"Uvrsti šifriran demo v vrsto"}).click();
 const state=page.getByRole("status",{name:"Lokalna sinhronizacijska vrsta"});
 await expect(state).toContainText("queued");
 const id=(await state.textContent()).match(/[a-f0-9]{8}-[a-f0-9-]{27}/i)?.[0];
 expect(id).toBeTruthy();
 await page.getByLabel("Lokalno testno geslo").fill(phrase);
 const downloadWait=page.waitForEvent("download");
 await page.getByRole("button",{name:"Izvozi šifrirano vrsto"}).click();
 const download=await downloadWait;
 const saved=await download.path();
 expect(saved).toBeTruthy();
 await page.getByLabel("Lokalno testno geslo").fill(phrase);
 page.once("dialog",d=>d.accept());
 await page.getByRole("button",{name:"Odstrani iz vrste"}).click();
 await expect(state).toContainText("prazna");
 // A wrong phrase must never insert, transmit or replace even synthetic data.
 await page.getByLabel("Lokalno testno geslo").fill("incorrect-synthetic-local-phrase-2026");
 const wrongPicker=page.waitForEvent("filechooser");
 await page.getByRole("button",{name:"Uvozi šifrirano vrsto"}).click();
 await (await wrongPicker).setFiles(saved);
 await expect(page.getByText(/Napačna fraza ali spremenjen podpisani demo dogodek/)).toBeVisible();
 await expect(state).toContainText("prazna");
 await page.getByLabel("Lokalno testno geslo").fill(phrase);
 const rightPicker=page.waitForEvent("filechooser");
 await page.getByRole("button",{name:"Uvozi šifrirano vrsto"}).click();
 await (await rightPicker).setFiles(saved);
 await expect(state).toContainText(id);
 await expect(page.getByText(/Uvoz v2: HMAC in AES-GCM dokazilo sta preverjena/)).toBeVisible();
 await expect(page.getByRole("button",{name:"Ročno pošlji šifriran demo"})).toBeDisabled();
 await expect(page.getByLabel("Lokalno testno geslo")).toHaveValue("");
 expect(writes).toEqual([]);
});

test('SP02 offline paid work with signed delivery, image, duplicate rejection and tenant isolation',async({page,context})=>{
  const writes=[];
  page.on('request',r=>{if(r.method()!=='GET')writes.push(r.method());});
  await page.goto('/field/');
  await page.waitForFunction(async()=>{await navigator.serviceWorker.ready;return true;});
  await page.reload();
  await page.waitForFunction(()=>Boolean(navigator.serviceWorker.controller));
  await context.setOffline(true);
  await signSynthetic(page);
  const panel=page.getByRole('region',{name:'Terenski nalog'});
  const notice=panel.getByRole('status',{name:'Stanje naloga'});
  const key=require('node:crypto').randomUUID();
  const identify=async()=>{
    await panel.getByLabel('Oznaka naloga').fill('SYN-100');
    await panel.getByLabel(/Geslo naloga/).fill(key);
  };
  await identify();
  const png=await page.evaluate(()=>document.createElement('canvas').toDataURL().split(',')[1]);
  await panel.getByLabel('Slika testne listine').setInputFiles({name:'demo.png',mimeType:'image/png',buffer:Buffer.from(png,'base64')});
  await expect(panel.getByAltText('Zajeta testna listina')).toBeVisible();
  await panel.getByLabel('Črtna koda').fill('TEST-123');
  await panel.getByRole('button',{name:'Šifriraj nalog'}).click();
  await expect(notice).toContainText('šifriran na napravi');
  await expect(panel).toContainText('Dokazilo na nalogu');
  await identify();
  await panel.getByRole('button',{name:'Šifriraj nalog'}).click();
  await expect(notice).toContainText('ni mogoče prepisati');
  await page.reload();
  await identify();
  await panel.getByRole('button',{name:'Odpri lokalni nalog'}).click();
  await expect(notice).toContainText('obnovljen');
  await expect(panel.getByLabel('Črtna koda')).toHaveValue('TEST-123');
  await expect(panel).toContainText('Dokazilo na nalogu');
  await expect(panel).toContainText('50,00');
  await expect(panel.getByAltText('Zajeta testna listina')).toBeVisible();
  await page.getByLabel('Podjetje',{exact:true}).selectOption('2');
  await expect(panel).toHaveCount(1);
  await expect(panel.getByLabel('Oznaka naloga')).toHaveValue('');
  await expect(panel.getByAltText('Zajeta testna listina')).toHaveCount(0);
  await expect(panel).not.toContainText('Dokazilo na nalogu');
  await identify();
  await panel.getByRole('button',{name:'Odpri lokalni nalog'}).click();
  await expect(notice).toContainText('Preverite oznako');
  await expect(panel.getByLabel('Črtna koda')).toHaveValue('');
  expect(writes).toEqual([]);
});
