const assert=require("node:assert/strict");
const http=require("node:http");
const fs=require("node:fs");
const path=require("node:path");
const {chromium}=require("playwright-core");
const root=path.resolve(__dirname,"../..");
const allowed=new Set(["/app/lib/sp08TransactionalSync.mjs","/app/lib/sp08OfflineSyncContract.mjs","/app/lib/sha256Sync.mjs","/app/documents/mobileProofVault.mjs","/app/documents/demoDeliveryProof.mjs"]);
async function main(){
 const server=http.createServer((req,res)=>{
   if(req.url==="/"){res.writeHead(200,{"Content-Type":"text/html"});res.end("<!doctype html><title>Synthetic sync QA</title>");}
   else if(allowed.has(req.url)){res.writeHead(200,{"Content-Type":"text/javascript"});res.end(fs.readFileSync(path.join(root,req.url)));}
   else{res.writeHead(404);res.end();}
 });
 await new Promise(resolve=>server.listen(0,"127.0.0.1",resolve));
 let browser;
 try{
  browser=await chromium.launch({executablePath:process.env.CHROMIUM_PATH||"/usr/bin/chromium",headless:true});
  const context=await browser.newContext(), a=await context.newPage(),b=await context.newPage();
  const url="http://127.0.0.1:"+server.address().port;
  const setup=async p=>{
   await p.goto(url);
   await p.evaluate(async()=>{
    const {openTransactionalSyncQueue}=await import("/app/lib/sp08TransactionalSync.mjs");
    const {createSyncEnvelope}=await import("/app/lib/sp08OfflineSyncContract.mjs");
    window.q=await openTransactionalSyncQueue({tenant:"1",passphrase:"synthetic-browser-2026"});
    window.makeEnvelope=eventId=>createSyncEnvelope({tenantId:"1",eventId,platform:"mobile_pwa",entityType:"delivery_note",entityId:"fixture",revision:1,idempotencyKey:"shared-idem",payload:{qtyMilli:1000}});
   });
  };
  await setup(a);await setup(b);
  const results=await Promise.all([a.evaluate(()=>q.enqueue(makeEnvelope("A"))),b.evaluate(()=>q.enqueue(makeEnvelope("B")))]);
  assert.equal(results.filter(x=>x.ok).length,1);
  assert.equal((await a.evaluate(()=>q.list())).length,1);
  await a.reload();await setup(a);
  const saved=await a.evaluate(()=>q.list());
  assert.equal(saved.length,1);
  assert.equal(saved[0].envelope.payload.qtyMilli,1000);
  assert.equal((await b.evaluate(()=>q.enqueue(makeEnvelope("C")))).reason,"DUPLICATE_EVENT_REJECTED");
  const raw=await a.evaluate(async()=>{
   const {createIndexedDbSyncStorage}=await import("/app/lib/sp08TransactionalSync.mjs");
   return createIndexedDbSyncStorage().read("1");
  });
  assert.doesNotMatch(raw,/qtyMilli|shared-idem/);
  console.log("FINAI_INDEXEDDB_TWO_TAB_ENCRYPTION_REOPEN=PASS");
 }finally{if(browser)await browser.close();await new Promise(resolve=>server.close(resolve));}
}
main().catch(e=>{console.error(e);process.exitCode=1;});
