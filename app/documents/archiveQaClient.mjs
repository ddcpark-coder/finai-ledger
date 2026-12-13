import {syntheticCrmAvailable} from "../next11/syntheticCrmClient.mjs";
export const DMS_QA_BASE=(process.env.NEXT_PUBLIC_FINAI_SYNTHETIC_DMS_API_BASE??"").trim();
export const archiveQaAvailable=(base=DMS_QA_BASE,origin=typeof location==="undefined"?"":location.origin)=>syntheticCrmAvailable(base,origin);
export const archiveKinds=Object.freeze({quote_released:"Izdana ponudba",quote_accepted:"Sprejeta ponudba",proforma_invoice:"Predračun",sales_order:"Prodajno naročilo",purchase_order:"Nabavno naročilo",delivery_note:"Dobavnica",issued_invoice:"Izdani račun",adjustment_document:"Avans/korekcijsko dokazilo"});
const hash=v=>typeof v==="string"&&/^[a-f0-9]{64}$/.test(v);
const id=v=>Number.isSafeInteger(v)&&v>0;
const need=ok=>{if(!ok)throw Error("Neveljaven DMS QA dokaz ali nedovoljen dostop.");};
function proof(d,c,k,n){
 need(d?.companyId===c&&d.kind===k&&d.documentId===n&&d.syntheticOnly===true&&d.sent===false&&
  d.name==="synthetic-archive-"+k+"-"+n+".pdf"&&hash(d.sourceFingerprint)&&hash(d.snapshot)&&hash(d.sha256)&&
  id(d.sizeBytes)&&d.sizeBytes<=65536&&(d.archiveId===null||id(d.archiveId)));
 if(k==="adjustment_document")need(d.adjustment?.companyId===c&&d.adjustment.documentId===n&&
  d.adjustment.syntheticOnly===true&&d.adjustment.bankConfirmed===false&&d.adjustment.taxFiled===false&&
  d.adjustment.stockMovementAllowed===false&&d.adjustment.invoiceCreated===false&&d.adjustment.sent===false);
 return d;
}
function workflowProof(d,c,n){
 const e=d?.evidence;
 const cents=v=>Number.isSafeInteger(v)&&v>=0;
 need(d?.companyId===c&&d.eventId===n&&d.syntheticOnly===true&&d.paymentAllowed===false&&d.postingAllowed===false&&
  hash(d.snapshot)&&typeof d.requiresApproval==="boolean"&&typeof d.approved==="boolean"&&(!d.approved||d.requiresApproval)&&
  ["advance","credit","return"].includes(d.kind)&&d.documentType===(d.kind==="advance"?"advance_invoice":"credit_note")&&
  Number.isSafeInteger(d.policy?.version)&&d.policy.version>=0&&e?.companyId===c&&e.kind===d.kind&&e.syntheticOnly===true&&
  e.documentRef==="SYN-ADJ-PLAN-"+n&&hash(e.planSnapshot)&&hash(e.snapshot)&&e.bankConfirmed===false&&e.taxFiled===false&&
  e.stockMovementAllowed===false&&e.paymentAllowed===false&&e.postingAllowed===false&&e.invoiceCreated===false&&
  cents(e.amountCents)&&e.amountCents>0&&["awaiting_journal","draft_prepared","matched_synthetic_journal"].includes(e.status)&&
  (e.status==="awaiting_journal"?e.journalId===null&&e.journalFingerprint===null&&d.preparedSnapshot===null&&!d.approved:
    id(e.journalId)&&hash(e.journalFingerprint)&&hash(d.preparedSnapshot))&&
  (e.status!=="matched_synthetic_journal"||!d.requiresApproval||d.approved)&&
  Array.isArray(e.expectedLines)&&[2,3].includes(e.expectedLines.length)&&e.expectedLines.every(l=>typeof l.accountType==="string"&&cents(l.debitCents)&&cents(l.creditCents)&&((l.debitCents>0)!==(l.creditCents>0)))&&
  e.expectedLines.reduce((a,l)=>a+l.debitCents,0)===e.amountCents&&e.expectedLines.reduce((a,l)=>a+l.creditCents,0)===e.amountCents);
 return d;
}
function compensationProof(d,c,n,item,date,applied){
 const t=d?.target;
 const cents=v=>Number.isSafeInteger(v)&&v>=0;
 need(t?.companyId===c&&t.eventId===n&&t.itemId===item&&id(t.invoiceId)&&id(t.adjustmentJournalId)&&id(t.adjustmentEntryId)&&
  ["credit","return"].includes(t.adjustmentKind)&&t.syntheticOnly===true&&t.bankConfirmed===false&&t.paymentAllowed===false&&t.postingAllowed===false&&
  [t.itemSnapshot,t.invoiceSourceFingerprint,t.originalJournalFingerprint,t.adjustmentFingerprint,d.applicationSnapshot,d.snapshot].every(hash)&&
  d.date===date&&id(d.yearId)&&id(d.periodId)&&d.syntheticOnly===true&&d.paymentAllowed===false&&d.taxFiled===false&&
  cents(t.amountCents)&&t.amountCents>0&&cents(d.remainingBeforeCents)&&cents(d.remainingAfterCents)&&
  d.remainingBeforeCents+t.amountCents===d.remainingAfterCents&&Array.isArray(d.priorSnapshots)&&d.priorSnapshots.every(hash)&&
  d.applied===applied&&(applied?id(d.journalId)&&d.journalId!==t.adjustmentJournalId:d.journalId===null)&&
  Array.isArray(d.lines)&&[2,3].includes(d.lines.length)&&d.lines.every((l,i)=>l.lineNo===i+1&&id(l.accountId)&&
   cents(l.debitCents)&&cents(l.creditCents)&&((l.debitCents>0)!==(l.creditCents>0)))&&
  d.lines.reduce((a,l)=>a+l.debitCents,0)===t.amountCents&&d.lines.reduce((a,l)=>a+l.creditCents,0)===t.amountCents);
 if(t.adjustmentKind==="credit")need(d.stock===null);
 else{
  const s=d.stock;
  need(s?.companyId===c&&s.eventId===n&&id(s.deliveryId)&&hash(s.returnSnapshot)&&hash(s.snapshot)&&
   s.syntheticOnly===true&&s.stockChanged===false&&Array.isArray(s.lines)&&s.lines.length>0&&s.lines.length<=100);
  s.lines.forEach(l=>{const b=l.before,a=l.after;
   need(id(l.product)&&cents(l.quantity)&&l.quantity>0&&cents(l.movementValue)&&
    id(b?.warehouseId)&&id(b.locationId)&&[b.quantity,b.value,b.version,a?.quantity,a?.value].every(cents)&&
    b.quantity-l.quantity*10000===a.quantity&&b.value-l.movementValue===a.value);
  });
 }
 return d;
}
function correctionProof(d,c,n,item,applied){
 const t=d?.target;
 const cents=v=>Number.isSafeInteger(v)&&v>=0;
 need(t?.companyId===c&&t.eventId===n&&t.itemId===item&&id(t.invoiceId)&&id(t.adjustmentJournalId)&&id(t.adjustmentEntryId)&&
  ["credit","return"].includes(t.adjustmentKind)&&t.syntheticOnly===true&&t.bankConfirmed===false&&t.paymentAllowed===false&&t.postingAllowed===false&&
  hash(t.itemSnapshot)&&hash(t.invoiceSourceFingerprint)&&hash(t.originalJournalFingerprint)&&hash(t.adjustmentFingerprint)&&
  cents(t.amountCents)&&t.amountCents>0&&cents(d.remainingBeforeCents)&&cents(d.remainingAfterCents)&&
  d.remainingBeforeCents-t.amountCents===d.remainingAfterCents&&Array.isArray(d.priorSnapshots)&&d.priorSnapshots.every(hash)&&
  d.applied===applied&&hash(d.snapshot));
 return d;
}
function clearingReversalProof(d,c,n,item,date,applied){
 const cents=v=>Number.isSafeInteger(v)&&v>=0;
 need(d?.companyId===c&&d.eventId===n&&d.itemId===item&&id(d.journalId)&&d.date===date&&
  hash(d.preparedSnapshot)&&hash(d.snapshot)&&d.syntheticOnly===true&&d.paymentAllowed===false&&d.taxFiled===false&&
  cents(d.amountCents)&&d.amountCents>0&&cents(d.remainingBeforeCents)&&cents(d.remainingAfterCents)&&
  d.remainingBeforeCents+d.amountCents===d.remainingAfterCents&&Array.isArray(d.priorSnapshots)&&d.priorSnapshots.every(hash)&&
  d.applied===applied&&(applied?id(d.reversalJournalId)&&d.reversalJournalId!==d.journalId:d.reversalJournalId===null));
 return d;
}
function advanceClearingProof(d,c,n,item){
 const t=d?.target;
 const cents=v=>Number.isSafeInteger(v)&&v>=0;
 need(t?.companyId===c&&t.eventId===n&&t.itemId===item&&[t.invoiceId,t.proformaId,t.quoteId,t.advanceJournalId,t.yearId,t.periodId].every(id)&&
  [t.itemSnapshot,t.invoiceFingerprint,t.invoiceJournalFingerprint,t.proformaFingerprint,t.receiptSnapshot,d.snapshot].every(hash)&&
  t.syntheticOnly===true&&t.bankConfirmed===false&&t.taxFiled===false&&t.paymentAllowed===false&&
  cents(t.amountCents)&&t.amountCents>0&&cents(t.originalGrossCents)&&[d.remainingBeforeCents,d.remainingAfterCents,d.currentRemainingCents].every(cents)&&d.remainingBeforeCents<=t.originalGrossCents&&
  d.remainingBeforeCents-t.amountCents===d.remainingAfterCents&&Array.isArray(d.priorSnapshots)&&d.priorSnapshots.every(hash)&&
  ["preview","draft_prepared","applied","reversed"].includes(d.status)&&(d.status==="preview"?d.journalId===null:id(d.journalId))&&
  (d.status==="reversed"?d.currentRemainingCents<=t.originalGrossCents:d.status==="applied"?d.currentRemainingCents<=t.originalGrossCents-t.amountCents:d.currentRemainingCents===d.remainingBeforeCents)&&
  Array.isArray(t.lines)&&t.lines.length===2&&t.lines.every(l=>id(l.accountId)&&typeof l.counterparty==="string"&&/^SYN-PART-[0-9]{1,12}$/.test(l.counterparty))&&
  t.lines[0].accountId!==t.lines[1].accountId&&t.lines[0].counterparty===t.lines[1].counterparty&&
  t.lines[0].debitCents===t.amountCents&&t.lines[0].creditCents===0&&t.lines[1].creditCents===t.amountCents&&t.lines[1].debitCents===0);
 return d;
}
function advanceProof(d,c,n,account,reference){
 const t=d?.target,p=t?.taxProjection;
 const cents=v=>Number.isSafeInteger(v)&&v>=0;
 need(t?.companyId===c&&t.eventId===n&&t.bankAccountId===account&&t.transactionReference===reference&&id(t.transactionId)&&id(t.proformaId)&&id(t.partnerId)&&id(t.journalId)&&
  hash(t.transactionSnapshot)&&hash(t.adjustmentFingerprint)&&hash(d.snapshot)&&typeof d.linked==="boolean"&&typeof d.replayed==="boolean"&&
  t.syntheticOnly===true&&t.bankConfirmed===false&&t.taxFiled===false&&t.paymentAllowed===false&&t.invoiceCreated===false&&
  p?.syntheticOnly===true&&p.taxFiled===false&&p.taxPosted===false&&p.method==="synthetic_source_proportional_cumulative"&&[0,95,220].includes(p.ratePermille)&&
  [p.sourceGrossCents,p.sourceNetCents,p.sourceTaxCents,p.previousGrossCents,p.cumulativeGrossCents,p.grossCents,p.netCents,p.taxCents].every(cents)&&
  p.grossCents>0&&p.sourceGrossCents<=1000000000&&p.sourceNetCents+p.sourceTaxCents===p.sourceGrossCents&&
  p.netCents+p.taxCents===p.grossCents&&p.previousGrossCents+p.grossCents===p.cumulativeGrossCents&&p.cumulativeGrossCents<=p.sourceGrossCents);
 return d;
}
function stockReturnProof(d,c,n){
 const s=d?.input?.source;
 const whole=v=>Number.isSafeInteger(v)&&v>=0;
 need(d?.companyId===c&&s?.eventId===n&&id(s.invoiceId)&&id(s.deliveryId)&&
  d.input.reference==="SYN-VAL-RET-"+s.deliveryId+"-"+n&&hash(s.issueSnapshot)&&hash(s.adjustmentFingerprint)&&hash(s.deliveryFingerprint)&&hash(d.snapshot)&&
  d.syntheticOnly===true&&d.stockChanged===false&&d.posted===false&&typeof d.qaLedgerChanged==="boolean"&&typeof d.replayed==="boolean"&&
  ["preview","approved","applied"].includes(d.status)&&typeof d.requiresApproval==="boolean"&&
  (!d.qaLedgerChanged||d.status==="applied")&&(!d.replayed||d.status==="applied")&&Array.isArray(s.original)&&s.original.length>0&&s.original.length<=100&&
  [s.quantities,d.previousQuantities,d.cumulativeQuantities].every(a=>Array.isArray(a)&&a.length===s.original.length&&a.every(whole))&&
  Array.isArray(d.priorSnapshots)&&d.priorSnapshots.every(hash)&&Array.isArray(d.lines));
 let k=0;
 s.original.forEach((o,i)=>{
  const q=s.quantities[i],prev=d.previousQuantities[i],cum=d.cumulativeQuantities[i],m=o.mapping;
  need(o.lineNo===i+1&&id(m?.product)&&id(m.warehouse)&&id(m.location)&&whole(o.issuedUnits)&&o.issuedUnits>0&&whole(o.issuedValue)&&cum===q+prev&&cum*10000<=o.issuedUnits);
  if(!q)return;
  const l=d.lines[k++],b=l?.before,a=l?.after;
  need(l?.lineNo===i+1&&l.product===m.product&&l.quantity===q&&b?.warehouseId===m.warehouse&&b.locationId===m.location&&
   [b.quantity,b.value,b.version,a?.quantity,a?.value,l.movementValue].every(whole)&&
   a.quantity===b.quantity+q*10000&&a.value===b.value+l.movementValue);
  const cumulative=x=>{const v=BigInt(o.issuedValue)*BigInt(x)*10000n,den=BigInt(o.issuedUnits);return (v+den/2n)/den};
  need(BigInt(l.movementValue)===cumulative(cum)-cumulative(prev));
 });
 need(k===d.lines.length&&k>0);
 return d;
}
function returnEvidenceProof(d,c,n,item){
 const cents=v=>Number.isSafeInteger(v)&&v>=0;
 const date=v=>typeof v==="string"&&/^20[0-9]{2}-[0-9]{2}-[0-9]{2}$/.test(v)&&Number.isFinite(Date.parse(v))&&new Date(v).toISOString().slice(0,10)===v;
 need(d?.companyId===c&&d.eventId===n&&d.itemId===item&&id(d.invoiceId)&&id(d.deliveryId)&&id(d.correctionJournalId)&&date(d.date)&&
  [d.correctionSnapshot,d.issueSnapshot,d.returnSnapshot,d.snapshot].every(hash)&&
  d.syntheticOnly===true&&d.explicitScopeOnly===true&&d.costOfSalesPosted===false&&d.postingAllowed===false&&d.stockChanged===false&&
  d.stockValueScale===100000000&&Number.isSafeInteger(d.grossCorrectionCents)&&d.grossCorrectionCents<0&&
  cents(d.netReceivableReductionCents)&&cents(d.restoredOriginalCostValue)&&cents(d.netRestoredCostValue)&&
  Array.isArray(d.stockLines)&&d.stockLines.length>0&&d.stockLines.length<=100);
 const reversed=d.compensation!==null;
 if(reversed)need(id(d.compensation?.journalId)&&d.compensation.journalId!==d.correctionJournalId&&date(d.compensation.date)&&
  d.compensation.date>=d.date&&hash(d.compensation.snapshot)&&hash(d.stockCompensationSnapshot));
 else need(d.stockCompensationSnapshot===null);
 need(d.netReceivableReductionCents===(reversed?0:-d.grossCorrectionCents));
 const seen=new Set(),products=new Set();let value=0,net=0;
 for(const l of d.stockLines){
  need([l.lineNo,l.productId,l.warehouseId,l.locationId,l.returnedPieces].every(id)&&!seen.has(l.lineNo)&&!products.has(l.productId)&&
   cents(l.originalCostValue)&&l.compensatedPieces===(reversed?l.returnedPieces:0)&&
   l.netRestoredCostValue===(reversed?0:l.originalCostValue));
  seen.add(l.lineNo);products.add(l.productId);value+=l.originalCostValue;net+=l.netRestoredCostValue;
  need(cents(value)&&cents(net));
 }
 need(value===d.restoredOriginalCostValue&&net===d.netRestoredCostValue);
 const q=d.costProjection;
 const rounded=Math.floor(value/1000000)+(value%1000000>=500000?1:0),residual=value-rounded*1000000;
 const receipt=rounded===0?[]:[{role:"inventory_stock",debitCents:rounded,creditCents:0},{role:"cost_of_goods_sold",debitCents:0,creditCents:rounded}];
 const inverse=reversed?receipt.map(l=>({role:l.role,debitCents:l.creditCents,creditCents:l.debitCents})):[];
 const sameLines=(a,b)=>Array.isArray(a)&&a.length===b.length&&a.every((l,i)=>l?.role===b[i].role&&l.debitCents===b[i].debitCents&&l.creditCents===b[i].creditCents);
 need(q?.valueScale===100000000&&q.originalCostValue===value&&q.receiptCents===rounded&&q.receiptRoundingResidualValue===residual&&
  q.compensated===reversed&&q.netStockIncreaseCents===(reversed?0:rounded)&&q.netRoundingResidualValue===(reversed?0:residual)&&
  sameLines(q.receiptLines,receipt)&&sameLines(q.compensationLines,inverse)&&q.explicitSingleReturnOnly===true&&
  q.originalCostPostingVerified===false&&q.accountMappingVerified===false&&q.syntheticOnly===true&&q.postingAllowed===false);
 return d;
}
function taxMonth(month){
 need(typeof month==="string"&&/^20[0-9]{2}-(0[1-9]|1[0-2])$/.test(month));
 const [y,m]=month.split("-").map(Number);
 return [month+"-01",month+"-"+String(new Date(Date.UTC(y,m,0)).getUTCDate()).padStart(2,"0")];
}
function commercialTaxProof(d,c,n,item,month){
 const [start,end]=taxMonth(month),fields=["netCents","taxCents","grossCents"];
 const money=r=>r&&fields.every(k=>Number.isSafeInteger(r[k]))&&r.netCents+r.taxCents===r.grossCents;
 need(d?.companyId===c&&d.itemId===item&&d.advanceEventId===n&&id(d.advanceJournalId)&&d.start===start&&d.end===end&&
  d.explicitScopeOnly===true&&d.syntheticOnly===true&&d.completeReturn===false&&d.submissionAllowed===false&&d.postingAllowed===false&&
  hash(d.snapshot)&&hash(d.advanceReceiptSnapshot)&&Array.isArray(d.correctionMovements)&&d.correctionMovements.length<=200&&money(d.correctionTotals));
 const seen=new Set(),events=new Map(),totals={netCents:0,taxCents:0,grossCents:0};
 for(const r of d.correctionMovements){
  need(id(r.eventId)&&id(r.sourceInvoiceId)&&id(r.journalId)&&!seen.has(r.journalId)&&r.journalId!==d.advanceJournalId&&
   hash(r.snapshot)&&hash(r.sourceFingerprint)&&["credit","return","compensation"].includes(r.kind)&&
   typeof r.date==="string"&&/^20[0-9]{2}-[0-9]{2}-[0-9]{2}$/.test(r.date)&&r.date>=start&&r.date<=end&&money(r)&&
   fields.every(k=>r.kind==="compensation"?r[k]>=0:r[k]<=0)&&r.grossCents!==0);
  seen.add(r.journalId);
  const event=events.get(r.eventId)??{};
  const slot=r.kind==="compensation"?"compensation":"original";
  need(!event[slot]);event[slot]=r;events.set(r.eventId,event);
  for(const k of fields){totals[k]+=r[k];need(Number.isSafeInteger(totals[k]));}
 }
 for(const {original,compensation} of events.values())if(original&&compensation)need(
  original.date<=compensation.date&&original.sourceInvoiceId===compensation.sourceInvoiceId&&original.sourceFingerprint===compensation.sourceFingerprint&&
  fields.every(k=>original[k]+compensation[k]===0));
 need(fields.every(k=>totals[k]===d.correctionTotals[k]));
 const p=d.advanceProjection;
 need(money(p)&&fields.every(k=>p[k]>=0)&&p.grossCents>0&&p.syntheticOnly===true&&p.taxPosted===false&&p.taxFiled===false&&
  [0,95,220].includes(p.ratePermille)&&p.method==="synthetic_source_proportional_cumulative"&&
  ["sourceGrossCents","sourceNetCents","sourceTaxCents","previousGrossCents","cumulativeGrossCents"].every(k=>Number.isSafeInteger(p[k])&&p[k]>=0)&&
  p.sourceGrossCents===p.sourceNetCents+p.sourceTaxCents&&p.previousGrossCents+p.grossCents===p.cumulativeGrossCents&&p.cumulativeGrossCents<=p.sourceGrossCents);
 return d;
}
const productionRoles=["material_stock","work_in_progress","finished_goods","labor_absorption","overhead_absorption"];
export function productionLedgerProof(d,c,ref){
 const cents=v=>Number.isSafeInteger(v)&&v>=0;
 need(id(c)&&/^SYN-VAL-WO-[0-9]{1,12}$/.test(ref)&&d?.companyId===c&&d.reference===ref&&id(d.fiscalYearId)&&
  ["posted","compensated"].includes(d.status)&&hash(d.snapshot)&&hash(d.originalPlanSnapshot)&&
  d.syntheticOnly===true&&d.readOnly===true&&d.postingAllowed===false&&d.stockChanged===false&&d.actualBusinessDatesVerified===false&&d.wipCents===0&&
  Array.isArray(d.events)&&d.events.length>=1&&d.events.length<=140&&Array.isArray(d.rows)&&d.rows.length===5);
 const eventIds=new Set(),proposals=new Set(),journals=new Set();
 for(const e of d.events){
  need(hash(e.sourceEventId)&&hash(e.proposalId)&&!eventIds.has(e.sourceEventId)&&!proposals.has(e.proposalId)&&
   (e.journalId===null||(id(e.journalId)&&!journals.has(e.journalId))));
  eventIds.add(e.sourceEventId);proposals.add(e.proposalId);if(e.journalId!==null)journals.add(e.journalId);
 }
 need(journals.size>0);
 const comp=d.compensation,done=d.status==="compensated";
 if(done)need(d.events.length===1&&comp&&id(comp.journalId)&&!journals.has(comp.journalId)&&
  comp.originalJournalId===d.events[0].journalId&&comp.sourceEventId===d.events[0].sourceEventId&&hash(comp.proposalId)&&hash(comp.planSnapshot));
 else need(comp===null);
 const keys=["originalDebitCents","originalCreditCents","compensationDebitCents","compensationCreditCents"];
 const totals=Object.fromEntries(keys.map(k=>[k,0]));
 const roles=new Set();let net=0;
 for(const r of d.rows){
  need(productionRoles.includes(r.role)&&!roles.has(r.role)&&keys.every(k=>cents(r[k]))&&Number.isSafeInteger(r.netCents)&&
   r.compensationDebitCents===(done?r.originalCreditCents:0)&&r.compensationCreditCents===(done?r.originalDebitCents:0)&&
   r.netCents===r.originalDebitCents-r.originalCreditCents+r.compensationDebitCents-r.compensationCreditCents);
  roles.add(r.role);net+=r.netCents;need(Number.isSafeInteger(net));
  if(r.role==="work_in_progress")need(r.netCents===0);
  for(const k of keys){totals[k]+=r[k];need(Number.isSafeInteger(totals[k]));}
 }
 need(net===0&&keys.every(k=>totals[k]===d[k])&&d.originalDebitCents===d.originalCreditCents&&
  d.originalDebitCents>0&&d.compensationDebitCents===d.compensationCreditCents);
 return d;
}
export function createArchiveQaClient({base=DMS_QA_BASE,origin=typeof location==="undefined"?"":location.origin,
 fetcher=globalThis.fetch,cookie=()=>typeof document==="undefined"?"":document.cookie,cryptoProvider=globalThis.crypto}={}){
 need(archiveQaAvailable(base,origin));
 const req=async(c,k,n,suffix="",body=null)=>{
  need(id(c)&&id(n)&&Object.hasOwn(archiveKinds,k)&&archiveQaAvailable(base,origin));
  const headers={Accept:suffix==="/pdf"?"application/pdf":"application/json","X-Requested-With":"XMLHttpRequest"};
  if(body){
   const csrf=await fetcher(origin+"/sanctum/csrf-cookie",{method:"GET",credentials:"include",cache:"no-store",redirect:"error",headers:{Accept:"application/json"}});
   need(csrf.ok);
   const token=String(cookie()).split(";").map(s=>s.trim()).find(s=>s.startsWith("XSRF-TOKEN="));
   need(token);headers["X-XSRF-TOKEN"]=decodeURIComponent(token.slice(11));headers["Content-Type"]="application/json";
  }
  const r=await fetcher(base.replace(/\/$/,"")+"/companies/"+c+"/demo/archive-evidence/"+k+"/"+n+suffix,
    {method:body?"POST":"GET",headers,credentials:"include",cache:"no-store",redirect:"error",...(body?{body:JSON.stringify(body)}:{})});
  if(!r.ok)throw Error("DMS QA zahteva zavrnjena ("+r.status+"). Ponovno preveri stanje.");
  return r;
 };
 return {
  async productionLedger(c,ref){
   need(id(c)&&typeof ref==="string"&&/^SYN-VAL-WO-[0-9]{1,12}$/.test(ref)&&archiveQaAvailable(base,origin));
   const response=await fetcher(base.replace(/\/$/,"")+"/companies/"+c+"/demo/production-ledger/"+ref,
    {method:"GET",headers:{Accept:"application/json","X-Requested-With":"XMLHttpRequest"},credentials:"include",cache:"no-store",redirect:"error"});
   if(!response.ok)throw Error("Pregled proizvodnih dokazil zavrnjen ("+response.status+").");
   return productionLedgerProof((await response.json()).data,c,ref);
  },
  async preview(c,k,n){return proof((await (await req(c,k,n)).json()).data,c,k,n);},
  async confirm(c,k,n,p){
   proof(p,c,k,n);need(p.archiveId===null);
   const d=proof((await (await req(c,k,n,"",{snapshot:p.snapshot,confirmed:true})).json()).data,c,k,n);
   need(id(d.archiveId)&&d.snapshot===p.snapshot&&d.sha256===p.sha256);return d;
  },
  async workflow(c,n){return workflowProof((await (await req(c,"adjustment_document",n,"/workflow")).json()).data,c,n);},
  async confirmWorkflow(c,n,action,p){
   workflowProof(p,c,n);
   need((action==="prepare"&&p.evidence.status==="awaiting_journal")||
    (action==="approve"&&p.evidence.status==="draft_prepared"&&p.requiresApproval&&!p.approved));
   const d=workflowProof((await (await req(c,"adjustment_document",n,"/workflow",{action,snapshot:p.snapshot,confirmed:true})).json()).data,c,n);
   need(d.kind===p.kind&&d.evidence.planSnapshot===p.evidence.planSnapshot&&d.evidence.status==="draft_prepared"&&
    d.policy.version===p.policy.version&&d.requiresApproval===p.requiresApproval&&
    (action==="prepare"?!d.approved:d.approved&&d.preparedSnapshot===p.preparedSnapshot&&d.evidence.journalId===p.evidence.journalId));
   return d;
  },
  async correctionCompensation(c,n,item,date){
   need(id(item)&&typeof date==="string"&&/^20[0-9]{2}-[0-9]{2}-[0-9]{2}$/.test(date));
   return compensationProof((await (await req(c,"adjustment_document",n,"/receivable/"+item+"/compensate/"+date)).json()).data,c,n,item,date,false);
  },
  async confirmCorrectionCompensation(c,n,item,date,p){
   need(id(item)&&typeof date==="string"&&/^20[0-9]{2}-[0-9]{2}-[0-9]{2}$/.test(date));
   compensationProof(p,c,n,item,date,false);
   const d=compensationProof((await (await req(c,"adjustment_document",n,"/receivable/"+item+"/compensate/"+date,{snapshot:p.snapshot,confirmed:true})).json()).data,c,n,item,date,true);
   const original={...p},actual={...d};delete original.journalId;delete original.applied;delete actual.journalId;delete actual.applied;
   need(JSON.stringify(original)===JSON.stringify(actual));return d;
  },
  async correction(c,n,item){
   need(id(item));return correctionProof((await (await req(c,"adjustment_document",n,"/receivable/"+item)).json()).data,c,n,item,false);
  },
  async confirmCorrection(c,n,item,p){
   need(id(item));correctionProof(p,c,n,item,false);
   const d=correctionProof((await (await req(c,"adjustment_document",n,"/receivable/"+item,{snapshot:p.snapshot,confirmed:true})).json()).data,c,n,item,true);
   need(d.snapshot===p.snapshot&&d.target.adjustmentFingerprint===p.target.adjustmentFingerprint&&
    d.remainingBeforeCents===p.remainingBeforeCents&&d.remainingAfterCents===p.remainingAfterCents&&d.target.amountCents===p.target.amountCents);
   return d;
  },
  async clearingReversal(c,n,item,date){
   need(id(item)&&typeof date==="string"&&/^20[0-9]{2}-[0-9]{2}-[0-9]{2}$/.test(date));
   return clearingReversalProof((await (await req(c,"adjustment_document",n,"/advance-clearing/"+item+"/reverse/"+date)).json()).data,c,n,item,date,false);
  },
  async confirmClearingReversal(c,n,item,date,p){
   need(id(item)&&typeof date==="string"&&/^20[0-9]{2}-[0-9]{2}-[0-9]{2}$/.test(date));
   clearingReversalProof(p,c,n,item,date,false);
   const d=clearingReversalProof((await (await req(c,"adjustment_document",n,"/advance-clearing/"+item+"/reverse/"+date,{snapshot:p.snapshot,confirmed:true})).json()).data,c,n,item,date,true);
   need(d.snapshot===p.snapshot&&d.preparedSnapshot===p.preparedSnapshot&&d.journalId===p.journalId&&
    d.remainingBeforeCents===p.remainingBeforeCents&&d.remainingAfterCents===p.remainingAfterCents&&d.amountCents===p.amountCents);
   return d;
  },
  async advanceClearing(c,n,item){
   need(id(item));return advanceClearingProof((await (await req(c,"adjustment_document",n,"/advance-clearing/"+item)).json()).data,c,n,item);
  },
  async prepareAdvanceClearing(c,n,item,p){
   need(id(item));advanceClearingProof(p,c,n,item);need(p.status==="preview");
   const d=advanceClearingProof((await (await req(c,"adjustment_document",n,"/advance-clearing/"+item,{snapshot:p.snapshot,confirmed:true})).json()).data,c,n,item);
   need(d.status==="draft_prepared"&&d.snapshot===p.snapshot&&d.remainingBeforeCents===p.remainingBeforeCents&&
    d.remainingAfterCents===p.remainingAfterCents&&JSON.stringify(d.target)===JSON.stringify(p.target));return d;
  },
  async commercialReturn(c,n,item){
   need(id(item));
   return returnEvidenceProof((await (await req(c,"adjustment_document",n,"/receivable/"+item+"/return-evidence")).json()).data,c,n,item);
  },
  async commercialTax(c,n,item,account,reference,month){
   need(id(item)&&id(account)&&typeof reference==="string"&&/^SYN-BTX-[0-9]{1,12}$/.test(reference));
   taxMonth(month);
   return commercialTaxProof((await (await req(c,"adjustment_document",n,"/advance/"+account+"/"+reference+"/tax-evidence/"+item+"/"+month)).json()).data,c,n,item,month);
  },
  async advance(c,n,account,reference){
   need(id(account)&&typeof reference==="string"&&/^SYN-BTX-[0-9]{1,12}$/.test(reference));
   return advanceProof((await (await req(c,"adjustment_document",n,"/advance/"+account+"/"+reference)).json()).data,c,n,account,reference);
  },
  async confirmAdvance(c,n,account,reference,p){
   need(id(account)&&typeof reference==="string"&&/^SYN-BTX-[0-9]{1,12}$/.test(reference));
   advanceProof(p,c,n,account,reference);need(!p.linked);
   const d=advanceProof((await (await req(c,"adjustment_document",n,"/advance/"+account+"/"+reference,{snapshot:p.snapshot,confirmed:true})).json()).data,c,n,account,reference);
   need(d.linked&&d.snapshot===p.snapshot&&d.target.transactionSnapshot===p.target.transactionSnapshot&&d.target.adjustmentFingerprint===p.target.adjustmentFingerprint&&JSON.stringify(d.target.taxProjection)===JSON.stringify(p.target.taxProjection));
   return d;
  },
  async stockReturn(c,n){
   return stockReturnProof((await (await req(c,"adjustment_document",n,"/stock-return")).json()).data,c,n);
  },
  async confirmStockReturn(c,n,action,p){
   stockReturnProof(p,c,n);
   need((action==="approve"&&p.requiresApproval&&p.status==="preview")||
    (action==="apply"&&((p.requiresApproval&&p.status==="approved")||(!p.requiresApproval&&p.status==="preview"))));
   const d=stockReturnProof((await (await req(c,"adjustment_document",n,"/stock-return",{action,snapshot:p.snapshot,confirmed:true})).json()).data,c,n);
   need(d.snapshot===p.snapshot&&d.input.source.issueSnapshot===p.input.source.issueSnapshot&&
    d.status===(action==="approve"?"approved":"applied")&&d.qaLedgerChanged===(action==="apply"));
   return d;
  },
  async pdf(c,k,n,p){
   proof(p,c,k,n);need(id(p.archiveId)&&cryptoProvider?.subtle);
   const r=await req(c,k,n,"/pdf");
   need(r.headers?.get("content-type")?.split(";")[0]==="application/pdf");
   const bytes=new Uint8Array(await r.arrayBuffer());
   need(bytes.length===p.sizeBytes&&new TextDecoder().decode(bytes.slice(0,5))==="%PDF-");
   const digest=Array.from(new Uint8Array(await cryptoProvider.subtle.digest("SHA-256",bytes)),x=>x.toString(16).padStart(2,"0")).join("");
   need(digest===p.sha256);return bytes;
  }
 };
}
