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
export function createArchiveQaClient({base=DMS_QA_BASE,origin=typeof location==="undefined"?"":location.origin,
 fetcher=globalThis.fetch,cookie=()=>typeof document==="undefined"?"":document.cookie,cryptoProvider=globalThis.crypto}={}){
 need(archiveQaAvailable(base,origin));
 const req=async(c,k,n,suffix="",body=null)=>{
  need(id(c)&&id(n)&&Object.hasOwn(archiveKinds,k)&&archiveQaAvailable(base,origin));
  const headers={Accept:suffix?"application/pdf":"application/json","X-Requested-With":"XMLHttpRequest"};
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
  async preview(c,k,n){return proof((await (await req(c,k,n)).json()).data,c,k,n);},
  async confirm(c,k,n,p){
   proof(p,c,k,n);need(p.archiveId===null);
   const d=proof((await (await req(c,k,n,"",{snapshot:p.snapshot,confirmed:true})).json()).data,c,k,n);
   need(id(d.archiveId)&&d.snapshot===p.snapshot&&d.sha256===p.sha256);return d;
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
