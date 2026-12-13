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

test("commercial tax evidence is read only, scoped, signed and separated from advance projection",async()=>{
 const row={eventId:11,sourceInvoiceId:12,journalId:13,sourceFingerprint:snapshot,snapshot,kind:"credit",date:"2026-11-15",netCents:-10000,taxCents:-2200,grossCents:-12200};
 const p={companyId:1,itemId:3,advanceEventId:2,advanceJournalId:7,start:"2026-11-01",end:"2026-11-30",snapshot,advanceReceiptSnapshot:snapshot,
  correctionMovements:[row],correctionTotals:{netCents:-10000,taxCents:-2200,grossCents:-12200},
  advanceProjection:{ratePermille:220,sourceGrossCents:67111,sourceNetCents:55009,sourceTaxCents:12102,previousGrossCents:0,cumulativeGrossCents:30000,grossCents:30000,netCents:24590,taxCents:5410,method:"synthetic_source_proportional_cumulative",syntheticOnly:true,taxPosted:false,taxFiled:false},
  explicitScopeOnly:true,syntheticOnly:true,completeReturn:false,submissionAllowed:false,postingAllowed:false};
 let data=p;const calls=[];
 const api=createArchiveQaClient({origin,base,fetcher:async(url,options)=>{calls.push({url,options});return {ok:true,json:async()=>({data})};}});
 const args=[1,2,3,4,"SYN-BTX-1","2026-11"];
 assert.deepEqual(await api.commercialTax(...args),p);
 assert.equal(calls[0].url,base+"/companies/1/demo/archive-evidence/adjustment_document/2/advance/4/SYN-BTX-1/tax-evidence/3/2026-11");
 assert.equal(calls[0].options.method,"GET");assert.equal(calls[0].options.cache,"no-store");assert.equal(calls[0].options.body,undefined);
 await assert.rejects(api.commercialTax(1,2,3,4,"SYN-BTX-1","2026-13"));assert.equal(calls.length,1);
 for(const bad of [{companyId:2},{itemId:4},{submissionAllowed:true},{correctionTotals:{...p.correctionTotals,taxCents:5410}},
  {correctionMovements:[row,row]},{correctionMovements:[{...row,date:"2026-12-01"}]},
  {advanceProjection:{...p.advanceProjection,taxPosted:true}}]){
  data={...p,...bad};await assert.rejects(api.commercialTax(...args));
 }
 data={...p,correctionMovements:[row,{...row,kind:"compensation",date:"2026-11-17",journalId:14,netCents:10000,taxCents:2200,grossCents:12200}],correctionTotals:{netCents:0,taxCents:0,grossCents:0}};
 assert.equal((await api.commercialTax(...args)).correctionTotals.taxCents,0);
});

