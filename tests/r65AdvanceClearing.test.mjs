import test from "node:test";
import assert from "node:assert/strict";
import {createArchiveQaClient} from "../app/documents/archiveQaClient.mjs";
const origin="http://localhost:3000",base=origin+"/api",snapshot="a".repeat(64);
const target={companyId:1,eventId:2,itemId:3,invoiceId:4,proformaId:5,quoteId:6,advanceJournalId:7,yearId:8,periodId:9,
 itemSnapshot:snapshot,invoiceFingerprint:snapshot,invoiceJournalFingerprint:snapshot,proformaFingerprint:snapshot,receiptSnapshot:snapshot,
 syntheticOnly:true,bankConfirmed:false,taxFiled:false,paymentAllowed:false,amountCents:30000,originalGrossCents:67111,
 lines:[{accountId:10,debitCents:30000,creditCents:0,counterparty:"SYN-PART-1"},{accountId:11,debitCents:0,creditCents:30000,counterparty:"SYN-PART-1"}]};
const before={target,snapshot,priorSnapshots:[],remainingBeforeCents:67111,remainingAfterCents:37111,currentRemainingCents:67111,status:"preview",journalId:null};
test("advance clearing requires fixed source, exact cents and explicit draft confirmation",async()=>{
 const calls=[];let data=before;
 const api=createArchiveQaClient({origin,base,cookie:()=>"XSRF-TOKEN=x",fetcher:async(url,options)=>{
  calls.push({url,options});return {ok:true,json:async()=>({data})};
 }});
 const preview=await api.advanceClearing(1,2,3);
 await assert.rejects(api.prepareAdvanceClearing(1,2,4,preview));
 assert.equal(calls.length,1);
 data={...before,status:"draft_prepared",journalId:12};
 await api.prepareAdvanceClearing(1,2,3,preview);
 assert.deepEqual(JSON.parse(calls[2].options.body),{snapshot,confirmed:true});
 assert.equal(calls[2].options.redirect,"error");
 data={...before,status:"applied",journalId:12,currentRemainingCents:37111};
 const applied=await api.advanceClearing(1,2,3);
 assert.equal(applied.currentRemainingCents,37111);
 await assert.rejects(api.prepareAdvanceClearing(1,2,3,applied));
 for(const invalid of [{remainingAfterCents:37112},{currentRemainingCents:1},{target:{...target,itemId:4}},
  {target:{...target,taxFiled:true}},{target:{...target,lines:[{...target.lines[0],debitCents:29999},target.lines[1]]}}]){
  data={...before,...invalid};await assert.rejects(api.advanceClearing(1,2,3));
 }
});

test("managed reversal validates dated immutable source and restored receivable",async()=>{
 const p={companyId:1,eventId:2,itemId:3,journalId:12,preparedSnapshot:snapshot,date:"2026-11-14",
  amountCents:30000,remainingBeforeCents:0,remainingAfterCents:30000,priorSnapshots:[snapshot],
  syntheticOnly:true,paymentAllowed:false,taxFiled:false,snapshot,reversalJournalId:null,applied:false};
 let data=p;const calls=[];
 const api=createArchiveQaClient({origin,base,cookie:()=>"XSRF-TOKEN=x",fetcher:async(url,options)=>{
  calls.push({url,options});return {ok:true,json:async()=>({data})};
 }});
 const preview=await api.clearingReversal(1,2,3,"2026-11-14");
 await assert.rejects(api.confirmClearingReversal(1,2,3,"2026-11-15",preview));
 assert.equal(calls.length,1);
 data={...p,applied:true,reversalJournalId:13};
 assert.equal((await api.confirmClearingReversal(1,2,3,"2026-11-14",preview)).reversalJournalId,13);
 assert.deepEqual(JSON.parse(calls[2].options.body),{snapshot,confirmed:true});
 for(const bad of [{remainingAfterCents:29999},{itemId:4},{paymentAllowed:true},{taxFiled:true},{reversalJournalId:13}]){
  data={...p,...bad};await assert.rejects(api.clearingReversal(1,2,3,"2026-11-14"));
 }
 data={...before,status:"reversed",journalId:12,currentRemainingCents:67111};
 assert.equal((await api.advanceClearing(1,2,3)).status,"reversed");
 await assert.rejects(api.prepareAdvanceClearing(1,2,3,data));
});

import {readFileSync} from "node:fs";
import {reviewAdvanceCase} from "../app/documents/offlineAdvanceReview.mjs";
const fixture=JSON.parse(readFileSync(new URL("./fixtures/r66-advance-clearing.json",import.meta.url),"utf8"));
test("shared offline clearing and reversal fixture is exact and rejects invalid lifecycle",()=>{
 assert.equal(reviewAdvanceCase(fixture,0).remainingCents,67111);
 fixture.steps.forEach((s,i)=>{
  const result=reviewAdvanceCase(fixture,i+1);
  assert.equal(result.remainingCents,s.expectedRemainingCents);assert.equal(result.postingAllowed,false);
 });
 const duplicate=structuredClone(fixture);duplicate.steps.push({kind:"reverse",amountCents:30000,expectedRemainingCents:59999});
 assert.throws(()=>reviewAdvanceCase(duplicate,5));
 const excess=structuredClone(fixture);excess.steps[1].amountCents=37112;
 assert.throws(()=>reviewAdvanceCase(excess,2));
});
