import test from "node:test";
import assert from "node:assert/strict";
import {createPurchaseQaClient} from "../app/procurement/purchaseQaClient.mjs";
const origin="http://localhost:3000",base=origin+"/api",snapshot="a".repeat(64),asOf="2026-11-30";
const match={companyId:1,orderId:2,invoiceId:3,partnerId:4,status:"matched",matchId:null,syntheticOnly:true,
 postingAllowed:false,paymentAllowed:false,stockChanged:false,snapshot,receiptSnapshot:snapshot,invoiceFingerprint:snapshot,
 netCents:16500,taxCents:3130,grossCents:19630,netVarianceCents:0,grossVarianceCents:0,
 lines:[{lineNo:1,orderedQuantity:10,receivedQuantity:10,invoicedQuantity:10,orderedNetCents:12500,invoiceNetCents:12500,invoiceTaxCents:2750,variance:false},
 {lineNo:2,orderedQuantity:5,receivedQuantity:5,invoicedQuantity:5,orderedNetCents:4000,invoiceNetCents:4000,invoiceTaxCents:380,variance:false}]};
const payable={plan:{companyId:1,orderId:2,invoiceId:3,partnerId:4,matchId:5,matchSnapshot:snapshot,grossCents:19630,
 lines:[{accountId:1,debitCents:16500,creditCents:0},{accountId:2,debitCents:3130,creditCents:0},{accountId:3,debitCents:0,creditCents:19630}]},
 planSnapshot:snapshot,snapshot,asOf,status:"awaiting_journal",journalId:null,journalSnapshot:null,openItemId:null,
 grossCents:19630,allocatedCents:0,remainingCents:19630,allocationSnapshots:[],syntheticOnly:true,currentStateOnly:true,
 bankConfirmed:false,postingAllowed:false,paymentAllowed:false};
const response=data=>({ok:true,json:async()=>({data})});
test("match explicit confirmation uses exact snapshot and CSRF; rejects mismatched identity or variance",async()=>{
 const calls=[];let data=match;
 const client=createPurchaseQaClient({origin,base,cookie:()=>"XSRF-TOKEN=abc%3D",fetcher:async(url,options)=>{calls.push({url,options});return response(data)}});
 const preview=await client.match(1,2,3);
 data={...match,matchId:5};await client.confirmMatch(1,2,3,preview);
 assert.equal(calls.length,3);assert.equal(calls[1].url,origin+"/sanctum/csrf-cookie");
 assert.deepEqual(JSON.parse(calls[2].options.body),{snapshot,confirmed:true});
 assert.equal(calls[2].options.headers["X-XSRF-TOKEN"],"abc=");assert.equal(calls[2].options.redirect,"error");
 await assert.rejects(client.confirmMatch(1,2,4,preview));
 await assert.rejects(client.confirmMatch(1,2,3,{...preview,status:"variance"}));
 assert.equal(calls.length,3);
 for(const invalid of [{companyId:2},{invoiceId:5},{grossCents:19631},{postingAllowed:true},{status:"awaiting_receipts"}]){
  data={...match,...invalid};await assert.rejects(client.match(1,2,3));
 }
});
test("payable actions are restricted and returned accounting state is exact",async()=>{
 let data=payable;const calls=[];const client=createPurchaseQaClient({origin,base,cookie:()=>"XSRF-TOKEN=x",fetcher:async(url,options)=>{calls.push({url,options});return response(data)}});
 const p=await client.payable(1,2,3,asOf);
 await assert.rejects(client.confirmPayable(1,2,3,asOf,"post",p));
 await assert.rejects(client.confirmPayable(1,2,3,asOf,"register",p));
 assert.equal(calls.length,1);
 data={...payable,status:"draft_prepared",journalId:6,journalSnapshot:snapshot};
 await client.confirmPayable(1,2,3,asOf,"prepare",p);
 assert.deepEqual(JSON.parse(calls[2].options.body),{asOf,action:"prepare",snapshot,confirmed:true});
 const ready={...data,status:"awaiting_open_item"};data={...ready,status:"open",openItemId:7};
 await client.confirmPayable(1,2,3,asOf,"register",ready);
 for(const invalid of [{remainingCents:1},{paymentAllowed:true},{bankConfirmed:true},{journalId:null},{status:"settled"}]){
  data={...payable,...invalid};if(invalid.journalId===null)data.status="open";
  await assert.rejects(client.payable(1,2,3,asOf));
 }
 await assert.rejects(client.payable(1,2,3,"2026-02-30"));
 assert.throws(()=>createPurchaseQaClient({origin:"https://app.e-integrator.si",base:"https://app.e-integrator.si/api"}));
});
test("ambiguous mutation never retries",async()=>{
 let count=0;const client=createPurchaseQaClient({origin,base,cookie:()=>"XSRF-TOKEN=x",fetcher:async()=>++count===1?response(null):({ok:false,status:409})});
 await assert.rejects(client.confirmMatch(1,2,3,match));assert.equal(count,2);
});
