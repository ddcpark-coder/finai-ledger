import {SYNTHETIC_CRM_API_BASE,syntheticCrmAvailable} from "../next11/syntheticCrmClient.mjs";
const integer=v=>Number.isSafeInteger(v)&&v>0;
const date=v=>typeof v==="string"&&/^20[0-9]{2}-[0-9]{2}-[0-9]{2}$/.test(v)&&Number.isFinite(Date.parse(v+"T00:00:00Z"))&&new Date(v+"T00:00:00Z").toISOString().slice(0,10)===v;
const dealPattern=/^SYN-CRM-[A-Z0-9-]{2,40}$/;
const hash=v=>typeof v==="string"&&/^[a-f0-9]{64}$/.test(v);
export function createCrmCommercialClient({base=SYNTHETIC_CRM_API_BASE,origin=typeof location==="undefined"?"":location.origin,fetcher=globalThis.fetch,cookie=()=>typeof document==="undefined"?"":document.cookie}={}){
 if(!syntheticCrmAvailable(base,origin))throw Error("Dovoljen je samo lokalni CRM QA.");
 const request=async(company,method,path,body)=>{
  if(!integer(company)||!syntheticCrmAvailable(base,origin))throw Error("Neveljavno QA podjetje ali okolje.");
  const headers={Accept:"application/json","X-Requested-With":"XMLHttpRequest"};
  if(method==="POST"){
   const csrf=await fetcher(origin+"/sanctum/csrf-cookie",{method:"GET",credentials:"include",cache:"no-store",redirect:"error",headers:{Accept:"application/json"}});
   if(!csrf.ok)throw Error("Testna seja ni potrjena.");
   const token=String(cookie()).split(";").map(s=>s.trim()).find(s=>s.startsWith("XSRF-TOKEN="));
   if(!token)throw Error("Manjka CSRF žeton.");
   headers["X-XSRF-TOKEN"]=decodeURIComponent(token.slice(11));headers["Content-Type"]="application/json";
  }
  const r=await fetcher(base.replace(/\/$/,"")+"/companies/"+company+"/demo/crm/"+path,
   {method,headers,credentials:"include",cache:"no-store",redirect:"error",...(method==="POST"?{body:JSON.stringify(body)}:{})});
  if(!r.ok)throw Object.assign(Error("QA zahteva ni bila potrjena ("+r.status+"). Brez samodejnega ponavljanja."),{status:r.status});
  const data=(await r.json())?.data;
  if(!data||data.companyId!==company||data.syntheticOnly!==true)throw Error("Neveljaven sintetični odgovor.");
  return data;
 };
 return {
  async createQuote(company,deal,partnerId,from,until,taxPermille){
   if(!deal||deal.companyId!==company||!dealPattern.test(deal.id??"")||!integer(deal.version)||deal.version>5||
     !["Ponudba","Pogajanja","Pridobljeno"].includes(deal.stage)||!integer(partnerId)||!date(from)||!date(until)||from>until||![0,95,220].includes(taxPermille))throw Error("Neveljavni podatki za QA ponudbo.");
   const data=await request(company,"POST","quote-from-opportunity",{dealId:deal.id,version:deal.version,partnerId,date:from,until,taxPermille,confirmed:true});
   if(data.kind!=="quote"||!integer(data.documentId)||!hash(data.snapshot)||typeof data.requiresApproval!=="boolean")throw Error("Neveljavna QA ponudba.");
   return data;
  },
  async settlement(company,invoiceId,asOf){
   if(!integer(invoiceId)||!date(asOf))throw Error("Neveljavni podatki za QA pregled.");
   const d=await request(company,"GET","invoices/"+invoiceId+"/settlement?asOf="+encodeURIComponent(asOf));
   if(d.invoiceId!==invoiceId||d.asOf!==asOf||!dealPattern.test(d.dealId??"")||
     ![d.quoteId,d.salesOrderId,d.deliveryId].every(integer)||!["awaiting_journal","open","partial","settled"].includes(d.status)||
     ![d.grossCents,d.allocatedCents,d.remainingCents].every(v=>Number.isSafeInteger(v)&&v>=0)||d.grossCents<=0||
     d.grossCents!==d.allocatedCents+d.remainingCents||d.paymentAllowed!==false||d.postingAllowed!==false||d.bankConfirmed!==false||!hash(d.snapshot)||
     (d.status==="awaiting_journal"?(d.journalId!==null||d.openItemId!==null||d.allocatedCents!==0):(!integer(d.journalId)||!integer(d.openItemId)))||
     (d.status==="settled"&&d.remainingCents!==0)||(d.status==="partial"&&(d.remainingCents===0||d.allocatedCents===0))||(d.status==="open"&&d.allocatedCents!==0))throw Error("Neveljaven QA pregled poravnave.");
   return d;
  }
 };
}
