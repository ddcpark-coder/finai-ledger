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

test("adjustment workflow allows only explicit preparation or required approval with stable source",async()=>{
 const e={companyId:1,kind:"credit",documentRef:"SYN-ADJ-PLAN-2",planSnapshot:snapshot,snapshot,
  syntheticOnly:true,bankConfirmed:false,taxFiled:false,stockMovementAllowed:false,paymentAllowed:false,postingAllowed:false,invoiceCreated:false,
  amountCents:33554,status:"awaiting_journal",journalId:null,journalFingerprint:null,
  expectedLines:[{accountType:"synthetic_revenue",debitCents:27503,creditCents:0},{accountType:"synthetic_vat_output",debitCents:6051,creditCents:0},{accountType:"synthetic_receivable",debitCents:0,creditCents:33554}]};
 const before={companyId:1,eventId:2,kind:"credit",documentType:"credit_note",policy:{version:1},requiresApproval:true,approved:false,
  evidence:e,preparedSnapshot:null,syntheticOnly:true,paymentAllowed:false,postingAllowed:false,snapshot};
 const prepared={...before,preparedSnapshot:snapshot,evidence:{...e,status:"draft_prepared",journalId:7,journalFingerprint:snapshot}};
 let data=before;const calls=[];
 const api=createArchiveQaClient({origin,base,cookie:()=>"XSRF-TOKEN=x",fetcher:async(url,options)=>{calls.push({url,options});return response(data)}});
 const preview=await api.workflow(1,2);
 await assert.rejects(api.confirmWorkflow(1,2,"post",preview));
 await assert.rejects(api.confirmWorkflow(1,2,"approve",preview));
 assert.equal(calls.length,1);
 data=prepared;
 const p=await api.confirmWorkflow(1,2,"prepare",preview);
 assert.deepEqual(JSON.parse(calls[2].options.body),{action:"prepare",snapshot,confirmed:true});
 assert.equal(calls[2].options.headers.Accept,"application/json");
 data={...prepared,approved:true};
 await api.confirmWorkflow(1,2,"approve",p);
 for(const invalid of [{companyId:9},{eventId:3},{postingAllowed:true},{evidence:{...e,amountCents:1}},{evidence:{...e,paymentAllowed:true}}]){
  data={...before,...invalid};await assert.rejects(api.workflow(1,2));
 }
});

test("correction allocation has fixed original invoice, amount and remaining receivable",async()=>{
 const target={companyId:1,itemId:5,eventId:2,invoiceId:9,adjustmentJournalId:10,adjustmentEntryId:11,adjustmentKind:"credit",
  itemSnapshot:snapshot,invoiceSourceFingerprint:snapshot,originalJournalFingerprint:snapshot,adjustmentFingerprint:snapshot,
  amountCents:33554,syntheticOnly:true,bankConfirmed:false,paymentAllowed:false,postingAllowed:false};
 const preview={target,priorSnapshots:[],remainingBeforeCents:67111,remainingAfterCents:33557,snapshot,applied:false};
 let data=preview;const calls=[];
 const api=createArchiveQaClient({origin,base,cookie:()=>"XSRF-TOKEN=x",fetcher:async(url,options)=>{calls.push({url,options});return response(data)}});
 const p=await api.correction(1,2,5);
 await assert.rejects(api.confirmCorrection(1,2,6,p));
 assert.equal(calls.length,1);
 data={...preview,applied:true};
 assert.equal((await api.confirmCorrection(1,2,5,p)).applied,true);
 assert.deepEqual(JSON.parse(calls[2].options.body),{snapshot,confirmed:true});
 for(const invalid of [{remainingAfterCents:1},{target:{...target,invoiceId:0}},{target:{...target,bankConfirmed:true}},{target:{...target,itemId:6}}]){
  data={...preview,...invalid};await assert.rejects(api.correction(1,2,5));
 }
});

test("advance evidence checks fixed bank identity and exact synthetic tax projection",async()=>{
 const taxProjection={ratePermille:220,sourceGrossCents:67111,sourceNetCents:55009,sourceTaxCents:12102,
  previousGrossCents:0,cumulativeGrossCents:30000,grossCents:30000,netCents:24590,taxCents:5410,
  method:"synthetic_source_proportional_cumulative",syntheticOnly:true,taxFiled:false,taxPosted:false};
 const target={companyId:1,eventId:2,proformaId:3,partnerId:4,transactionId:5,transactionReference:"SYN-BTX-6301",
  transactionSnapshot:snapshot,bankAccountId:6,journalId:7,adjustmentFingerprint:snapshot,taxProjection,
  syntheticOnly:true,bankConfirmed:false,taxFiled:false,paymentAllowed:false,invoiceCreated:false};
 const before={target,snapshot,linked:false,replayed:false};
 let data=before;const calls=[];
 const api=createArchiveQaClient({origin,base,cookie:()=>"XSRF-TOKEN=x",fetcher:async(url,options)=>{calls.push({url,options});return response(data)}});
 const p=await api.advance(1,2,6,"SYN-BTX-6301");
 await assert.rejects(api.confirmAdvance(1,2,7,"SYN-BTX-6301",p));
 assert.equal(calls.length,1);
 data={...before,linked:true};await api.confirmAdvance(1,2,6,"SYN-BTX-6301",p);
 assert.deepEqual(JSON.parse(calls[2].options.body),{snapshot,confirmed:true});
 for(const change of [{bankConfirmed:true},{transactionReference:"SYN-BTX-6302"},{taxProjection:{...taxProjection,taxCents:5409}},{taxProjection:{...taxProjection,taxPosted:true}}]){
  data={...before,target:{...target,...change}};await assert.rejects(api.advance(1,2,6,"SYN-BTX-6301"));
 }
});

