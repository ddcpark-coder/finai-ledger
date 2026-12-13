"use client";
import {useEffect,useRef,useState} from "react";
import {archiveQaAvailable,archiveKinds,createArchiveQaClient} from "./archiveQaClient.mjs";
export default function ArchiveQaPanel({companyId}){
 const [enabled,setEnabled]=useState(false),[kind,setKind]=useState("purchase_order"),[id,setId]=useState(""),[result,setResult]=useState(null),[notice,setNotice]=useState(""),[busy,setBusy]=useState(false);
 const [itemId,setItemId]=useState(""),[reversalDate,setReversalDate]=useState("");
 const [bankId,setBankId]=useState(""),[bankReference,setBankReference]=useState("");
 const [taxPeriod,setTaxPeriod]=useState("");
 const [productionRef,setProductionRef]=useState(""),[productionEvidence,setProductionEvidence]=useState(null);
 useEffect(()=>{setProductionEvidence(null)},[companyId]);
 const mounted=useRef(false),pending=useRef(false);
 useEffect(()=>{mounted.current=true;setEnabled(archiveQaAvailable());return()=>{mounted.current=false}},[]);
 const clear=()=>{setResult(null);setNotice("")};
 const run=async(action)=>{
  if(pending.current||!enabled)return;
  pending.current=true;setBusy(true);setNotice("");const previous=result;setResult(null);
  try{
   const api=createArchiveQaClient(),args=[Number(companyId),kind,Number(id)];
   if(action==="productionLedger"){
    setProductionEvidence(null);
    const next=await api.productionLedger(Number(companyId),productionRef);
    if(mounted.current)setProductionEvidence(next);
   }else if(["stockReturn","approveReturn","applyReturn"].includes(action)){
    const args=[Number(companyId),Number(id)];
    const next=action==="stockReturn"?await api.stockReturn(...args):await api.confirmStockReturn(...args,action==="approveReturn"?"approve":"apply",previous);
    if(mounted.current)setResult(next);
   }else if(action==="commercialReturn"){
    const next=await api.commercialReturn(Number(companyId),Number(id),Number(itemId));
    if(mounted.current)setResult(next);
   }else if(action==="commercialTax"){
    const next=await api.commercialTax(Number(companyId),Number(id),Number(itemId),Number(bankId),bankReference,taxPeriod);
    if(mounted.current)setResult(next);
   }else if(["advance","confirmAdvance"].includes(action)){
    const args=[Number(companyId),Number(id),Number(bankId),bankReference];
    const next=action==="advance"?await api.advance(...args):await api.confirmAdvance(...args,previous);
    if(mounted.current)setResult(next);
   }else if(["correction","confirmCorrection"].includes(action)){
    const next=action==="correction"?await api.correction(Number(companyId),Number(id),Number(itemId)):await api.confirmCorrection(Number(companyId),Number(id),Number(itemId),previous);
    if(mounted.current)setResult(next);
   }else if(["correctionCompensation","confirmCorrectionCompensation"].includes(action)){
    const args=[Number(companyId),Number(id),Number(itemId),reversalDate];
    const next=action==="correctionCompensation"?await api.correctionCompensation(...args):await api.confirmCorrectionCompensation(...args,previous);
    if(mounted.current)setResult(next);
   }else if(["clearingReversal","confirmClearingReversal"].includes(action)){
    const args=[Number(companyId),Number(id),Number(itemId),reversalDate];
    const next=action==="clearingReversal"?await api.clearingReversal(...args):await api.confirmClearingReversal(...args,previous);
    if(mounted.current)setResult(next);
   }else if(["advanceClearing","prepareClearing"].includes(action)){
    const args=[Number(companyId),Number(id),Number(itemId)];
    const next=action==="advanceClearing"?await api.advanceClearing(...args):await api.prepareAdvanceClearing(...args,previous);
    if(mounted.current)setResult(next);
   }else if(["workflow","prepare","approve"].includes(action)){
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
  <div style={{marginTop:16,paddingTop:12,borderTop:"1px solid var(--line)"}}>
   <h4>Proizvodne knjižbe in storno · bralni QA pregled</h4>
   <label>Referenca proizvodnega naloga<input style={field} value={productionRef} placeholder="SYN-VAL-WO-301" disabled={busy}
     onChange={e=>{setProductionRef(e.target.value);setProductionEvidence(null)}}/></label>
   <button type="button" className="secondary" disabled={busy||!/^SYN-VAL-WO-[0-9]{1,12}$/.test(productionRef)} onClick={()=>run("productionLedger")}>Preglej proizvodne knjižbe</button>
   {productionEvidence?.companyId===Number(companyId)&&productionEvidence.reference===productionRef&&<div role="status" style={{marginTop:10}}>
    <strong>{productionEvidence.status==="compensated"?"Sintetično kompenzirano":"Sintetično knjiženo"}</strong>
    <p>Izvorne temeljnice: {productionEvidence.events.filter(e=>e.journalId!==null).map(e=>"#"+e.journalId).join(", ")}{productionEvidence.compensation?" · nasprotna temeljnica #"+productionEvidence.compensation.journalId:""}</p>
    <div style={{overflowX:"auto"}}><table style={{width:"100%",fontSize:12,textAlign:"left"}}><thead><tr><th>Kontna vloga</th><th>Izvorni debet</th><th>Izvorni kredit</th><th>Storno debet</th><th>Storno kredit</th><th>Neto EUR</th></tr></thead><tbody>
    {productionEvidence.rows.map(r=><tr key={r.role}><td>{{material_stock:"Material",work_in_progress:"Nedokončana proizvodnja",finished_goods:"Končni izdelki",labor_absorption:"Delo",overhead_absorption:"Režijski stroški"}[r.role]}</td>
      {["originalDebitCents","originalCreditCents","compensationDebitCents","compensationCreditCents","netCents"].map(k=><td key={k}>{(r[k]/100).toFixed(2)}</td>)}</tr>)}
    </tbody></table></div>
    <p style={{fontSize:12,color:"var(--muted)"}}>Samo testna dokazila. Brez novih knjižb ali sprememb zalog; dejanski poslovni datumi niso potrjeni.</p>
   </div>}
  </div>
  {kind==="adjustment_document"&&<button type="button" className="secondary" disabled={busy||!Number.isSafeInteger(Number(id))||Number(id)<1} onClick={()=>run("workflow")}>Preglej potek odobritve</button>}
  {kind==="adjustment_document"&&<div style={{marginTop:12}}>
   <label>ID odprte terjatve<input style={field} type="number" min="1" step="1" value={itemId} disabled={busy} onChange={e=>{setItemId(e.target.value);clear()}}/></label>
   <button type="button" className="secondary" disabled={busy||!Number.isSafeInteger(Number(id))||Number(id)<1||!Number.isSafeInteger(Number(itemId))||Number(itemId)<1} onClick={()=>run("correction")}>Preveri povezavo korekcije s terjatvijo</button>
   <button type="button" className="secondary" disabled={busy||!Number.isSafeInteger(Number(id))||Number(id)<1||!Number.isSafeInteger(Number(itemId))||Number(itemId)<1} onClick={()=>run("advanceClearing")}>Preveri obračun avansa na končnem računu</button>
   <button type="button" className="secondary" disabled={busy||![id,itemId].every(v=>Number.isSafeInteger(Number(v))&&Number(v)>0)} onClick={()=>run("commercialReturn")}>Preglej finančno-skladiščno uskladitev vračila (QA)</button>
   <label>Datum storna obračuna<input style={field} type="date" value={reversalDate} disabled={busy} onChange={e=>{setReversalDate(e.target.value);clear()}}/></label>
   <button type="button" className="secondary" disabled={busy||!Number.isSafeInteger(Number(id))||Number(id)<1||!Number.isSafeInteger(Number(itemId))||Number(itemId)<1||!/^20[0-9]{2}-[0-9]{2}-[0-9]{2}$/.test(reversalDate)} onClick={()=>run("clearingReversal")}>Preveri storno obračuna</button>
   <button type="button" className="secondary" disabled={busy||!Number.isSafeInteger(Number(id))||Number(id)<1||!Number.isSafeInteger(Number(itemId))||Number(itemId)<1||!/^20[0-9]{2}-[0-9]{2}-[0-9]{2}$/.test(reversalDate)} onClick={()=>run("correctionCompensation")}>Preveri storno dobropisa ali vračila</button>
  </div>}
  {kind==="adjustment_document"&&<div style={{marginTop:12}}>
   <label>ID sintetičnega bančnega konta<input style={field} type="number" min="1" step="1" value={bankId} disabled={busy} onChange={e=>{setBankId(e.target.value);clear()}}/></label>
   <label>Referenca testnega priliva<input style={field} value={bankReference} placeholder="SYN-BTX-…" disabled={busy} onChange={e=>{setBankReference(e.target.value);clear()}}/></label>
   <button type="button" className="secondary" disabled={busy||!Number.isSafeInteger(Number(id))||Number(id)<1||!Number.isSafeInteger(Number(bankId))||Number(bankId)<1||!/^SYN-BTX-[0-9]{1,12}$/.test(bankReference)} onClick={()=>run("advance")}>Preveri avansni priliv</button>
   <label>Mesec davčne kontrole<input style={field} type="month" value={taxPeriod} disabled={busy} onChange={e=>{setTaxPeriod(e.target.value);clear()}}/></label>
   <button type="button" className="secondary" disabled={busy||![id,itemId,bankId].every(v=>Number.isSafeInteger(Number(v))&&Number(v)>0)||!/^SYN-BTX-[0-9]{1,12}$/.test(bankReference)||!/^20[0-9]{2}-(0[1-9]|1[0-2])$/.test(taxPeriod)} onClick={()=>run("commercialTax")}>Preglej mesečna davčna dokazila (QA)</button>
  </div>}
  {kind==="adjustment_document"&&<button type="button" className="secondary" disabled={busy||!Number.isSafeInteger(Number(id))||Number(id)<1} onClick={()=>run("stockReturn")}>Preveri skladiščno vračilo</button>}
  {result?.input?.source?.issueSnapshot&&<div role="status" style={{marginTop:12}}>
   <strong>{{preview:"Predogled vračila",approved:"Vračilo odobreno",applied:"Testna zaloga obnovljena"}[result.status]}</strong>
   <p>Račun #{result.input.source.invoiceId} · dobavnica #{result.input.source.deliveryId} · {result.requiresApproval?"zahtevana ločena odobritev":"neposredni režim"}</p>
   <div style={{overflowX:"auto"}}><table style={{width:"100%",fontSize:12,textAlign:"left"}}><thead><tr><th>Artikel</th><th>Lokacija</th><th>Vrnjeno</th><th>Prvotna vrednost (EUR)</th></tr></thead><tbody>{result.lines.map(l=><tr key={l.lineNo}><td>#{l.product}</td><td>#{l.before.warehouseId} / #{l.before.locationId}</td><td>{l.quantity}</td><td>{(l.movementValue/100000000).toFixed(8)}</td></tr>)}</tbody></table></div>
   {result.status==="preview"&&result.requiresApproval&&<button type="button" className="primary" disabled={busy} onClick={()=>run("approveReturn")}>Odobri testno vračilo</button>}
   {((result.status==="approved"&&result.requiresApproval)||(result.status==="preview"&&!result.requiresApproval))&&<button type="button" className="primary" disabled={busy} onClick={()=>run("applyReturn")}>Potrdi obnovitev testne zaloge</button>}
   <p style={{fontSize:12,color:"var(--muted)"}}>Samo sintetična vrednostna evidenca; brez fizičnega prevzema in računovodskega knjiženja.</p>
  </div>}
  {result?.stockLines&&result.companyId===Number(companyId)&&<div role="status" style={{marginTop:12}}>
   <strong>Finančno-skladiščna uskladitev · {result.compensation?"Kompenzirano":"Vračilo evidentirano"}</strong>
   <p>Račun #{result.invoiceId} · dobavnica #{result.deliveryId} · temeljnica #{result.correctionJournalId} · {result.date}</p>
   <p>Bruto korekcija {(result.grossCorrectionCents/100).toFixed(2)} EUR · neto zmanjšanje terjatve {(result.netReceivableReductionCents/100).toFixed(2)} EUR.</p>
   <div style={{overflowX:"auto"}}><table style={{width:"100%",fontSize:12,textAlign:"left"}}><thead><tr><th>Artikel / lokacija</th><th>Vrnjeno</th><th>Kompenzirano</th><th>Izvorna vrednost EUR</th><th>Neto obnovljeno EUR</th></tr></thead><tbody>
    {result.stockLines.map(l=><tr key={l.lineNo}><td>#{l.productId} / {l.warehouseId}:{l.locationId}</td><td>{l.returnedPieces}</td><td>{l.compensatedPieces}</td><td>{(l.originalCostValue/result.stockValueScale).toFixed(8)}</td><td>{(l.netRestoredCostValue/result.stockValueScale).toFixed(8)}</td></tr>)}
    <tr><th colSpan={3}>Skupaj</th><th>{(result.restoredOriginalCostValue/result.stockValueScale).toFixed(8)}</th><th>{(result.netRestoredCostValue/result.stockValueScale).toFixed(8)}</th></tr>
   </tbody></table></div>
   {result.compensation&&<p>Kompenzacijska temeljnica #{result.compensation.journalId} · {result.compensation.date}</p>}
   <div style={{marginTop:10,padding:10,border:"1px solid var(--line)",borderRadius:8}}>
    <strong>Predlog stroškovne temeljnice · brez knjiženja</strong>
    <p>Neto predlagano povečanje zaloge {(result.costProjection.netStockIncreaseCents/100).toFixed(2)} EUR · ostanek zaokroževanja {(result.costProjection.netRoundingResidualValue/100000000).toFixed(8)} EUR.</p>
    <div style={{overflowX:"auto"}}><table style={{width:"100%",fontSize:12,textAlign:"left"}}><thead><tr><th>Dogodek / vrsta konta</th><th>Debet EUR</th><th>Kredit EUR</th></tr></thead><tbody>
     {[["Vračilo",result.costProjection.receiptLines],["Kompenzacija",result.costProjection.compensationLines]].flatMap(([event,lines])=>lines.map(l=><tr key={event+l.role}><td>{event} · {l.role==="inventory_stock"?"Zaloga":"Nabavna vrednost prodanega blaga"}</td><td>{(l.debitCents/100).toFixed(2)}</td><td>{(l.creditCents/100).toFixed(2)}</td></tr>))}
    </tbody></table></div>
    <p style={{fontSize:12,color:"var(--muted)"}}>Le posamezno vračilo. Prvotna stroškovna knjižba in kontna shema še nista potrjeni; predlog ni knjižljiv.</p>
   </div>
   <p style={{fontSize:12,color:"var(--muted)"}}>Izvorna vrednost zaloge ni prodajna cena. Sintetična zgodovinska evidenca, ne trenutno stanje fizične zaloge. Brez knjiženja nabavne vrednosti prodanega blaga.</p>
  </div>}
  {result?.correctionMovements&&result.companyId===Number(companyId)&&<div role="status" style={{marginTop:12}}>
   <strong>Komercialna davčna kontrola · {result.start} – {result.end}</strong>
   <p>Izbrana terjatev #{result.itemId} in avans #{result.advanceEventId}. Ne predstavlja celotnega davčnega obdobja podjetja.</p>
   <div style={{overflowX:"auto"}}><table style={{width:"100%",fontSize:12,textAlign:"left"}}><thead><tr><th>Datum / vrsta</th><th>Temeljnica</th><th>Osnova EUR</th><th>DDV EUR</th><th>Bruto EUR</th></tr></thead><tbody>
    {result.correctionMovements.map(r=><tr key={r.journalId}><td>{r.date} · {{credit:"Dobropis",return:"Vračilo",compensation:"Kompenzacija"}[r.kind]}</td><td>#{r.journalId}</td>{["netCents","taxCents","grossCents"].map(k=><td key={k}>{(r[k]/100).toFixed(2)}</td>)}</tr>)}
    <tr><th colSpan={2}>Skupaj knjižene korekcije</th>{["netCents","taxCents","grossCents"].map(k=><th key={k}>{(result.correctionTotals[k]/100).toFixed(2)}</th>)}</tr>
   </tbody></table></div>
   <p><strong>Ločena neknjižena projekcija avansa:</strong> osnova {(result.advanceProjection.netCents/100).toFixed(2)} EUR · DDV {(result.advanceProjection.taxCents/100).toFixed(2)} EUR · bruto {(result.advanceProjection.grossCents/100).toFixed(2)} EUR.</p>
   <p style={{fontSize:12,color:"var(--muted)"}}>Avansna projekcija ni prišteta knjiženim korekcijam. Samo branje; brez davčne oddaje ali knjiženja.</p>
  </div>}
  {result?.target?.taxProjection&&<div role="status" style={{marginTop:12}}>
   <strong>{result.linked?"Testni priliv povezan":"Predogled povezave avansa"}</strong>
   <p>Predračun #{result.target.proformaId} · {result.target.transactionReference}</p>
   <p>Bruto {(result.target.taxProjection.grossCents/100).toLocaleString("sl-SI",{style:"currency",currency:"EUR"})} · kontrolna osnova {(result.target.taxProjection.netCents/100).toFixed(2)} EUR · kontrolni DDV {(result.target.taxProjection.taxCents/100).toFixed(2)} EUR</p>
   {!result.linked&&<button type="button" className="primary" disabled={busy} onClick={()=>run("confirmAdvance")}>Potrdi testno povezavo</button>}
   <p style={{fontSize:12,color:"var(--muted)"}}>Sorazmerna sintetična projekcija, ne davčna evidenca ali potrditev dejanskega bančnega plačila.</p>
  </div>}
  {result?.preparedSnapshot&&result?.date&&typeof result.applied==="boolean"&&<div role="status" style={{marginTop:12}}>
   <strong>{result.applied?"Storno knjižen":"Predogled storna obračuna"}</strong>
   <p>Temeljnica #{result.journalId} · terjatev #{result.itemId} · {result.date}</p>
   <p>Pred {(result.remainingBeforeCents/100).toFixed(2)} EUR · obnovljena terjatev {(result.amountCents/100).toFixed(2)} EUR · po {(result.remainingAfterCents/100).toFixed(2)} EUR</p>
   {!result.applied&&<button type="button" className="primary" disabled={busy} onClick={()=>run("confirmClearingReversal")}>Potrdi sintetični storno</button>}
   <p style={{fontSize:12,color:"var(--muted)"}}>Neodvisna pooblaščena oseba; ne pomeni vračila denarja.</p>
  </div>}
  {result?.target?.advanceJournalId&&<div role="status" style={{marginTop:12}}>
   <strong>{{preview:"Predogled obračuna avansa",draft_prepared:"Temeljnica pripravljena",applied:"Sintetični avans obračunan",reversed:"Obračun razveljavljen"}[result.status]}</strong>
   <p>Predračun #{result.target.proformaId} · končni račun #{result.target.invoiceId} · terjatev #{result.target.itemId}</p>
   <p>Avans {(result.target.amountCents/100).toLocaleString("sl-SI",{style:"currency",currency:"EUR"})} · predviden preostanek {(result.remainingAfterCents/100).toFixed(2)} EUR · trenutni preostanek {(result.currentRemainingCents/100).toFixed(2)} EUR</p>
   {result.status==="preview"&&<button type="button" className="primary" disabled={busy} onClick={()=>run("prepareClearing")}>Potrdi pripravo temeljnice obračuna</button>}
   {result.status==="draft_prepared"&&<p>Osnutek #{result.journalId} čaka na neodvisnega knjižitelja v namenskem QA postopku.</p>}
   <p style={{fontSize:12,color:"var(--muted)"}}>Brez dodatnega plačila, pošiljanja računa ali davčne oddaje.</p>
  </div>}
  {result?.target&&result.applicationSnapshot&&<div role="status" style={{marginTop:12}}>
   <strong>{result.applied?"Kompenzacijska temeljnica knjižena":"Predogled kompenzacije korekcije"}</strong>
   <p>{result.target.adjustmentKind==="return"?"Vračilo":"Dobropis"} · račun #{result.target.invoiceId} · {result.date}</p>
   <p>Pred {(result.remainingBeforeCents/100).toFixed(2)} EUR · obnovitev {(result.target.amountCents/100).toFixed(2)} EUR · po {(result.remainingAfterCents/100).toFixed(2)} EUR</p>
   {result.stock&&<div>{result.stock.lines.map(l=><p key={l.product}>Artikel #{l.product}: −{l.quantity} kos · −{(l.movementValue/100000000).toFixed(8)} EUR testne zaloge</p>)}</div>}
   {!result.applied&&<button type="button" className="primary" disabled={busy} onClick={()=>run("confirmCorrectionCompensation")}>Potrdi kompenzacijo v sintetični evidenci</button>}
   <p style={{fontSize:12,color:"var(--muted)"}}>Prvotni dokaz ostane nespremenjen. Pri vračilu sta finančni protizapis in protizapis testne zaloge atomarna. Brez bančnega vračila.</p>
  </div>}
  {result?.target&&!result.target.taxProjection&&!result.target.advanceJournalId&&!result.applicationSnapshot&&<div role="status" style={{marginTop:12}}>
   <strong>{result.applied?"Korekcija povezana":"Predogled korekcije"}</strong>
   <p>Terjatev #{result.target.itemId} · račun #{result.target.invoiceId}</p>
   <p>Pred: {(result.remainingBeforeCents/100).toLocaleString("sl-SI",{style:"currency",currency:"EUR"})} · korekcija: {(result.target.amountCents/100).toLocaleString("sl-SI",{style:"currency",currency:"EUR"})} · po: {(result.remainingAfterCents/100).toLocaleString("sl-SI",{style:"currency",currency:"EUR"})}</p>
   {!result.applied&&<button type="button" className="primary" disabled={busy} onClick={()=>run("confirmCorrection")}>Potrdi zmanjšanje sintetične terjatve</button>}
   <p style={{fontSize:12,color:"var(--muted)"}}>Ne ustvari bančnega plačila ali dodatne temeljnice.</p>
  </div>}
  {result?.evidence&&<div role="status" style={{marginTop:12}}>
   <strong>{{advance:"Avans",credit:"Dobropis",return:"Vračilo"}[result.kind]} · {{awaiting_journal:"Čaka na pripravo",draft_prepared:"Pripravljena temeljnica",matched_synthetic_journal:"Preverjena sintetična knjižba"}[result.evidence.status]}</strong>
   <p>{result.requiresApproval?(result.approved?"Odobreno":"Zahtevana neodvisna odobritev"):"Neposredni režim"} · politika v{result.policy.version}</p>
   <p>Kontrolni znesek: {(result.evidence.amountCents/100).toLocaleString("sl-SI",{style:"currency",currency:"EUR"})}</p>
   <div style={{overflowX:"auto"}}><table style={{width:"100%",fontSize:12,textAlign:"left"}}><thead><tr><th>Vrsta konta</th><th>Debet (EUR)</th><th>Kredit (EUR)</th></tr></thead><tbody>{result.evidence.expectedLines.map(l=><tr key={l.accountType}><td>{l.accountType}</td><td>{(l.debitCents/100).toFixed(2)}</td><td>{(l.creditCents/100).toFixed(2)}</td></tr>)}</tbody></table></div>
   {result.evidence.status==="awaiting_journal"&&<button type="button" className="primary" disabled={busy} onClick={()=>run("prepare")}>Potrdi pripravo osnutka temeljnice</button>}
   {result.evidence.status==="draft_prepared"&&result.requiresApproval&&!result.approved&&<button type="button" className="primary" disabled={busy} onClick={()=>run("approve")}>Odobri prikazani osnutek</button>}
   <p style={{fontSize:12,color:"var(--muted)"}}>Knjiženje in plačilo nista dostopna prek tega prikaza. Potrebne so ustrezne pravice.</p>
  </div>}
  {result&&!result.stockLines&&!result.correctionMovements&&!result.evidence&&!result.target&&!result.input?.source?.issueSnapshot&&!(result.preparedSnapshot&&result.date)&&<div role="status" style={{marginTop:12}}>
   <p>{result.archiveId===null?"Pripravljeno za arhiv":"Arhiv #"+result.archiveId} · {result.sizeBytes} B</p>
   <p style={{overflowWrap:"anywhere",fontSize:11}}>SHA256: {result.sha256}</p>
   {result.archiveId===null?<button type="button" className="primary" disabled={busy} onClick={()=>run("confirm")}>Potrdi šifrirani arhiv</button>:<button type="button" className="secondary" disabled={busy} onClick={()=>run("download")}>Prenesi preverjeni QA PDF</button>}
  </div>}{notice&&<p role="alert">{notice}</p>}
 </section>;
}
