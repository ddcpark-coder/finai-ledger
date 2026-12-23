"use client";
import {FieldGuide,FieldModules,FieldJournal} from "./FieldGuide";
import PaidWork from "./PaidWork";
import DemoQuantityReview from "../documents/DemoQuantityReview";
import OfflinePurchaseReview from "../procurement/OfflinePurchaseReview";
import OfflineAdvanceReview from "../documents/OfflineAdvanceReview";
import OfflineProductionReview from "../documents/OfflineProductionReview";

import {useEffect,useRef,useState} from "react";
import Link from "next/link";
import BusinessBriefCompact from "../next11/BusinessBriefCompact";
import {deliverySample,finalizeDemoDelivery,verifyDemoDelivery} from "../documents/demoDeliveryProof.mjs";
import {createDemoDeliveryPdf} from "../documents/demoDeliveryPdf.mjs";
import {makePrintableDelivery} from "../documents/printableDelivery.mjs";
import DeliveryPrintPreview from "../documents/DeliveryPrintPreview";
import {createUnsignedPdfManifest,verifyUnsignedPdfManifest} from "../documents/signatureProviderAdapter.mjs";
import {
 encryptDemoProof,decryptDemoProof,storeEncryptedDemoProof,
 readEncryptedDemoProof,deleteEncryptedDemoProof
} from "../documents/mobileProofVault.mjs";
import {
 createSyntheticSyncClient,syntheticSyncAvailable,planSyntheticUpload
} from "../documents/syntheticSyncClient.mjs";
import {SYNC_STATE,readDemoOutbox,queueEncryptedDemoProof,transmitAuthenticatedDemoOutbox,
 updateDemoOutbox,discardDemoOutbox,reviewIdenticalDemoConflict,requeueReviewedConflict,
 importEncryptedDemoPending} from "../documents/demoReceiptOutbox.mjs";
import {packPortableDemoOutbox,unpackPortableDemoOutbox} from "../documents/demoOutboxPortable.mjs";
import {diagnoseFieldDevice,validateFieldDiagnostic} from "./deviceReadiness.mjs";

// A deliberately separate synthetic-only mobile route. Never cache real data,
// API responses or credentials. No network sync or certified signature.
const companyOptions=[1,2,3];
const css=`
 .fieldDemo{background:#091522;color:#ecf6ff;min-height:100dvh;font:15px/1.5 system-ui,sans-serif;padding:20px 14px 80px}
 .fieldDemo *{box-sizing:border-box}
 .fieldDemo .shell{max-width:690px;margin:0 auto}
 .fieldDemo h1{font-size:clamp(24px,5vw,35px);margin:9px 0}
 .fieldDemo h2{font-size:19px;margin:0 0 12px}
 .fieldDemo p{color:#b8cad8}
 .fieldDemo .card{border:1px solid #385065;border-radius:16px;background:#13263a;padding:18px;margin:16px 0}
 .fieldDemo label{display:block;font-weight:650;font-size:14px;margin:12px 0 6px}
 .fieldDemo select,.fieldDemo input{font:inherit;background:#0b1c2b;color:#f1f7ff;border:1px solid #68839b;border-radius:9px;padding:12px;width:100%;min-height:48px}
 .fieldDemo button{font:inherit;min-height:48px;padding:11px 14px;border-radius:10px;border:1px solid #78aaa5;background:#75e2cb;color:#08202a;font-weight:700;cursor:pointer}
 .fieldDemo button.secondary{background:#203a50;color:#f3f7ff}
 .fieldDemo button:disabled{opacity:.5;cursor:not-allowed}
 .fieldDemo button:focus-visible,.fieldDemo select:focus-visible,.fieldDemo input:focus-visible,.fieldDemo a:focus-visible{outline:3px solid #f0d873;outline-offset:3px}
 .fieldDemo .row{display:flex;gap:9px;flex-wrap:wrap;margin-top:12px}
 .fieldDemo .row>*{flex:1 1 180px}
 .fieldDemo .sign{width:100%;height:175px;background:white;touch-action:none;border:2px dashed #94b0c3;border-radius:10px}
 .fieldDemo .small{font-size:13px;color:#aec5d5}
 .fieldDemo .message{font-size:13px;overflow-wrap:anywhere;white-space:pre-wrap}
 .fieldDemo .items{padding-left:20px}
 .fieldDemo a{color:#78dfcc}
 .fieldDemo .pill{display:inline-block;border:1px solid #5a8190;border-radius:30px;padding:7px 10px;font-size:12px}
 .fieldDemo .check{display:flex;gap:11px;align-items:start;font-weight:500}
 .fieldDemo .check input{width:22px;min-height:22px;height:22px;flex:none}
 @media(max-width:440px){.fieldDemo .card{padding:14px}.fieldDemo .row>*{flex-basis:100%}}
`;

