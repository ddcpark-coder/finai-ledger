"use client";
import {useEffect,useRef,useState} from "react";
import {createPurchaseQaClient,purchaseQaAvailable} from "./purchaseQaClient.mjs";
const money=v=>(v/100).toLocaleString("sl-SI",{style:"currency",currency:"EUR"});
const labels={awaiting_receipts:"Čaka na prevzeme",variance:"Odstopanje",matched:"Ujemanje",awaiting_journal:"Čaka na temeljnico",draft_prepared:"Osnutek pripravljen",awaiting_open_item:"Čaka na odprto postavko",open:"Odprto",partial:"Delno poravnano",settled:"Testno poravnano"};
const field={padding:8,border:"1px solid var(--line)",background:"var(--bg2)",color:"var(--text)",borderRadius:8,width:"100%"};
export default function PurchaseQaPanel({companyId}){
 const [enabled,setEnabled]=useState(false),[order,setOrder]=useState(""),[invoice,setInvoice]=useState(""),[asOf,setAsOf]=useState("2026-11-30");
 const [match,setMatch]=useState(null),[payable,setPayable]=useState(null),[busy,setBusy]=useState(false),[notice,setNotice]=useState("");
 const active=useRef(false),pending=useRef(false);
 useEffect(()=>{active.current=true;setEnabled(purchaseQaAvailable());return()=>{active.current=false}},[]);
 const clear=()=>{setMatch(null);setPayable(null);setNotice("")};
 const run=async(action)=>{
  if(pending.current||!enabled)return;
  pending.current=true;setBusy(true);setNotice("");
  const priorMatch=match,priorPayable=payable;
  // Discard cached confirmations before any request, including an ambiguous failure.
  setMatch(null);setPayable(null);
  try{
   const api=createPurchaseQaClient(),args=[Number(companyId),Number(order),Number(invoice)];
   if(action==="match"||action==="confirm"){
    const d=action==="match"?await api.match(...args):await api.confirmMatch(...args,priorMatch);
    if(active.current)setMatch(d);
   }else{
    const d=action==="payable"?await api.payable(...args,asOf):await api.confirmPayable(...args,asOf,action,priorPayable);
    if(active.current)setPayable(d);
   }
  }catch(e){if(active.current)setNotice(e.message+" Samodejnega ponavljanja ni.")}
  finally{pending.current=false;if(active.current)setBusy(false)}
 };
 if(!enabled)return null;
 const valid=Number.isSafeInteger(Number(order))&&Number(order)>0&&Number.isSafeInteger(Number(invoice))&&Number(invoice)>0;
 return <section className="pcard" style={{padding:16,marginTop:12}} aria-label="Lokalni nabavni QA">
  <h3 style={{margin:"0 0 8px"}}>Povezana nabavna kontrola · lokalni QA</h3>
  <p style={{fontSize:12,color:"var(--muted)"}}>Ločeno od zgornjega demonstracijskega seznama. Uporabi samo ID-je pripravljenih sintetičnih zapisov v istem testnem procesu. Brez dejanskih plačil, naročanja ali knjiženja prek tega prikaza.</p>
  <div style={{display:"grid",gridTemplateColumns:"repeat(auto-fit,minmax(150px,1fr))",gap:10}}>
   <label>ID nabavnega naročila<input style={field} type="number" min="1" step="1" value={order} disabled={busy} onChange={e=>{setOrder(e.target.value);clear()}}/></label>
   <label>ID prejetega računa<input style={field} type="number" min="1" step="1" value={invoice} disabled={busy} onChange={e=>{setInvoice(e.target.value);clear()}}/></label>
   <label>Referenčni datum<input style={field} type="date" value={asOf} disabled={busy} onChange={e=>{setAsOf(e.target.value);clear()}}/></label>
  </div>
  <div style={{display:"flex",gap:8,flexWrap:"wrap",marginTop:12}}>
   <button type="button" className="secondary" disabled={busy||!valid} onClick={()=>run("match")}>Preveri ujemanje</button>
   <button type="button" className="secondary" disabled={busy||!valid||!asOf} onClick={()=>run("payable")}>Preglej obveznost</button>
  </div>
  {match&&<div style={{marginTop:12}}>
   <h4>{labels[match.status]} · {money(match.grossCents)}</h4>
   <p>Potrditev: {match.matchId??"še ni potrjeno"} · bruto odstopanje: {money(match.grossVarianceCents)}</p>
   <div style={{overflowX:"auto"}}><table style={{width:"100%",fontSize:12,textAlign:"left"}}><thead><tr>{["Postavka","Naročeno","Prevzeto","Račun","Neto","Kontrola"].map(x=><th key={x}>{x}</th>)}</tr></thead>
   <tbody>{match.lines.map(l=><tr key={l.lineNo}><td>{l.lineNo}</td><td>{l.orderedQuantity}</td><td>{l.receivedQuantity}</td><td>{l.invoicedQuantity}</td><td>{money(l.invoiceNetCents)}</td><td>{l.variance?"Odstopanje":l.receivedQuantity!==l.orderedQuantity?"Čaka":"Ujemanje"}</td></tr>)}</tbody></table></div>
   {match.status==="matched"&&match.matchId===null&&<button type="button" className="primary" disabled={busy} onClick={()=>run("confirm")}>Potrdi prikazano ujemanje</button>}
  </div>}
  {payable&&<div style={{marginTop:12}}>
   <h4>{labels[payable.status]}</h4>
   <div className="meta"><div><small>Bruto</small><b>{money(payable.grossCents)}</b></div><div><small>Razporejeno</small><b>{money(payable.allocatedCents)}</b></div><div><small>Preostanek</small><b>{money(payable.remainingCents)}</b></div><div><small>Temeljnica / odprta postavka</small><b>{payable.journalId??"—"} / {payable.openItemId??"—"}</b></div></div>
   <div className="sec"><h4>Predlagane postavke temeljnice</h4>{payable.plan.lines.map((l,i)=><div className="line" key={i}><span>Konto #{l.accountId}</span><b>D {money(l.debitCents)} / K {money(l.creditCents)}</b></div>)}</div>
   {payable.status==="awaiting_journal"&&<button type="button" className="primary" disabled={busy} onClick={()=>run("prepare")}>Potrdi pripravo osnutka</button>}
   {payable.status==="draft_prepared"&&<p>Čaka na neodvisnega knjižitelja v namenskem QA postopku. Ta prikaz ne knjiži.</p>}
   {payable.status==="awaiting_open_item"&&<button type="button" className="primary" disabled={busy} onClick={()=>run("register")}>Potrdi registracijo obveznosti</button>}
  </div>}
  {busy&&<p role="status">Preverjanje testne evidence …</p>}{notice&&<p role="alert">{notice}</p>}
 </section>;
}
