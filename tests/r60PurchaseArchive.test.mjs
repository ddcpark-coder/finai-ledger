import test from "node:test";
import assert from "node:assert/strict";
import {readFileSync} from "node:fs";
import {webcrypto,createHash} from "node:crypto";
import {reviewPurchaseCase} from "../app/procurement/offlinePurchaseReview.mjs";
import {createArchiveQaClient} from "../app/documents/archiveQaClient.mjs";
const fixture=JSON.parse(readFileSync(new URL("./fixtures/r60-purchase-case.json",import.meta.url),"utf8"));
test("shared offline purchase stages use exact quantities, cents and settlement",()=>{
 for(const stage of fixture.stages){
  const r=reviewPurchaseCase(fixture,stage.id);
  assert.equal(r.status,stage.expectedStatus);assert.equal(r.grossCents,fixture.expectedGrossCents);
  assert.equal(r.remainingCents,stage.expectedRemainingCents);assert.equal(r.postingAllowed,false);
  assert.equal(r.paymentAllowed,false);
 }
 const bad=structuredClone(fixture);bad.stages[0].received[0]=11;
 assert.throws(()=>reviewPurchaseCase(bad,"partial_receipt"));
 const unsafe=structuredClone(fixture);unsafe.stages[1].confirmed=true;
 assert.throws(()=>reviewPurchaseCase(unsafe,"same_total_variance"));
});
const origin="http://localhost:3000",base=origin+"/api",bytes=new TextEncoder().encode("%PDF-1.4\nSYN QA\n");
const snapshot="a".repeat(64),sha256=createHash("sha256").update(bytes).digest("hex");
const proof={companyId:1,kind:"purchase_order",documentId:2,syntheticOnly:true,sent:false,
 name:"synthetic-archive-purchase_order-2.pdf",sizeBytes:bytes.length,sha256,snapshot,sourceFingerprint:snapshot,archiveId:null};
const response=data=>({ok:true,json:async()=>({data})});
test("DMS explicit confirmation, verified PDF and no cache",async()=>{
 const calls=[];let d=proof,download=bytes;
 const api=createArchiveQaClient({origin,base,cryptoProvider:webcrypto,cookie:()=>"XSRF-TOKEN=abc%3D",fetcher:async(url,options)=>{
  calls.push({url,options});return url.endsWith("/pdf")?{ok:true,headers:new Headers({"Content-Type":"application/pdf"}),arrayBuffer:async()=>download.buffer}:response(d);
 }});
 const preview=await api.preview(1,"purchase_order",2);
 await assert.rejects(api.confirm(2,"purchase_order",2,preview));
 d={...proof,archiveId:4};const archived=await api.confirm(1,"purchase_order",2,preview);
 assert.deepEqual(JSON.parse(calls[2].options.body),{snapshot,confirmed:true});
 assert.equal(calls[2].options.headers["X-XSRF-TOKEN"],"abc=");
 assert.equal(calls[2].options.redirect,"error");
 assert.deepEqual(await api.pdf(1,"purchase_order",2,archived),bytes);
 assert.equal(calls.at(-1).options.cache,"no-store");
 download=bytes.slice();download[8]^=1;
 await assert.rejects(api.pdf(1,"purchase_order",2,archived));
 d={...proof,companyId:2};await assert.rejects(api.preview(1,"purchase_order",2));
 assert.throws(()=>createArchiveQaClient({origin:"https://app.e-integrator.si",base:"https://app.e-integrator.si/api"}));
});
test("DMS ambiguous mutation never retries",async()=>{
 let calls=0;
 const api=createArchiveQaClient({origin,base,cookie:()=>"XSRF-TOKEN=x",fetcher:async()=>++calls===1?response(null):({ok:false,status:409})});
 await assert.rejects(api.confirm(1,"purchase_order",2,proof));assert.equal(calls,2);
});