test("stock return must restore exact original value and require approval",async()=>{
 const source={eventId:2,invoiceId:3,deliveryId:4,issueSnapshot:snapshot,adjustmentFingerprint:snapshot,deliveryFingerprint:snapshot,
  quantities:[2],original:[{lineNo:1,mapping:{product:5,warehouse:6,location:7},issuedUnits:30000,issuedValue:3690000}]};
 const before={companyId:1,input:{reference:"SYN-VAL-RET-4-2",source},status:"preview",requiresApproval:true,
  previousQuantities:[0],cumulativeQuantities:[2],priorSnapshots:[],syntheticOnly:true,stockChanged:false,posted:false,
  qaLedgerChanged:false,replayed:false,snapshot,lines:[{lineNo:1,product:5,quantity:2,
   before:{warehouseId:6,locationId:7,quantity:0,value:0,version:2},after:{quantity:20000,value:2460000},movementValue:2460000}]};
 let data=before;const calls=[];
 const api=createArchiveQaClient({origin,base,cookie:()=>"XSRF-TOKEN=x",fetcher:async(url,options)=>{calls.push({url,options});return response(data)}});
 const preview=await api.stockReturn(1,2);
 await assert.rejects(api.confirmStockReturn(1,2,"apply",preview));
 assert.equal(calls.length,1);
 data={...before,status:"approved"};
 const approved=await api.confirmStockReturn(1,2,"approve",preview);
 assert.deepEqual(JSON.parse(calls[2].options.body),{action:"approve",snapshot,confirmed:true});
 data={...approved,status:"applied",qaLedgerChanged:true};
 assert.equal((await api.confirmStockReturn(1,2,"apply",approved)).status,"applied");
 for(const invalid of [{stockChanged:true},{companyId:8},{cumulativeQuantities:[4]},
  {lines:[{...before.lines[0],movementValue:2460001,after:{quantity:20000,value:2460001}}]},
  {lines:[{...before.lines[0],product:9}]}]){
  data={...before,...invalid};await assert.rejects(api.stockReturn(1,2));
 }
});

test("correction compensation restores receivable and exact stock value in one proof",async()=>{
 const target={companyId:1,itemId:3,eventId:2,invoiceId:9,adjustmentJournalId:10,adjustmentEntryId:11,adjustmentKind:"return",
  itemSnapshot:snapshot,invoiceSourceFingerprint:snapshot,originalJournalFingerprint:snapshot,adjustmentFingerprint:snapshot,
  amountCents:33557,syntheticOnly:true,bankConfirmed:false,paymentAllowed:false,postingAllowed:false};
 const stock={companyId:1,eventId:2,deliveryId:4,returnSnapshot:snapshot,snapshot,syntheticOnly:true,stockChanged:false,
  lines:[{product:5,quantity:2,movementValue:2460000,before:{warehouseId:6,locationId:7,quantity:20000,value:2460000,version:3},after:{quantity:0,value:0}}]};
 const p={target,applicationSnapshot:snapshot,date:"2026-11-18",yearId:1,periodId:2,stock,priorSnapshots:[snapshot],
  remainingBeforeCents:33554,remainingAfterCents:67111,syntheticOnly:true,paymentAllowed:false,taxFiled:false,
  lines:[{lineNo:1,accountId:7,debitCents:0,creditCents:33557},{lineNo:2,accountId:8,debitCents:33557,creditCents:0}],
  snapshot,journalId:null,applied:false};
 let data=p;const calls=[];
 const api=createArchiveQaClient({origin,base,cookie:()=>"XSRF-TOKEN=x",fetcher:async(url,options)=>{calls.push({url,options});return response(data)}});
 const preview=await api.correctionCompensation(1,2,3,"2026-11-18");
 await assert.rejects(api.confirmCorrectionCompensation(1,2,4,"2026-11-18",preview));
 assert.equal(calls.length,1);
 data={...p,journalId:12,applied:true};
 assert.equal((await api.confirmCorrectionCompensation(1,2,3,"2026-11-18",preview)).journalId,12);
 assert.deepEqual(JSON.parse(calls[2].options.body),{snapshot,confirmed:true});
 for(const bad of [{remainingAfterCents:67110},{stock:null},{taxFiled:true},{stock:{...stock,lines:[{...stock.lines[0],movementValue:2460001}]}}]){
  data={...p,...bad};await assert.rejects(api.correctionCompensation(1,2,3,"2026-11-18"));
 }
});