test("financial stock return evidence validates separate units, inverse and tenant; GET only",async()=>{
 const row={lineNo:1,productId:4,warehouseId:5,locationId:6,returnedPieces:2,compensatedPieces:0,originalCostValue:2460000,netRestoredCostValue:2460000};
 const x={companyId:1,eventId:2,itemId:3,invoiceId:8,deliveryId:9,correctionJournalId:10,date:"2026-11-16",correctionSnapshot:snapshot,issueSnapshot:snapshot,returnSnapshot:snapshot,stockCompensationSnapshot:null,snapshot,
  compensation:null,grossCorrectionCents:-33557,netReceivableReductionCents:33557,stockLines:[row],stockValueScale:100000000,restoredOriginalCostValue:2460000,netRestoredCostValue:2460000,
  costProjection:{valueScale:100000000,originalCostValue:2460000,receiptCents:2,receiptRoundingResidualValue:460000,
   receiptLines:[{role:"inventory_stock",debitCents:2,creditCents:0},{role:"cost_of_goods_sold",debitCents:0,creditCents:2}],compensationLines:[],
   netStockIncreaseCents:2,netRoundingResidualValue:460000,compensated:false,explicitSingleReturnOnly:true,originalCostPostingVerified:false,accountMappingVerified:false,syntheticOnly:true,postingAllowed:false},
  syntheticOnly:true,explicitScopeOnly:true,costOfSalesPosted:false,postingAllowed:false,stockChanged:false};
 let data=x;const calls=[];const api=createArchiveQaClient({origin,base,fetcher:async(url,options)=>{calls.push({url,options});return {ok:true,json:async()=>({data})};}});
 assert.deepEqual(await api.commercialReturn(1,2,3),x);
 assert.equal(calls[0].url,base+"/companies/1/demo/archive-evidence/adjustment_document/2/receivable/3/return-evidence");
 assert.equal(calls[0].options.method,"GET");assert.equal(calls[0].options.body,undefined);
 await assert.rejects(api.commercialReturn(1,2,-1));assert.equal(calls.length,1);
 for(const bad of [{companyId:2},{itemId:4},{stockValueScale:100},{costOfSalesPosted:true},{netRestoredCostValue:0},{stockLines:[row,row]},{stockLines:[{...row,compensatedPieces:2}]},{grossCorrectionCents:33557},{costProjection:{...x.costProjection,receiptCents:3}},{costProjection:{...x.costProjection,postingAllowed:true}},{costProjection:{...x.costProjection,receiptLines:[]}}]){
  data={...x,...bad};await assert.rejects(api.commercialReturn(1,2,3));
 }
 data={...x,compensation:{journalId:11,date:"2026-11-18",snapshot},stockCompensationSnapshot:snapshot,netReceivableReductionCents:0,netRestoredCostValue:0,stockLines:[{...row,compensatedPieces:2,netRestoredCostValue:0}],costProjection:{...x.costProjection,compensated:true,netStockIncreaseCents:0,netRoundingResidualValue:0,compensationLines:x.costProjection.receiptLines.map(l=>({role:l.role,debitCents:l.creditCents,creditCents:l.debitCents}))}};
 assert.equal((await api.commercialReturn(1,2,3)).netRestoredCostValue,0);
});

test("production ledger evidence is tenant bound, balanced and read-only",async()=>{
 const rows=[
  ["material_stock",0,11600],["work_in_progress",15100,15100],["finished_goods",15100,0],["labor_absorption",0,2500],["overhead_absorption",0,1000]
 ].map(([role,originalDebitCents,originalCreditCents])=>({role,originalDebitCents,originalCreditCents,compensationDebitCents:0,compensationCreditCents:0,netCents:originalDebitCents-originalCreditCents}));
 const p={companyId:1,reference:"SYN-VAL-WO-301",fiscalYearId:2,status:"posted",originalPlanSnapshot:snapshot,
  events:[{sourceEventId:snapshot,proposalId:"b".repeat(64),journalId:7}],compensation:null,rows,
  originalDebitCents:30200,originalCreditCents:30200,compensationDebitCents:0,compensationCreditCents:0,wipCents:0,
  syntheticOnly:true,readOnly:true,postingAllowed:false,stockChanged:false,actualBusinessDatesVerified:false,snapshot};
 let data=p;const calls=[];const api=createArchiveQaClient({origin,base,fetcher:async(url,options)=>{calls.push({url,options});return {ok:true,json:async()=>({data})};}});
 assert.deepEqual(await api.productionLedger(1,p.reference),p);
 assert.equal(calls[0].url,base+"/companies/1/demo/production-ledger/"+p.reference);
 assert.equal(calls[0].options.method,"GET");assert.equal(calls[0].options.body,undefined);
 await assert.rejects(api.productionLedger(1,"../invalid"));assert.equal(calls.length,1);
 for(const bad of [{companyId:2},{reference:"SYN-VAL-WO-302"},{postingAllowed:true},{originalDebitCents:1},
  {rows:[rows[0],...rows.slice(0,4)]},{events:[p.events[0],p.events[0]]},{status:"compensated"},{wipCents:1}]){
  data={...p,...bad};await assert.rejects(api.productionLedger(1,p.reference));
 }
 data={...p,status:"compensated",compensation:{journalId:8,originalJournalId:7,sourceEventId:snapshot,proposalId:snapshot,planSnapshot:snapshot},
  rows:rows.map(r=>({...r,compensationDebitCents:r.originalCreditCents,compensationCreditCents:r.originalDebitCents,netCents:0})),
  compensationDebitCents:30200,compensationCreditCents:30200};
 assert.equal((await api.productionLedger(1,p.reference)).compensation.journalId,8);
 data={...data,compensation:{...data.compensation,originalJournalId:9}};await assert.rejects(api.productionLedger(1,p.reference));
});