function DrawSignature({onChange,locked}){
 const canvasRef=useRef(null),moving=useRef(false),moved=useRef(false);
 useEffect(()=>{
  const canvas=canvasRef.current;
  const ratio=window.devicePixelRatio||1;
  const width=canvas.getBoundingClientRect().width;
  canvas.width=Math.max(1,Math.round(width*ratio));
  canvas.height=Math.round(175*ratio);
  const ctx=canvas.getContext("2d");
  ctx.scale(ratio,ratio);ctx.strokeStyle="#142d46";ctx.lineWidth=2.4;
  ctx.lineJoin="round";ctx.lineCap="round";
 },[]);
 const xy=event=>{
  const rect=canvasRef.current.getBoundingClientRect();
  return {x:event.clientX-rect.left,y:event.clientY-rect.top};
 };
 const down=event=>{
  if(locked)return;
  moving.current=true;moved.current=false;
  const p=xy(event),ctx=canvasRef.current.getContext("2d");
  ctx.beginPath();ctx.moveTo(p.x,p.y);
  try{canvasRef.current.setPointerCapture?.(event.pointerId)}
  catch{/* Touch emulators and older browsers may not support capture. */}
 };
 const move=event=>{
  if(!moving.current||locked)return;
  event.preventDefault();moved.current=true;
  const p=xy(event),ctx=canvasRef.current.getContext("2d");
  ctx.lineTo(p.x,p.y);ctx.stroke();
 };
 const up=()=>{
  if(moving.current&&moved.current&&!locked)
   onChange(canvasRef.current.toDataURL("image/png"));
  moving.current=false;moved.current=false;
 };
 const cancel=()=>{moving.current=false;moved.current=false};
 // Some iOS/touch emulations do not dispatch PointerMove after PointerDown.
 // Native touch handlers provide a second path with the same canvas strokes.
 const touchStart=e=>{
  if(locked||moving.current||!e.touches?.length)return;
  moving.current=true;moved.current=false;
  const p=xy(e.touches[0]),ctx=canvasRef.current.getContext("2d");
  ctx.beginPath();ctx.moveTo(p.x,p.y);
 };
 const touchMove=e=>{
  if(locked||!e.touches?.length)return;
  if(!moving.current)touchStart(e);
  const p=xy(e.touches[0]),ctx=canvasRef.current.getContext("2d");
  ctx.lineTo(p.x,p.y);ctx.stroke();moved.current=true;
 };
 return <div>
  <canvas ref={canvasRef} className="sign" aria-label="Površina za demonstracijski podpis"
   onPointerDown={down} onPointerMove={move} onPointerUp={up} onPointerCancel={cancel}
   onTouchStart={touchStart} onTouchMove={touchMove} onTouchEnd={up} onTouchCancel={cancel}/>
  <button className="secondary" type="button" disabled={locked}
   onClick={()=>{
    const canvas=canvasRef.current;
    canvas.getContext("2d").clearRect(0,0,canvas.width,canvas.height);
    onChange("");
   }}>Počisti podpis</button>
 </div>;
}
function download(bytes,name,mime){
 const blob=new Blob([bytes],{type:mime});
 const url=URL.createObjectURL(blob),a=document.createElement("a");
 a.href=url;a.download=name;document.body.appendChild(a);a.click();a.remove();
 window.setTimeout(()=>URL.revokeObjectURL(url),3000);
}

