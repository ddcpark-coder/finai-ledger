// Synthetic-only sync transport. No production path and NEVER automatic upload.
// Explicit localhost + build flag + session CSRF guard. Production can't call it,
// even if the build flag is accidentally enabled.
import {deliverySample} from "./demoDeliveryProof.mjs";

export const SYNC_DEMO_API_BASE=(process.env.NEXT_PUBLIC_FINAI_SYNTHETIC_SYNC_API_BASE??"").trim();
const LOOPBACK=new Set(["localhost","127.0.0.1","[::1]"]);
export function syntheticSyncAvailable(base=SYNC_DEMO_API_BASE,origin=
  typeof location==="undefined"?"":location.origin){
 try{
  const browser=new URL(origin),target=new URL(base);
  return LOOPBACK.has(browser.hostname)&&LOOPBACK.has(target.hostname)
    &&browser.origin===target.origin&&target.pathname.replace(/\/$/,"")==="/api";
 }catch{return false}
}
function assertSession(base,origin){
 if(!syntheticSyncAvailable(base,origin))
  throw new Error("Testna sinhronizacija je na voljo samo v lokalnem FinAI razvojnem okolju.");
}
function urlFor(base,companyId){
 const doc=deliverySample(companyId);
 return base.replace(/\/$/,"")+"/companies/"+companyId+
  "/demo/sync-receipts/"+encodeURIComponent(doc.id);
}
function csrfToken(cookie){
 const field=String(cookie??"").split("; ").find(item=>item.startsWith("XSRF-TOKEN="));
 return field?decodeURIComponent(field.slice("XSRF-TOKEN=".length)):null;
}
export function fieldSelection(state,chosen){
 const missing=new Set();
 for(const id of chosen){
  if(!state.licensed.includes(id))missing.add(id);
  for(const dependency of state.requires[id]??[])if(!chosen.includes(dependency))missing.add(dependency);
 }
 return [...missing].sort();
}
const fieldIds=["B04","B05","B11","D03"];
function validList(items){
 return Array.isArray(items)&&items.every(id=>fieldIds.includes(id))&&new Set(items).size===items.length;
}
function validVersion(n){return Number.isSafeInteger(n)&&n>=0;}
export function createSyntheticSyncClient({
 base=SYNC_DEMO_API_BASE,origin=typeof location==="undefined"?"":location.origin,
 fetcher=globalThis.fetch,cookie=()=>typeof document==="undefined"?"":document.cookie
}={}){
 assertSession(base,origin);
 const request=async (method,path,body)=>{
  assertSession(base,origin);
  let xsrf;
  if(method==="POST"){
   const init=await fetcher(origin+"/sanctum/csrf-cookie",{
    method:"GET",credentials:"include",cache:"no-store",headers:{"Accept":"application/json"}
   });
   if(!init.ok)throw Object.assign(new Error("Preverjanje lokalne seje ni uspelo."),{status:init.status});
   xsrf=csrfToken(cookie());
   if(!xsrf)throw new Error("Manjka CSRF zaščita lokalne testne seje.");
  }
  const response=await fetcher(path,{
   method,credentials:"include",cache:"no-store",
   headers:{
    "Accept":"application/json","X-Requested-With":"XMLHttpRequest",
    ...(method==="POST"?{"Content-Type":"application/json","X-XSRF-TOKEN":xsrf}:{})
   },
   ...(method==="POST"?{body:JSON.stringify(body)}:{})
  });
  if(!response.ok){
   const message=response.status===409
    ?"Konflikt različic: lokalni zapis ni bil prepisan."
    :response.status===401||response.status===403
      ?"Dostop do testne sinhronizacije ni dovoljen."
      :"Testni strežnik ni dosegljiv ("+response.status+").";
   throw Object.assign(new Error(message),{status:response.status});
  }
  const data=(await response.json()).data;
  if(data?.demo_only!==true||data?.real_sync_enabled!==false)
   throw new Error("Nepričakovan odgovor testnega sinhronizacijskega API-ja.");
  return data;
 };
 return {
  status(companyId){return request("GET",urlFor(base,companyId))},
  latest(companyId){return request("GET",urlFor(base,companyId)+"/latest")},
  async fieldModules(companyId,selection=null){
   deliverySample(companyId);
   if(selection&&(!validVersion(selection.version)||!validList(selection.enabled)))
    throw new Error("Neveljaven izbor modulov.");
   const body=selection?{version:selection.version,enabled:[...selection.enabled].sort()}:undefined;
   const response=await request(body?"POST":"GET",base.replace(/\/$/,"")+"/companies/"+companyId+"/demo/field-modules",body);
   if(response.company_id!==companyId||!validVersion(response.version)||!validList(response.enabled)||
      !validList(response.licensed)||!fieldIds.every(id=>validList(response.requires?.[id]))||
      (body&&(response.enabled.join()!==body.enabled.join()||
        ![body.version,body.version+1].includes(response.version))))
    throw new Error("Strežnik ni potrdil pričakovanega izbora za to podjetje.");
   return response;
  },
  async reviewJournal(companyId,invoice,confirm){
   const doc=deliverySample(companyId);
   if(!Number.isSafeInteger(invoice)||invoice<1||doc.lines.some(item=>item.unit!=="kos"))
    throw new Error("Potreben je izdani testni račun v kosih.");
   const path=urlFor(base,companyId)+"/invoices/"+invoice+"/journal";
   const preview=await request("GET",path);
   const r=preview.review;
   const validHash=value=>typeof value==="string"&&/^[a-f0-9]{64}$/.test(value);
   const cents=value=>{
    if(!["string","number"].includes(typeof value)||!/^\d{1,12}(\.\d{1,2})?$/.test(String(value)))return NaN;
    const [whole,part=""]=String(value).split(".");
    return Number(whole)*100+Number(part.padEnd(2,"0"));
   };
   if(preview.posted!==false||r?.company!==companyId||r.document!==doc.id||r.invoice!==invoice||
      !/^SYN-OUT-\d{1,12}$/.test(r.number)||r.currency!=="EUR"||
      ![r.actor,r.period,r.delivery,r.receipt_version].every(v=>Number.isSafeInteger(v)&&v>0)||
      ![r.snapshot,r.source,r.receipt_digest].every(validHash)||
      cents(r.gross)<=0||cents(r.net)+cents(r.vat)!==cents(r.gross)||
      r.accounts?.receivable?.code!=="9104"||r.accounts?.revenue?.code!=="9105"||r.accounts?.vat?.code!=="9106")
     throw new Error("Predogled knjiženja se ne ujema z listino.");
   if(typeof confirm!=="function"||await confirm(structuredClone(r))!==true)return null;
   const posted=await request("POST",path,{snapshot:r.snapshot,confirmed:true});
   if(posted.posted!==true||posted.invoice!==invoice||!Number.isSafeInteger(posted.journal)||posted.journal<=0)
    throw new Error("Nejasna potrditev. Pred ponovitvijo preveri dnevnik.");
   return posted.journal;
  },
  async linkDelivery(companyId,record,review,confirm){
   const doc=deliverySample(companyId);
   const units=doc.lines.map(line=>line.unit);
   if(JSON.stringify(review?.units)!==JSON.stringify(units)||record?.state!=="acknowledged"||record.companyId!==companyId||record.documentId!==doc.id||
      record.envelope?.companyId!==companyId||record.envelope?.documentId!==doc.id||
      !Number.isSafeInteger(record.serverVersion)||record.serverVersion!==record.expectedVersion+1||
      !/^[0-9a-f-]{36}$/i.test(record.clientEventId)||review?.reviewed!==true||
      review.companyId!==companyId||review.documentId!==doc.id||
      JSON.stringify(review.quantities)!==JSON.stringify(doc.lines.map(line=>line.quantity)))
    throw new Error("Manjka potrjena količina ali potrdilo hrambe.");
   const path=urlFor(base,companyId)+"/delivery";
   const expected={company_id:companyId,document_id:doc.id,client_event_id:record.clientEventId,
    version:record.serverVersion,quantities:[...review.quantities],...(units.includes("m²")?{units}:{})};
   const hash=await crypto.subtle.digest("SHA-256",new TextEncoder().encode(JSON.stringify(record.envelope)));
   expected.payload_sha256=Array.from(new Uint8Array(hash),b=>b.toString(16).padStart(2,"0")).join("");
   const matches=data=>JSON.stringify(data.units??units)===JSON.stringify(units)&&data.posted===false&&data.qualified===false&&
    Object.entries(expected).every(([k,v])=>JSON.stringify(data[k])===JSON.stringify(v));
   const preview=await request("GET",path);
   if(!matches(preview)||preview.review_only!==true||!Number.isSafeInteger(preview.delivery_id)||
      preview.delivery_id<=0||!/^SYN-DN-[0-9]+$/.test(preview.delivery_number)||
      !/^[0-9a-f]{64}$/.test(preview.source_fingerprint))
    throw new Error("Dobavnica se ne ujema z lokalnim pregledom.");
   Object.assign(expected,{delivery_id:preview.delivery_id,delivery_number:preview.delivery_number,
    source_fingerprint:preview.source_fingerprint});
   if(await confirm(structuredClone(expected))!==true)return null;
   const ack=await request("POST",path,{...expected,confirmed:true});
   if(!matches(ack)||ack.delivery_linked!==true||ack.review_only!==false||typeof ack.already_linked!=="boolean")
    throw new Error("Povezava ni potrjena. Preveri isti dogodek.");
   return ack;
  },
  upload(companyId,{eventId,expectedVersion,envelope}){
   if(typeof eventId!=="string"||!/^[a-f0-9]{8}-[a-f0-9]{4}-[1-8][a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/i.test(eventId)||
     !Number.isSafeInteger(expectedVersion)||expectedVersion>2147483646||
     expectedVersion<0||!envelope||envelope.companyId!==companyId||
     envelope.documentId!==deliverySample(companyId).id)
    throw new Error("Neveljaven lokalni sintetični dogodek.");
   // Freeze exactly the ASCII envelope submitted across the async CSRF step.
   const encoded=JSON.stringify(envelope);
   const frozen=JSON.parse(encoded);
   return crypto.subtle.digest("SHA-256",new TextEncoder().encode(encoded)).then(async bytes=>{
    const digest=Array.from(new Uint8Array(bytes),b=>b.toString(16).padStart(2,"0")).join("");
    const ack=await request("POST",urlFor(base,companyId),{
     client_event_id:eventId,expected_version:expectedVersion,envelope:frozen
    });
    if(ack.company_id!==companyId||ack.document_id!==frozen.documentId||
       ack.client_event_id!==eventId||ack.expected_version!==expectedVersion||
       ack.version!==expectedVersion+1||ack.payload_sha256!==digest||
       ack.encrypted_demo_envelope_stored!==true||ack.business_document_created!==false||
       typeof ack.already_received!=="boolean")
     throw new Error("Potrditev se ne ujema z dogodkom. Paket ostaja v čakalni vrsti.");
    return ack;
   });
  }
 };
}

// The upload plan is pure/testable. A second device must NOT overwrite a
// newer remote version without explicit human conflict review.
export function planSyntheticUpload({remoteVersion,ackVersion,localEnvelope,remoteEnvelope}){
 if(!Number.isInteger(remoteVersion)||remoteVersion<0)
  throw new Error("Neveljavna strežniška različica.");
 if(!localEnvelope) return {state:"no-local-proof"};
 if(remoteVersion>0&&ackVersion!==remoteVersion)
  return {state:"conflict",remoteVersion};
 if(remoteEnvelope&&JSON.stringify(localEnvelope)===JSON.stringify(remoteEnvelope))
  return {state:"already-synced",remoteVersion};
 return {state:"ready",expectedVersion:remoteVersion};
}

// Preview only. Removing an entitlement must also remove transitive dependents.
export function retainLicensedModules(state,chosen){
 let kept=chosen.filter(id=>state.licensed.includes(id));
 while(true){
  const next=kept.filter(id=>state.requires[id]?.every(dep=>kept.includes(dep)));
  if(next.length===kept.length)return next;
  kept=next;
 }
}
