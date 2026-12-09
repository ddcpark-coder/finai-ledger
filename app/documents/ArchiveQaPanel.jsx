"use client";
import {useEffect,useRef,useState} from "react";
import {archiveQaAvailable,archiveKinds,createArchiveQaClient} from "./archiveQaClient.mjs";
export default function ArchiveQaPanel({companyId}){
 const [enabled,setEnabled]=useState(false),[kind,setKind]=useState("purchase_order"),[id,setId]=useState(""),[result,setResult]=useState(null),[notice,setNotice]=useState(""),[busy,setBusy]=useState(false);
 const mounted=useRef(false),pending=useRef(false);
 useEffect(()=>{mounted.current=true;setEnabled(archiveQaAvailable());return()=>{mounted.current=false}},[]);
 const clear=()=>{setResult(null);setNotice("")};
 const run=async(action)=>{
  if(pending.current||!enabled)return;
  pending.current=true;setBusy(true);setNotice("");const previous=result;setResult(null);
  try{
   const api=createArchiveQaClient(),args=[Number(companyId),kind,Number(id)];
   if(["workflow","prepare","approve"].includes(action)){
    const next=action==="workflow"?await api.workflow(Number(companyId),Number(id)):await api.confirmWorkflow(Number(companyId),Number(id),action,previous);
    if(mounted.current)setResult(next);
   }else if(action==="download"){
    const bytes=await api.pdf(...args,previous);
    if(mounted.current){
     const url=URL.createObjectURL(new Blob([bytes],{type:"application/pdf"}));
     const a=document.createElement("a");a.href=url;a.download=previous.name;a.click();setTimeout(()=>URL.revokeObjectURL(url),1000);
     setResult(previous);
    }
   }else{
    const next=action==="confirm"?await api.confirm(...args,previous):await api.preview(...args);
    if(mounted.current)setResult(next);
   }
  }catch(e){if(mounted.current)setNotice(e.message+" Brez samodejnega ponavljanja.")}
  finally{pending.current=false;if(mounted.current)setBusy(false)}
 };
 if(!enabled)return null;
 const field={width:"100%",padding:9,background:"var(--bg2)",color:"var(--text)",border:"1px solid var(--line)",borderRadius:8};
 return <section style={{padding:16,marginTop:12,border:"1px solid var(--line)",borderRadius:12}}>
  <h3>Izvorno vezan arhiv · lokalni QA</h3><p style={{fontSize:12,color:"var(--muted)"}}>Samo namenski sintetični zapisi. Kontrolni PDF ni pravno veljaven poslovni dokument. Ni pošiljanja ali knjiženja.</p>
  <div style={{display:"grid",gridTemplateColumns:"repeat(auto-fit,minmax(150px,1fr))",gap:10}}>
   <label>Vrsta dokazila<select style={field} disabled={busy} value={kind} onChange={e=>{setKind(e.target.value);clear()}}>{Object.entries(archiveKinds).map(([k,v])=><option key={k} value={k}>{v}</option>)}</select></label>
   <label>ID vira (pri korekciji ID dogodka načrta)<input style={field} type="number" min="1" step="1" value={id} disabled={busy} onChange={e=>{setId(e.target.value);clear()}}/></label>
  </div>
  <button type="button" className="secondary" disabled={busy||!Number.isSafeInteger(Number(id))||Number(id)<1} onClick={()=>run("preview")}>Preveri dokazilo</button>
  {kind==="adjustment_document"&&<button type="button" className="secondary" disabled={busy||!Number.isSafeInteger(Number(id))||Number(id)<1} onClick={()=>run("workflow")}>Preglej potek odobritve</button>}
  {result?.evidence&&<div role="status" style={{marginTop:12}}>
   <strong>{{advance:"Avans",credit:"Dobropis",return:"Vračilo"}[result.kind]} · {{awaiting_journal:"Čaka na pripravo",draft_prepared:"Pripravljena temeljnica",matched_synthetic_journal:"Preverjena sintetična knjižba"}[result.evidence.status]}</strong>
   <p>{result.requiresApproval?(result.approved?"Odobreno":"Zahtevana neodvisna odobritev"):"Neposredni režim"} · politika v{result.policy.version}</p>
   <p>Kontrolni znesek: {(result.evidence.amountCents/100).toLocaleString("sl-SI",{style:"currency",currency:"EUR"})}</p>
   <div style={{overflowX:"auto"}}><table style={{width:"100%",fontSize:12,textAlign:"left"}}><thead><tr><th>Vrsta konta</th><th>Debet (EUR)</th><th>Kredit (EUR)</th></tr></thead><tbody>{result.evidence.expectedLines.map(l=><tr key={l.accountType}><td>{l.accountType}</td><td>{(l.debitCents/100).toFixed(2)}</td><td>{(l.creditCents/100).toFixed(2)}</td></tr>)}</tbody></table></div>
   {result.evidence.status==="awaiting_journal"&&<button type="button" className="primary" disabled={busy} onClick={()=>run("prepare")}>Potrdi pripravo osnutka temeljnice</button>}
   {result.evidence.status==="draft_prepared"&&result.requiresApproval&&!result.approved&&<button type="button" className="primary" disabled={busy} onClick={()=>run("approve")}>Odobri prikazani osnutek</button>}
   <p style={{fontSize:12,color:"var(--muted)"}}>Knjiženje in plačilo nista dostopna prek tega prikaza. Potrebne so ustrezne pravice.</p>
  </div>}
  {result&&!result.evidence&&<div role="status" style={{marginTop:12}}>
   <p>{result.archiveId===null?"Pripravljeno za arhiv":"Arhiv #"+result.archiveId} · {result.sizeBytes} B</p>
   <p style={{overflowWrap:"anywhere",fontSize:11}}>SHA256: {result.sha256}</p>
   {result.archiveId===null?<button type="button" className="primary" disabled={busy} onClick={()=>run("confirm")}>Potrdi šifrirani arhiv</button>:<button type="button" className="secondary" disabled={busy} onClick={()=>run("download")}>Prenesi preverjeni QA PDF</button>}
  </div>}{notice&&<p role="alert">{notice}</p>}
 </section>;
}