export default function FieldDemo(){
 const [companyId,setCompanyId]=useState(1);
 const [signer,setSigner]=useState("Sintetični prejemnik");
 const [signature,setSignature]=useState("");
 const [consent,setConsent]=useState(false);
 const [proof,setProof]=useState(null);
 const [printable,setPrintable]=useState(null);
 const [password,setPassword]=useState("");
 const [hasLocalCopy,setHasLocalCopy]=useState(false);
 const [status,setStatus]=useState("");
 const [busy,setBusy]=useState(false);
 const busyRef=useRef(false);
 const [online,setOnline]=useState(true);
 const [install,setInstall]=useState(null);
 const [pdfBundle,setPdfBundle]=useState(null);
 const [lockEpoch,setLockEpoch]=useState(0);
 const [syncState,setSyncState]=useState("local-only");
 const [syncVersion,setSyncVersion]=useState(null);
 const [syncMessage,setSyncMessage]=useState("");
 const [deviceReport,setDeviceReport]=useState(null);
 const [deviceBusy,setDeviceBusy]=useState(false);
 const [deviceNotice,setDeviceNotice]=useState("");
 const [reviewed,setReviewed]=useState(null);
 const [queued,setQueued]=useState(null);
 const [syncEnabled,setSyncEnabled]=useState(false);
 useEffect(()=>{setSyncEnabled(syntheticSyncAvailable())},[]);
 const syncMetaKey=id=>"finai:synthetic-sync-test:company-"+id;
 const syncMeta=id=>{
  try{return JSON.parse(localStorage.getItem(syncMetaKey(id))||"null")??{}}
  catch{return {}}
 };
 const hashEnvelope=async envelope=>{
  const raw=new TextEncoder().encode(JSON.stringify(envelope));
  const digest=await crypto.subtle.digest("SHA-256",raw);
  return Array.from(new Uint8Array(digest),b=>b.toString(16).padStart(2,"0")).join("");
 };
 const document=deliverySample(companyId);

 useEffect(()=>{
  if("serviceWorker" in navigator &&
    (location.protocol==="https:"||location.hostname==="localhost"||location.hostname==="127.0.0.1")){
    navigator.serviceWorker.register("/sw.js",{scope:"/field/"})
      .catch(()=>setStatus("Offline namestitev ni uspela; stran deluje le ob povezavi."));
  }
 },[]);
 useEffect(()=>{
  const update=()=>setOnline(navigator.onLine);
  update();window.addEventListener("online",update);window.addEventListener("offline",update);
  const onInstall=e=>{e.preventDefault();setInstall(e)};
  window.addEventListener("beforeinstallprompt",onInstall);
  return()=>{window.removeEventListener("online",update);window.removeEventListener("offline",update);window.removeEventListener("beforeinstallprompt",onInstall)};
 },[]);
 useEffect(()=>{
  let active=true;
  readEncryptedDemoProof(companyId).then(value=>{
   if(active)setHasLocalCopy(Boolean(value));
  }).catch(()=>{if(active)setHasLocalCopy(false)});
  return()=>{active=false};
 },[companyId]);
 useEffect(()=>{
  let active=true;
  readDemoOutbox(companyId).then(value=>{if(active)setQueued(value)})
   .catch(error=>{if(active){setQueued(null);setSyncMessage(error.message)}});
  return()=>{active=false};
 },[companyId]);
 const changeCompany=value=>{
  if(busyRef.current)return;
  setReviewed(null);setCompanyId(value);setSigner("Sintetični prejemnik");setSignature("");
  setConsent(false);setProof(null);setPrintable(null);setPassword("");setHasLocalCopy(false);setStatus("");
  setPdfBundle(null);setQueued(null);
  setSyncState("local-only");setSyncVersion(null);setSyncMessage("");
 };
 const lockLocal=()=>{
  if(busyRef.current)return;
  setProof(null);setPrintable(null);setSignature("");setSigner("Sintetični prejemnik");
  setConsent(false);setPassword("");setPdfBundle(null);setReviewed(null);setLockEpoch(x=>x+1);
  setStatus("Lokalni pogled je zaklenjen. Shranjeno dokazilo odpri z geslom.");
 };
 const perform=async(fn)=>{
  if(busyRef.current)return;
  busyRef.current=true;setBusy(true);setStatus("");
  try{await fn()}catch(error){setStatus(error?.message||"Operacija ni uspela.")}
  finally{busyRef.current=false;setBusy(false)}
 };
 const finalize=()=>perform(async()=>{
  const result=await finalizeDemoDelivery({document,companyId,signer,signature,accepted:consent});
  if(!await verifyDemoDelivery(result,companyId))throw new Error("Dokazila ni mogoče preveriti.");
  setProof(result);setPrintable(null);setPdfBundle(null);setStatus("Podpis je sintetičen in povezan z zamrznjeno dobavnico. Ni pravno kvalificiran.");
 });
 const save=()=>perform(async()=>{
  if(!proof)throw new Error("Najprej zaključi demonstracijski podpis.");
  if(await readDemoOutbox(companyId))
    throw new Error("Najprej ročno razreši oziroma odstrani obstoječi dogodek iz vrste.");
   const encrypted=await encryptDemoProof(proof,companyId,password);
  await storeEncryptedDemoProof(encrypted,companyId,password);
  setPassword("");setHasLocalCopy(true);
  setStatus("Šifrirana kopija je shranjena na tej napravi; nič ni poslano na strežnik.");
 });
 const restore=()=>perform(async()=>{
  const envelope=await readEncryptedDemoProof(companyId);
  const restored=await decryptDemoProof(envelope,companyId,password);
  setProof(restored);setPrintable(null);setPdfBundle(null);setSignature(restored.signatureDataUrl);
  setSigner(restored.signer);setConsent(true);setPassword("");
  setStatus("Lokalno dokazilo je dešifrirano in preverjeno.");
 });
 const remove=()=>perform(async()=>{
  if(await readDemoOutbox(companyId))
    throw new Error("Pred brisanjem kopije ročno odstrani dogodek iz vrste.");
   if(!window.confirm("Izbrišem samo lokalno šifrirano demo kopijo?"))return;
  await deleteEncryptedDemoProof(companyId,password);
  setPassword("");setProof(null);setPrintable(null);setSignature("");setConsent(false);setPdfBundle(null);setReviewed(null);setLockEpoch(x=>x+1);
  setHasLocalCopy(false);setStatus("Lokalna šifrirana kopija izbrisana.");
 });
 const queueProof=()=>perform(async()=>{
   const envelope=await readEncryptedDemoProof(companyId);
   if(!envelope)throw new Error("Najprej shrani lokalno šifrirano demo dokazilo.");
   const meta=syncMeta(companyId);
   const version=Number.isSafeInteger(meta.ackVersion)&&meta.ackVersion>=0?meta.ackVersion:0;
   const result=await queueEncryptedDemoProof(envelope,companyId,version,password);
   setPassword("");
   setQueued(result);setSyncState("ready");
   setSyncMessage("Demo šifrirana kopija je v trajni lokalni vrsti. Nič ni poslano.");
 });
 const exportQueue=()=>perform(async()=>{
   const current=await readDemoOutbox(companyId);
   if(!current)throw new Error("Vrsta je prazna.");
   if(current.state!==SYNC_STATE.queued)
     throw new Error("Prenos dovoljuje samo čakajoč šifrirani sintetični dogodek.");
   if(password.length<12)throw new Error("Za varen izvoz vnesi lokalno testno frazo.");
   const portable=await packPortableDemoOutbox(current,companyId,password);
   download(portable,current.documentId+"-encrypted-demo-queue-portable.json","application/json");
   setPassword("");
   setSyncMessage("Izvožen je šifriran in HMAC-overjen paket v2. Fraza ni shranjena ali poslana.");
 });
 const importQueue=()=>perform(async()=>{
   if(await readDemoOutbox(companyId))
     throw new Error("Lokalna vrsta ni prazna. Obstoječega dogodka ni dovoljeno prepisati.");
   const input=window.document.createElement("input");
   input.type="file";input.accept=".json,application/json";
   const file=await new Promise(resolve=>{
     input.onchange=()=>resolve(input.files?.[0]??null);
     input.oncancel=()=>resolve(null);
     input.click();
   });
   if(!file)return;
   if(file.size>302000)throw new Error("Prenosni sintetični paket je prevelik.");
   if(password.length<12)throw new Error("Za varen uvoz vnesi lokalno testno frazo.");
   const record=await unpackPortableDemoOutbox(await file.text(),companyId,password);
   const imported=await importEncryptedDemoPending(record,companyId,password);
   setQueued(imported);setSyncState("ready");setPassword("");
   setSyncMessage("Uvoz v2: HMAC in AES-GCM dokazilo sta preverjena; UUID ohranjen. Ni bil poslan.");
 });
 const reviewConflict=()=>perform(async()=>{
   if(!syncEnabled||!online)
     throw new Error("Pregled zahteva izključno lokalno prijavljeno testno povezavo.");
   const current=await readDemoOutbox(companyId);
   if(!current||current.state!==SYNC_STATE.conflict)
     throw new Error("Ni lokalnega konfliktnega dogodka za pregled.");
   // Strictly a GET. The original UUID and encrypted data are never sent again.
   await decryptDemoProof(current.envelope,companyId,password);
   const remote=await createSyntheticSyncClient().latest(companyId);
   const verified=reviewIdenticalDemoConflict(current,companyId,remote);
   await updateDemoOutbox(verified,companyId,password);
   setPassword("");
   setQueued(verified);setSyncVersion(verified.serverVersion);
   setSyncState("reviewed");
   setSyncMessage("Šifrirani kopiji sta identični pri isti strežniški različici. "+
     "To NI potrditev dostave UUID in nič ni bilo prepisano ali poslano.");
 });
 const resolveConflict=()=>perform(async()=>{
   if(!syncEnabled||!online)throw new Error("Potrebna je lokalna testna povezava.");
   const format=proof=>JSON.stringify(proof.signer)+" · "+proof.signedAt+"\nSHA256 "+proof.evidenceSha256;
   const next=await requeueReviewedConflict(queued,companyId,password,createSyntheticSyncClient(),
    ({local,server,documentId,version})=>window.confirm(
     documentId+" · podjetje "+companyId+"\nLokalno: "+format(local)+
     "\nStrežnik v"+version+": "+format(server)+
     "\nPripravim lokalno dokazilo kot novo različico? Obe šifrirani kopiji ostaneta v lokalni zgodovini. Pošiljanje je ločeno."));
   setPassword("");
   if(!next){setSyncMessage("Pregled preklican. Konflikt ostaja odprt.");return;}
   setQueued(next);setSyncVersion(next.expectedVersion);setSyncState("ready");
   setSyncMessage("Lokalna različica je v vrsti z novim UUID. Ni še poslana.");
 });
 const removeQueue=()=>perform(async()=>{
   const current=await readDemoOutbox(companyId);
   if(!current)return;
   if(!window.confirm("Odstranim samo šifrirani dogodek iz vrste? Lokalna kopija ostane."))return;
   await discardDemoOutbox(companyId,current.clientEventId,password);
   setPassword("");
   setQueued(null);setSyncState("local-only");
   setSyncMessage("Dogodek je odstranjen iz vrste. Šifrirana lokalna kopija ostaja.");
 });
 const checkRemote=()=>perform(async()=>{
   if(!syncEnabled)throw new Error("Testna sinhronizacija je izključena.");
   const result=await createSyntheticSyncClient().latest(companyId);
   if(result.company_id!==companyId||result.document_id!==document.id)
     throw new Error("Strežniški odgovor ne pripada izbranemu podjetju.");
   setSyncVersion(result.version);
   const pending=await readDemoOutbox(companyId);
   if(pending){
     setQueued(pending);
     setSyncState(pending.state===SYNC_STATE.conflict?"conflict":
       pending.state===SYNC_STATE.matched?"reviewed":
       pending.state===SYNC_STATE.acknowledged?"synced":"ready");
     setSyncMessage("Vrsta: "+pending.state+"; strežniška verzija "+result.version+
       ". Ponovni prenos zahteva izrecni klik; brez prepisovanja.");
     return;
   }
   const local=await readEncryptedDemoProof(companyId);
   const meta=syncMeta(companyId);
   const decision=planSyntheticUpload({
     remoteVersion:result.version,ackVersion:meta.ackVersion,
     localEnvelope:local,remoteEnvelope:result.envelope
   });
   setSyncState(decision.state==="conflict"?"conflict":
     decision.state==="already-synced"?"synced":decision.state==="ready"?"ready":"local-only");
   setSyncMessage("Testni strežnik: verzija "+result.version+
     (decision.state==="conflict"?" · konflikt; brez samodejnega prepisovanja.":" · preverjeno."));
 });
 const pushEncrypted=()=>perform(async()=>{
   if(!syncEnabled||!online)throw new Error("Testna sinhronizacija ni omogočena.");
   const pending=await readDemoOutbox(companyId);
   if(!pending||pending.state!==SYNC_STATE.queued)
     throw new Error("Najprej izrecno uvrsti šifriran demo v vrsto.");
   // No GET before POST: preserves original UUID when an acknowledgment is lost.
   const next=await transmitAuthenticatedDemoOutbox(pending,companyId,password,createSyntheticSyncClient());
   await updateDemoOutbox(next,companyId,password);
   setPassword("");
   setQueued(next);setSyncVersion(next.serverVersion);
   if(next.state===SYNC_STATE.conflict){
     setSyncState("conflict");
     setSyncMessage("Konflikt! Strežniška verzija "+next.serverVersion+
       ". Lokalni šifrirani dogodek ostane nespremenjen; ročno ga izvozi ali odstrani.");
   }else{
     localStorage.setItem(syncMetaKey(companyId),JSON.stringify({ackVersion:next.serverVersion}));
     setSyncState("synced");
     setSyncMessage("Ročno potrjen sintetični dogodek. UUID in šifrirana ovojnica ostaneta v vrsti.");
   }
 });
 const linkReviewed=()=>perform(async()=>{
   if(!syncEnabled||!online||!reviewed)throw new Error("Najprej potrdi količine in preveri povezavo.");
   const record=await readDemoOutbox(companyId);
   if(!record||record.clientEventId!==queued?.clientEventId)throw new Error("Vrsta se je spremenila.");
   const signed=await decryptDemoProof(record.envelope,companyId,password);
   setPassword("");
   const result=await createSyntheticSyncClient().linkDelivery(companyId,record,reviewed,async binding=>{
     if(!window.confirm("Podjetje "+companyId+" · "+binding.document_id+" → "+binding.delivery_number+
       "\nKoličine: "+binding.quantities.map((q,i)=>q+" "+reviewed.units[i]).join(", ")+" · različica "+binding.version+
       "\nDokazilo: "+signed.evidenceSha256+"\nPovežem pregledano dokazilo brez knjiženja?"))return false;
     const current=await readDemoOutbox(companyId);
     if(JSON.stringify(current)!==JSON.stringify(record))throw new Error("Vrsta se je med pregledom spremenila.");
     return true;
   });
   setSyncMessage(result?(result.already_linked?"Že povezano z ":"Dokazilo povezano z ")+result.delivery_number+
    ". Brez knjiženja ali pravne potrditve.":"Povezava preklicana.");
 });
 const retrieveEncrypted=()=>perform(async()=>{
   if(!syncEnabled||password.length<12)throw new Error("Vnesi lokalno testno geslo.");
   if(await readDemoOutbox(companyId))
    throw new Error("Pred obnovo najprej razreši ali odstrani obstoječi dogodek iz vrste.");
   const latest=await createSyntheticSyncClient().latest(companyId);
   if(!latest.envelope)throw new Error("Testni strežnik nima kopije za izbranega uporabnika.");
   // First authenticate/decrypt fully; on failure leave local vault untouched.
   const decoded=await decryptDemoProof(latest.envelope,companyId,password);
   const existing=await readEncryptedDemoProof(companyId);
   if(existing&&!window.confirm(
     "Lokalna šifrirana kopija obstaja. Jo izrecno zamenjam s preverjeno testno strežniško različico?"
   )){setSyncState("conflict");setSyncMessage("Obstoječa lokalna kopija je ohranjena.");return;}
   await storeEncryptedDemoProof(latest.envelope,companyId,password);
   const hash=await hashEnvelope(latest.envelope);
   localStorage.setItem(syncMetaKey(companyId),JSON.stringify({
     hash,ackVersion:latest.version
   }));
   setHasLocalCopy(true);setProof(decoded);setPdfBundle(null);
   setSigner(decoded.signer);setSignature(decoded.signatureDataUrl);
   setConsent(true);setPassword("");setSyncState("synced");
   setSyncVersion(latest.version);
   setSyncMessage("Testna šifrirana kopija je obnovljena in lokalno preverjena. Brez avtomatskega prepisovanja.");
 });
 const openPrint=()=>perform(async()=>{
  if(!proof)throw new Error("Najprej preveri sintetično dokazilo.");
  setPrintable(await makePrintableDelivery(proof,companyId));
  setStatus("Pripravljen je lokalni predogled za tisk. To ni elektronsko podpisan PDF.");
 });
 const pdf=()=>perform(async()=>{
  if(!proof)throw new Error("Najprej preveri dokazilo.");
  const bytes=await createDemoDeliveryPdf(proof,companyId);
  const manifest=await createUnsignedPdfManifest(proof,bytes,companyId);
  await verifyUnsignedPdfManifest(manifest,bytes,proof,companyId);
  setPdfBundle({bytes,manifest,companyId,evidenceSha256:proof.evidenceSha256});
  download(bytes,proof.documentId+"-sinteticno-nepodpisan.pdf","application/pdf");
  setStatus("DEMO PDF je lokalno ustvarjen in SHA-256 preverjen. Pripravi lahko njegov manifest; PDF ni digitalno podpisan.");
 });
 const exportManifest=()=>perform(async()=>{
  if(!proof||!pdfBundle||pdfBundle.companyId!==companyId||
    pdfBundle.evidenceSha256!==proof.evidenceSha256)
   throw new Error("Najprej prenesi izvirni PDF trenutne sintetične dobavnice.");
  const check=await verifyUnsignedPdfManifest(
   pdfBundle.manifest,pdfBundle.bytes,proof,companyId
  );
  if(!check.valid)throw new Error("PDF ne ustreza manifestu.");
  download(JSON.stringify(pdfBundle.manifest,null,2),
   proof.documentId+"-sha256-manifest.json","application/json");
  setStatus("Manifest je izvožen za točno ta lokalni PDF. Potrjuje celovitost SHA-256, ne pa kvalificiranega podpisa.");
 });
 const json=()=>perform(async()=>{
  if(!proof)throw new Error("Najprej preveri dokazilo.");
  download(JSON.stringify(proof,null,2),proof.documentId+"-demo-dokazilo.json","application/json");
 });
 const runDeviceDiagnostic=async()=>{
  if(deviceBusy)return;
  setDeviceBusy(true);setDeviceNotice("");setDeviceReport(null);
  try{
   const report=validateFieldDiagnostic(await diagnoseFieldDevice());
   setDeviceReport(report);
   setDeviceNotice(report.outcome==="fail"
    ?"Na napravi so napake. Ne uporabljaj je za testni prenos, dokler niso odpravljene."
    :report.outcome==="review"
    ?"Preveri opozorila in izvedi fizični preizkus offline prenosa."
    :"Osnovne lokalne zmožnosti so preverjene. To ni varnostna odobritev.");
  }catch{
   setDeviceNotice("Diagnostike na tej napravi ni bilo mogoče zaključiti.");
  }finally{setDeviceBusy(false)}
 };
 const exportDeviceDiagnostic=()=>{
  if(!deviceReport)return;
  try{
   const safe=validateFieldDiagnostic(deviceReport);
   download(JSON.stringify(safe,null,2),
    "finai-sinteticna-diagnostika-naprave.json","application/json");
  }catch{setDeviceNotice("Neveljavno lokalno diagnostično poročilo.");}
 };
 const installApp=async()=>{
  if(!install)return;
  await install.prompt();setInstall(null);
 };
 return <main className="fieldDemo"><style>{css}</style><div className="shell">
  <div className="pill">FinAI · terenski mobilni prototip · samo sintetični podatki</div>
  <h1>Dobavnica na terenu</h1>
  <p>Podpis, šifrirana lokalna hramba in PDF brez strežniškega prenosa. Po prvi uspešni namestitvi in predpomnjenju se sintetični terenski zaslon lahko zažene tudi brez omrežja.</p>
  <p className="small">Na iPhonu lahko namestiš prek Safari → Deli → Dodaj na domači zaslon. Na Androidu uporabi možnost namestitve v brskalniku, če je na voljo.</p>
  <div className="row">
   {install&&<button type="button" onClick={installApp}>Namesti mobilno aplikacijo</button>}
   <div className="pill" role="status" aria-label="Stanje omrežja">Omrežje: {online?"naprava poroča povezavo":"naprava je brez povezave"}</div>
  </div>
  <section className="card">
   <h2>1. Izberi podjetje in preveri dobavnico</h2>
   <label htmlFor="field-company">Podjetje</label>
   <select id="field-company" disabled={busy} value={companyId} onChange={e=>changeCompany(Number(e.target.value))}>
    {companyOptions.map(id=><option value={id} key={id}>Sintetično podjetje {id}</option>)}
   </select>
   <p><b>{document.id}</b> · {document.recipient}</p>
   <ul className="items">{document.lines.map((line,i)=>
    <li key={i}>{line.description}: {line.quantity} {line.unit}</li>)}</ul>
   <DemoQuantityReview key={"ocr-"+companyId+"-"+lockEpoch} onReview={setReviewed} busy={busy} companyId={companyId}/>
  </section>
  <section className="card">
   <h2>2. Prejemnik in podpis</h2>
   <label htmlFor="field-signer">Ime podpisnika (testni podatki)</label>
   <input id="field-signer" value={signer} maxLength={120} disabled={Boolean(proof)||busy}
    onChange={e=>setSigner(e.target.value)}/>
   {proof?<img src={proof.signatureDataUrl} alt="Slika sintetičnega podpisa"
    style={{height:175,width:"100%",objectFit:"contain",background:"#fff",borderRadius:10}}/>:
    <DrawSignature key={companyId+":"+lockEpoch} onChange={setSignature} locked={Boolean(proof)||busy}/>}
   <label className="check"><input type="checkbox" checked={consent} disabled={Boolean(proof)||busy}
    onChange={e=>setConsent(e.target.checked)}/>
    Potrjujem, da sem pregledal navedeno sintetično dobavnico.</label>
   <div className="row">
    <button type="button" onClick={finalize}
     disabled={busy||Boolean(proof)||!signature||!consent}>Zaključi demo prevzem</button>
    {proof&&<button className="secondary" type="button" disabled={busy} onClick={()=>{
     setProof(null);setPrintable(null);setSignature("");setConsent(false);setStatus("");setPdfBundle(null);
    }}>Nov lokalni podpis</button>}
   </div>
   {proof&&<p className="small">SHA-256 dokazila: {proof.evidenceSha256}</p>}
  </section>
  <section className="card">
   <h2>3. Šifrirana kopija in PDF</h2>
   <p className="small">Geslo se uporablja samo za šifriranje/dešifriranje na tej napravi in se ne shranjuje. Za demonstracijsko kopijo uporabi testno geslo (12+ znakov), ne svojega običajnega gesla.</p>
   <label htmlFor="field-pass">Lokalno testno geslo</label>
   <input id="field-pass" type="password" value={password} maxLength={128}
    autoComplete="new-password" onChange={e=>setPassword(e.target.value)}/>
   <button type="button" className="secondary" disabled={busy} onClick={lockLocal}>Zakleni lokalni pogled</button>
   <p className="small">{hasLocalCopy?"Šifrirana kopija obstaja na tej napravi.":"Za izbrano podjetje še ni šifrirane kopije."}</p>
   <div className="row">
    <button type="button" disabled={!proof||password.length<12||busy} onClick={save}>Shrani šifrirano</button>
    <button className="secondary" type="button" disabled={!hasLocalCopy||password.length<12||busy} onClick={restore}>Obnovi z geslom</button>
    <button className="secondary" type="button" disabled={!hasLocalCopy||busy||password.length<12} onClick={remove}>Izbriši kopijo</button>
   </div>
   <div className="row">
    <button className="secondary" type="button" disabled={!proof||busy} onClick={pdf}>Prenesi demo PDF</button>
    <button className="secondary" type="button" disabled={!proof||busy} onClick={openPrint}>Predogled za tisk</button>
    <button className="secondary" type="button" disabled={!proof||busy} onClick={json}>Izvozi dokazilo JSON</button>
     <button className="secondary" type="button" disabled={!pdfBundle||busy} onClick={exportManifest}>
      Izvozi SHA-256 manifest PDF
     </button>
   </div>
   {status&&<p className="message" role="status">{status}</p>}
  </section>
  <DeliveryPrintPreview printable={printable} onClose={()=>setPrintable(null)}/>
  <section className="card" aria-label="Ročna testna sinhronizacija">
   <h2>4. Sinhronizacija naprav (razvojni preizkus)</h2>
   <p className="small">Šifrirano demo dokazilo lahko uvrstiš v lokalno vrsto brez omrežja. Uvrstitev, odstranjevanje, prenos in spremembe šifriranega dogodka zahtevajo lokalno testno frazo. Prenosna datoteka v2 pred izvozom in uvozom zahteva lokalno testno frazo, preveri HMAC celotnega dogodka in AES-GCM dokazilo. Stari paket v1 je zavrnjen. Pošiljanje je izključno ročno in na javnem gostovanju varnostno izključeno.</p>
   <p className="small">Vključi se samo na lokalnem razvojno prijavljenem FinAI strežniku.
     Ni samodejnega pošiljanja, produkcijske sinhronizacije ali prenosa na javni račun.
     Druga naprava potrebuje prijavo istega uporabnika in isto lokalno testno geslo.</p>
   <p className="small" role="status">Stanje: {syncState==="conflict"?"konflikt – potreben pregled":
     syncState==="synced"?"testno poslano / obnovljeno":
     syncState==="reviewed"?"ujemanje šifriranih kopij preverjeno, brez strežniške potrditve":
     syncState==="ready"?"pripravljeno za ročni prenos":"samo lokalno"}.
     {syncVersion!==null?" Strežniška različica: "+syncVersion+"." : ""}</p>
   <div className="row">
    <button type="button" className="secondary" disabled={!hasLocalCopy||busy||Boolean(queued)||password.length<12} onClick={queueProof}>Uvrsti šifriran demo v vrsto</button>
    <button type="button" className="secondary" disabled={!queued||busy||password.length<12||queued.state!==SYNC_STATE.queued} onClick={exportQueue}>Izvozi šifrirano vrsto</button>
    <button type="button" className="secondary" disabled={Boolean(queued)||busy||password.length<12} onClick={importQueue}>Uvozi šifrirano vrsto</button>
    <button type="button" className="secondary" disabled={!queued||busy||password.length<12} onClick={removeQueue}>Odstrani iz vrste</button>
    <button type="button" className="secondary"
     disabled={!syncEnabled||!online||busy||queued?.state!==SYNC_STATE.conflict||password.length<12}
     onClick={reviewConflict}>Ročno preveri ujemanje konflikta</button>
    <button type="button" disabled={!syncEnabled||!online||busy||queued?.state!==SYNC_STATE.conflict||password.length<12}
     onClick={resolveConflict}>Primerjaj dokazili in izberi lokalno različico</button>
   </div>
   <p className="small" role="status" aria-label="Lokalna sinhronizacijska vrsta">Lokalna vrsta: {queued?queued.state+" · UUID "+queued.clientEventId:"prazna"}.</p>
   <div className="row">
    <button type="button" className="secondary" disabled={!syncEnabled||busy||!online}
      onClick={checkRemote}>Preveri testno različico</button>
    <button type="button" className="secondary" disabled={!syncEnabled||busy||!online||queued?.state!==SYNC_STATE.queued||password.length<12}
      onClick={pushEncrypted}>Ročno pošlji šifriran demo</button>
    <button type="button" className="secondary" disabled={!syncEnabled||busy||!online||password.length<12||Boolean(queued)}
      onClick={retrieveEncrypted}>Ročno obnovi iz testnega API-ja</button>
   </div>
   {syncEnabled&&queued?.state===SYNC_STATE.acknowledged&&<div>
    <p>Za povezavo z izdano QA dobavnico potrdi količine in vnesi geslo shranjenega dogodka. Potrebuješ omogočen terenski modul.</p>
    <button type="button" disabled={!reviewed||busy||!online||password.length<12} onClick={linkReviewed}>Preglej povezavo z izdano dobavnico</button>
   </div>}
   {!syncEnabled&&<p className="small">Sinhronizacija je varnostno izključena.
     Na javnem predogledu se dokumenti nikamor ne pošiljajo.</p>}
   {syncMessage&&<p className="message" role="status">{syncMessage}</p>}
  </section>
  <FieldGuide key={"help-"+companyId+"-"+lockEpoch} companyId={companyId} queued={queued} proof={proof} reviewed={reviewed} online={online} enabled={syncEnabled}/>
  {syncEnabled&&<FieldJournal key={"journal-"+companyId+"-"+lockEpoch} companyId={companyId} busy={busy} online={online} perform={perform}/>}
  {syncEnabled&&<FieldModules key={"modules-"+companyId+"-"+lockEpoch} companyId={companyId} online={online} busy={busy} perform={perform}/>}
  <section className="card" aria-label="Diagnostika mobilne naprave">
   <h2>5. Diagnostika mobilne naprave</h2>
   <p className="small">Preveri, ali brskalnik omogoča lokalno šifriranje,
    začasni test IndexedDB, offline predpomnilnik in Service Worker.
    Test uporabi samo sintetične podatke, ne prebere vsebine dobavnice in
    ne pošilja ničesar na strežnik.</p>
   <div className="row">
    <button type="button" className="secondary" disabled={deviceBusy}
     onClick={runDeviceDiagnostic}>
     {deviceBusy?"Preverjanje naprave …":"Preveri pripravljenost naprave"}
    </button>
    <button type="button" className="secondary" disabled={!deviceReport||deviceBusy}
     onClick={exportDeviceDiagnostic}>Izvozi poročilo naprave</button>
   </div>
   {deviceReport&&<div role="region" aria-label="Rezultati diagnostike">
    <p className="small"><b>Rezultat: {deviceReport.outcome==="pass"
     ?"osnovne preveritve uspešne":deviceReport.outcome==="review"
     ?"potreben dodatni pregled":"ugotovljene napake"}</b>.
     To ni produkcijska varnostna potrditev.</p>
    <ul className="items">{deviceReport.checks.map(item=>
     <li key={item.code}><b>{item.label}: {item.state==="pass"?"OK":
      item.state==="fail"?"NAPAKA":item.state==="warn"?"PREVERI":"INFO"}</b>
      {" — "+item.note}</li>
    )}</ul>
   </div>}
   {deviceNotice&&<p role="status" className="small">{deviceNotice}</p>}
   <p className="small">Za pravi mobilni QA nadaljuj na drugi napravi:
    izvozi sintetični paket v2, na drugi napravi najprej poskusi napačno
    frazo in drugo podjetje, nato uvozi s pravilno frazo ter preveri UUID
    po izklopu omrežja in ponovnem odprtju aplikacije. Diagnostično
    poročilo ne vsebuje podpisov, lokalnih gesel ali identifikatorjev dokazil.</p>
  </section>
  <PaidWork key={"work-"+companyId+"-"+lockEpoch} company={companyId} proof={proof}/>
  <OfflinePurchaseReview/>
        <OfflineAdvanceReview/>
        <OfflineProductionReview/>
  <BusinessBriefCompact key={companyId} companyId={companyId} mode="mobile"/>
  <p className="small">Ni dejanskega prevzema, kvalificiranega podpisa, avtomatske sinhronizacije, bančnih ali računovodskih knjižb. Brskalnik lahko lokalne podatke izbriše; to ni produkcijska hramba.</p>
  <Link href="/">Nazaj v FinAI</Link>
 </div></main>;
}
