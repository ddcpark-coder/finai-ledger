"use client";
import {useEffect,useRef,useState} from "react";
import {fetchDeliveryScreenEvidence,recordDeliveryScreenEvidence} from "../lib/authGateway";
import {validDocument,validStrokes,verifyScreenEvidence,buildScreenEvidencePdf} from "../lib/screenDeliveryEvidence.mjs";

export default function DeliveryScreenEvidence({companyId,deliveryId}){
 const [document,setDocument]=useState(null),[evidence,setEvidence]=useState(null),[strokes,setStrokes]=useState([]);
 const [confirmed,setConfirmed]=useState(false),[busy,setBusy]=useState(false),[message,setMessage]=useState("");
 const drawing=useRef([]),pointer=useRef(null),generation=useRef(0),locked=useRef(false);
 const run=async fn=>{
  if(locked.current)return;
  locked.current=true;setBusy(true);setMessage("");
  const id=++generation.current,valid=()=>generation.current===id;
  try{await fn(valid);}
  catch{if(valid()){setDocument(null);setEvidence(null);setConfirmed(false);setMessage("Preverjanje ni uspelo. Osveži dokazilo pred ponovnim dejanjem.");}}
  finally{if(valid()){locked.current=false;setBusy(false);}}
 };
 const accept=async(r,valid,required=false)=>{
  const d=r?.data;
  if(!valid())return;
  if(d?.companyId!==companyId||d.deliveryId!==deliveryId||d.syntheticOnly!==true||d.receiptSigned!==false||d.qualified!==false||
   !validDocument(d.document,companyId,deliveryId)||(d.evidence!==null&&!await verifyScreenEvidence(d.evidence,d.document))||
   (required&&!d.evidence))throw Error("Invalid evidence");
  if(!valid())return;
  setDocument(d.document);setEvidence(d.evidence);setConfirmed(false);drawing.current=[];setStrokes([]);
 };
 const load=()=>run(async valid=>accept(await fetchDeliveryScreenEvidence(companyId,deliveryId),valid));
 useEffect(()=>{load();return()=>{generation.current++;locked.current=false;pointer.current=null;};},[companyId,deliveryId]);
 const point=e=>{
  const r=e.currentTarget.getBoundingClientRect();
  const c=x=>Math.max(0,Math.min(1000,Math.round(x)));
  return [c((e.clientX-r.left)*1000/r.width),c((e.clientY-r.top)*1000/r.height)];
 };
 const sync=()=>setStrokes(drawing.current.map(s=>s.map(p=>[...p])));
 const down=e=>{
  if(busy||evidence||!document||pointer.current!==null||drawing.current.length>=16||
   drawing.current.reduce((n,s)=>n+s.length,0)>=510)return;
  e.preventDefault();e.currentTarget.setPointerCapture(e.pointerId);pointer.current=e.pointerId;
  drawing.current.push([point(e)]);setConfirmed(false);sync();
 };
 const move=e=>{
  if(pointer.current!==e.pointerId||busy||evidence)return;
  if(drawing.current.reduce((n,s)=>n+s.length,0)>=512)return;
  const s=drawing.current.at(-1),p=point(e),q=s.at(-1);
  if(Math.abs(p[0]-q[0])+Math.abs(p[1]-q[1])>=4){s.push(p);sync();}
 };
 const up=e=>{
  if(pointer.current!==e.pointerId)return;
  pointer.current=null;
  if(drawing.current.at(-1)?.length<2)drawing.current.pop();
  sync();
 };
 const clear=()=>{pointer.current=null;drawing.current=[];setStrokes([]);setConfirmed(false);};
 const sample=()=>{drawing.current=[[[100,700],[350,200],[600,700],[850,200]]];setConfirmed(false);sync();};
 const save=()=>run(async valid=>{
  if(!confirmed||pointer.current!==null||!document||!validStrokes(strokes))throw Error("Invalid mark");
  await accept(await recordDeliveryScreenEvidence(companyId,deliveryId,document.sourceFingerprint,strokes),valid,true);
  if(valid())setMessage("Testni znak je zabeležen. Dejanski prevzem ni potrjen.");
 });
 const exportPdf=()=>run(async valid=>{
  const bytes=await buildScreenEvidencePdf(evidence,document);
  if(!valid())return;
  const url=URL.createObjectURL(new Blob([bytes],{type:"application/pdf"}));
  const a=window.document.createElement("a");a.href=url;a.download=document.number+"-TESTNI-VZOREC.pdf";
  try{a.click();}finally{setTimeout(()=>URL.revokeObjectURL(url),1000);}
  setMessage("Pripravljen nepodpisan testni PDF.");
 });
 return <section aria-label="Testni zajem na zaslonu" style={{border:"1px solid currentColor",borderRadius:10,padding:12,marginTop:12}}>
  <h4>Mobilni zajem testnega znaka</h4>
  <p>Samo sintetični preizkus. Ne vnašaj imena ali resničnega podpisa. To ni potrditev prevzema.</p>
  <button type="button" disabled={busy} onClick={load}>Osveži dokazilo</button>
  {document&&<><p>{document.number} · {document.date} · {document.quantities.length} postavk</p>
   <ol>{document.quantities.map((q,i)=><li key={i}>{q} {document.units?.[i]??"kos"}</li>)}</ol>
   <svg viewBox="0 0 1000 1000" preserveAspectRatio="none" role="img" aria-label="Testni znak na zaslonu"
    style={{width:"100%",height:150,background:"#fff",color:"#172e55",border:"1px solid #718096",borderRadius:6,touchAction:"none",display:"block"}}
    onPointerDown={down} onPointerMove={move} onPointerUp={up} onPointerCancel={up} onLostPointerCapture={up}>
    {(evidence?.strokes??strokes).map((s,i)=><polyline key={i} points={s.map(p=>p.join(",")).join(" ")} fill="none" stroke="currentColor" strokeWidth="8" strokeLinecap="round" strokeLinejoin="round"/>)}
   </svg>
   {!evidence?<><button type="button" disabled={busy} onClick={clear}>Počisti</button>
    <button type="button" disabled={busy} onClick={sample}>Vstavi vzorčni znak</button>
    <label><input type="checkbox" checked={confirmed} disabled={busy} onChange={e=>setConfirmed(e.target.checked)}/> Potrjujem, da gre samo za sintetični testni znak.</label>
    <button type="button" className="primary" disabled={busy||!confirmed||!validStrokes(strokes)} onClick={save}>Potrdi testni zajem</button></>:
    <><p style={{overflowWrap:"anywhere"}}>SHA-256 dokazila: {evidence.evidenceSha256}</p><button type="button" disabled={busy} onClick={exportPdf}>Prenesi testni PDF</button></>}
  </>}
  <p aria-live="polite">{busy?"Preverjam …":message}</p>
 </section>;
}
