import {syntheticCrmAvailable} from "../next11/syntheticCrmClient.mjs";
export const PURCHASE_QA_BASE=(process.env.NEXT_PUBLIC_FINAI_SYNTHETIC_PURCHASE_API_BASE??"").trim();
export const purchaseQaAvailable=(base=PURCHASE_QA_BASE,origin=typeof location==="undefined"?"":location.origin)=>syntheticCrmAvailable(base,origin);
const id=v=>Number.isSafeInteger(v)&&v>0;
const cents=v=>Number.isSafeInteger(v)&&v>=0;
const hash=v=>typeof v==="string"&&/^[a-f0-9]{64}$/.test(v);
const date=v=>typeof v==="string"&&/^20[0-9]{2}-[0-9]{2}-[0-9]{2}$/.test(v)&&Number.isFinite(Date.parse(v+"T00:00:00Z"))&&new Date(v+"T00:00:00Z").toISOString().slice(0,10)===v;
const need=(ok)=>{if(!ok)throw Error("Neveljaven ali nedovoljen nabavni QA odgovor/zahteva.");};
const matchProof=(d,company,order,invoice)=>{
 need(d?.companyId===company&&d.orderId===order&&d.invoiceId===invoice&&id(d.partnerId)&&
  d.syntheticOnly===true&&d.postingAllowed===false&&d.paymentAllowed===false&&d.stockChanged===false&&
  hash(d.snapshot)&&hash(d.receiptSnapshot)&&hash(d.invoiceFingerprint)&&
  ["awaiting_receipts","variance","matched"].includes(d.status)&&
  (d.matchId===null||id(d.matchId))&&(d.matchId===null||d.status==="matched")&&
  [d.netCents,d.taxCents,d.grossCents].every(cents)&&d.grossCents===d.netCents+d.taxCents&&
  Number.isSafeInteger(d.netVarianceCents)&&Number.isSafeInteger(d.grossVarianceCents)&&
  Array.isArray(d.lines)&&d.lines.length>0&&d.lines.length<=100);
 let net=0,tax=0,variance=false,short=false;
 d.lines.forEach((l,i)=>{
  need(l.lineNo===i+1&&id(l.orderedQuantity)&&id(l.invoicedQuantity)&&cents(l.receivedQuantity)&&
   l.receivedQuantity<=l.orderedQuantity&&[l.orderedNetCents,l.invoiceNetCents,l.invoiceTaxCents].every(cents)&&
   typeof l.variance==="boolean"&&(l.variance||l.orderedQuantity===l.invoicedQuantity));
  net+=l.invoiceNetCents;tax+=l.invoiceTaxCents;variance||=l.variance;short||=l.receivedQuantity!==l.orderedQuantity;
 });
 need(net===d.netCents&&tax===d.taxCents&&d.status===(variance?"variance":short?"awaiting_receipts":"matched"));
 return d;
};
const payableProof=(d,company,order,invoice,asOf)=>{
 const p=d?.plan;
 need(p?.companyId===company&&p.orderId===order&&p.invoiceId===invoice&&id(p.matchId)&&id(p.partnerId)&&
  hash(p.matchSnapshot)&&hash(d.planSnapshot)&&hash(d.snapshot)&&d.asOf===asOf&&
  d.syntheticOnly===true&&d.currentStateOnly===true&&d.bankConfirmed===false&&d.postingAllowed===false&&d.paymentAllowed===false&&
  [d.grossCents,d.allocatedCents,d.remainingCents].every(cents)&&d.grossCents>0&&p.grossCents===d.grossCents&&
  d.allocatedCents+d.remainingCents===d.grossCents&&Array.isArray(d.allocationSnapshots)&&
  d.allocationSnapshots.every(hash)&&
  ["awaiting_journal","draft_prepared","awaiting_open_item","open","partial","settled"].includes(d.status));
 const noItem=["awaiting_journal","draft_prepared","awaiting_open_item"].includes(d.status);
 need((d.status==="awaiting_journal"?d.journalId===null&&d.journalSnapshot===null:id(d.journalId)&&hash(d.journalSnapshot))&&
  (noItem?d.openItemId===null:id(d.openItemId))&&
  (["awaiting_journal","draft_prepared","awaiting_open_item","open"].includes(d.status)?d.allocatedCents===0:
   d.status==="partial"?d.allocatedCents>0&&d.remainingCents>0:d.remainingCents===0)&&
  Array.isArray(p.lines)&&[2,3].includes(p.lines.length)&&p.lines.every(l=>id(l.accountId)&&cents(l.debitCents)&&cents(l.creditCents)&&((l.debitCents>0)!==(l.creditCents>0)))&&
  p.lines.reduce((a,l)=>a+l.debitCents,0)===d.grossCents&&p.lines.reduce((a,l)=>a+l.creditCents,0)===d.grossCents);
 return d;
};
export function createPurchaseQaClient({base=PURCHASE_QA_BASE,origin=typeof location==="undefined"?"":location.origin,
 fetcher=globalThis.fetch,cookie=()=>typeof document==="undefined"?"":document.cookie}={}){
 need(purchaseQaAvailable(base,origin));
 const req=async(company,order,invoice,path,body)=>{
  need([company,order,invoice].every(id)&&purchaseQaAvailable(base,origin));
  const method=body?"POST":"GET",headers={Accept:"application/json","X-Requested-With":"XMLHttpRequest"};
  if(body){
   const csrf=await fetcher(origin+"/sanctum/csrf-cookie",{method:"GET",credentials:"include",cache:"no-store",redirect:"error",headers:{Accept:"application/json"}});
   if(!csrf.ok)throw Error("Testna seja ni potrjena.");
   const token=String(cookie()).split(";").map(s=>s.trim()).find(s=>s.startsWith("XSRF-TOKEN="));
   if(!token)throw Error("Manjka CSRF žeton.");
   headers["X-XSRF-TOKEN"]=decodeURIComponent(token.slice(11));headers["Content-Type"]="application/json";
  }
  const r=await fetcher(base.replace(/\/$/,"")+"/companies/"+company+"/demo/purchase-orders/"+order+"/invoices/"+invoice+"/"+path,
   {method,headers,credentials:"include",cache:"no-store",redirect:"error",...(body?{body:JSON.stringify(body)}:{})});
  if(!r.ok)throw Object.assign(Error("Nabavni QA zahteva ni bila potrjena ("+r.status+"). Najprej osveži stanje."),{status:r.status});
  return (await r.json())?.data;
 };
 return {
  async match(company,order,invoice){return matchProof(await req(company,order,invoice,"match"),company,order,invoice);},
  async confirmMatch(company,order,invoice,preview){
   matchProof(preview,company,order,invoice);need(preview.status==="matched"&&preview.matchId===null);
   const d=matchProof(await req(company,order,invoice,"match",{snapshot:preview.snapshot,confirmed:true}),company,order,invoice);
   need(id(d.matchId)&&d.snapshot===preview.snapshot);return d;
  },
  async payable(company,order,invoice,asOf){
   need(date(asOf));return payableProof(await req(company,order,invoice,"payable?asOf="+encodeURIComponent(asOf)),company,order,invoice,asOf);
  },
  async confirmPayable(company,order,invoice,asOf,action,preview){
   need(date(asOf));payableProof(preview,company,order,invoice,asOf);
   need((action==="prepare"&&preview.status==="awaiting_journal")||(action==="register"&&preview.status==="awaiting_open_item"));
   const d=payableProof(await req(company,order,invoice,"payable",{asOf,action,snapshot:preview.snapshot,confirmed:true}),company,order,invoice,asOf);
   need(d.planSnapshot===preview.planSnapshot&&d.status===(action==="prepare"?"draft_prepared":"open"));return d;
  }
 };
}
