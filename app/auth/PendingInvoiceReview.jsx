"use client";
import {useEffect,useRef,useState} from "react";
import {fetchPendingInvoices,fetchPendingInvoice,confirmPendingInvoice} from "../lib/authGateway";

const money=c=>(c/100).toLocaleString("sl-SI",{minimumFractionDigits:2,maximumFractionDigits:2})+" EUR";
export default function PendingInvoiceReview({companyId,onConfirmed}){
  const [rows,setRows]=useState([]),[cursor,setCursor]=useState(null),[selected,setSelected]=useState("");
  const [detail,setDetail]=useState(null),[busy,setBusy]=useState(false),[notice,setNotice]=useState("");
  const generation=useRef(0), locked=useRef(false);
  const run=async fn=>{
    if(locked.current)return;
    locked.current=true;setBusy(true);setNotice("");
    const token=++generation.current;
    const valid=()=>token===generation.current;
    try{await fn(valid);}
    catch{if(valid()){setDetail(null);setNotice("Dejanje ni potrjeno. Osveži seznam in znova preveri račun.");}}
    finally{if(valid()){locked.current=false;setBusy(false);}}
  };
  const load=async(after,valid)=>{
    const reply=await fetchPendingInvoices(companyId,after);
    if(!valid())return;
    if(!Array.isArray(reply?.data)||reply.data.length>50||
      !reply.data.every(r=>Number.isSafeInteger(r.invoiceId)&&r.invoiceId>after&&/^SYN-INV-[0-9]{1,12}$/.test(r.reference))||
      (reply.nextAfterId!==null&&(!Number.isSafeInteger(reply.nextAfterId)||reply.nextAfterId<=after)))throw Error("Invalid list");
    setRows(reply.data);setCursor(reply.nextAfterId);setSelected("");setDetail(null);
  };
  const refresh=(after=0)=>run(async valid=>{setRows([]);setCursor(null);setSelected("");setDetail(null);await load(after,valid);});
  useEffect(()=>{locked.current=false;refresh();return()=>{generation.current++;locked.current=false;};},[companyId]);
  const inspect=()=>run(async valid=>{
    setDetail(null);
    const id=Number(selected), reply=await fetchPendingInvoice(companyId,id);
    if(!valid())return;
    const d=reply?.data;
    if(d?.companyId!==companyId||d.invoiceId!==id||d.currency!=="EUR"||d.postingAllowed!==false||
      !["approve","accept","direct"].includes(d.action)||!/^[a-f0-9]{64}$/.test(d.snapshot)||
      !/^SYN-INV-[0-9]{1,12}$/.test(d.reference)||
      ![d.netCents,d.taxCents,d.grossCents].every(x=>Number.isSafeInteger(x)&&x>=0)||
      d.grossCents<=0||d.netCents+d.taxCents!==d.grossCents||
      !Array.isArray(d.lines)||d.lines.length<2||d.lines.length>100||
      !d.lines.every(l=>/^SYN-ACC-[0-9]{3,8}$/.test(l.accountId)&&Number.isSafeInteger(l.debitCents)&&Number.isSafeInteger(l.creditCents)&&
        ((l.debitCents>0&&l.creditCents===0)||(l.creditCents>0&&l.debitCents===0)))||
      d.lines.reduce((a,l)=>a+l.debitCents,0)!==d.grossCents||
      d.lines.reduce((a,l)=>a+l.creditCents,0)!==d.grossCents)throw Error("Invalid detail");
    setDetail(d);
  });
  const confirm=()=>run(async valid=>{
    const d=detail;setDetail(null);
    if(!d)return;
    const reply=await confirmPendingInvoice(companyId,d.invoiceId,d.action,d.snapshot);
    if(!valid())return;
    if(reply?.data?.invoiceId!==d.invoiceId||reply.data.action!==d.action||reply.data.postingAllowed!==false)throw Error("Unconfirmed");
    onConfirmed?.();
    await load(0,valid);
    if(valid())setNotice(d.action==="approve"?"Račun odobren. Ponovno ga izberi za potrditev kontiranja.":d.action==="direct"?"Račun in kontiranje sta obdelana v enem koraku. Knjiženje ni izvedeno.":"Kontiranje potrjeno. Račun je na voljo v predogledu.");
  });
  return <section className="companyContext" aria-label="Človeška odobritev sintetičnega računa">
    <h2>Računi za pregled</h2><p>Samo pripravljeni testni računi. Postopek sledi nastavitvam podjetja; knjiženje ni dovoljeno.</p>
    <button type="button" disabled={busy} onClick={()=>refresh()}>Osveži</button>
    {cursor!==null&&<button type="button" disabled={busy} onClick={()=>refresh(cursor)}>Naslednjih 50</button>}
    <label>Račun<select style={{width:"100%",minHeight:44,color:"inherit",background:"#121524"}} disabled={busy}
      value={selected} onChange={e=>{setSelected(e.target.value);setDetail(null);}}>
      <option value="">Izberi račun …</option>{rows.map(r=><option key={r.invoiceId} value={r.invoiceId}>{r.reference}</option>)}
    </select></label>
    <button type="button" disabled={busy||!selected} onClick={inspect}>Preglej račun in kontiranje</button>
    {detail&&<div>
      <p><b>{detail.reference}</b> · datum računa {detail.issueDate} · datum knjiženja {detail.postingDate}</p>
      <p>Neto {money(detail.netCents)} · testni DDV {money(detail.taxCents)} · bruto {money(detail.grossCents)}</p>
      <div style={{overflowX:"auto"}}><table style={{width:"100%",fontSize:12}}><thead><tr><th>Konto</th><th>Breme</th><th>Dobro</th></tr></thead>
      <tbody>{detail.lines.map((l,i)=><tr key={i}><td>{l.accountId}</td><td>{money(l.debitCents)}</td><td>{money(l.creditCents)}</td></tr>)}</tbody></table></div>
      <button type="button" disabled={busy} onClick={confirm}>{detail.action==="approve"?"Potrdi odobritev računa":detail.action==="direct"?"Zaključi pregled brez dodatne odobritve":"Potrdi predlog kontiranja"}</button>
    </div>}
    <p aria-live="polite">{busy?"Preverjam …":notice||(!rows.length?"Ni pripravljenih računov za pregled.":"")}</p>
  </section>;
}
