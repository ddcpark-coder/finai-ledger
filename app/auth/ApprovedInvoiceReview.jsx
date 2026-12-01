"use client";

import {useEffect,useRef,useState} from "react";
import {fetchApprovedInvoiceReview,fetchApprovedInvoiceCandidates} from "../lib/authGateway";

const money=cents=>(cents/100).toLocaleString("sl-SI",{minimumFractionDigits:2,maximumFractionDigits:2})+" EUR";

export default function ApprovedInvoiceReview({companyId}){
  const [invoiceId,setInvoiceId]=useState("");
  const [state,setState]=useState("idle");
  const [data,setData]=useState(null);
  const generation=useRef(0);
  const listGeneration=useRef(0);
  const [candidates,setCandidates]=useState([]);
  const [nextAfter,setNextAfter]=useState(null);
  const [listState,setListState]=useState("loading");
  const loadCandidates=async (after=0)=>{
    const token=++listGeneration.current;
    generation.current++;
    setData(null);setState("idle");setInvoiceId("");
    setCandidates([]);setNextAfter(null);setListState("loading");
    try{
      const reply=await fetchApprovedInvoiceCandidates(companyId,after);
      if(token!==listGeneration.current)return;
      if(!Array.isArray(reply?.data)||reply.data.length>50||
        !reply.data.every(row=>Number.isSafeInteger(row.invoiceId)&&row.invoiceId>after&&
          typeof row.reference==="string"&&/^SYN-INV-[0-9]{1,12}$/.test(row.reference))||
        (reply.nextAfterId!==null&&(!Number.isSafeInteger(reply.nextAfterId)||reply.nextAfterId<=after)))
        throw new Error("Invalid candidate response");
      setCandidates(reply.data);setNextAfter(reply.nextAfterId);setListState("ready");
    }catch(error){
      if(token!==listGeneration.current)return;
      setListState(error.status===401||error.status===403?"denied":"unavailable");
    }
  };
  useEffect(()=>{
    loadCandidates();
    return()=>{generation.current++;listGeneration.current++;};
  },[companyId]);
  const submit=async event=>{
    event.preventDefault();
    const id=Number(invoiceId);
    if(!Number.isSafeInteger(id)||id<1||!candidates.some(row=>row.invoiceId===id))return;
    const token=++generation.current;
    setData(null);setState("loading");
    try{
      const reply=await fetchApprovedInvoiceReview(companyId,id);
      if(token!==generation.current)return;
      const row=reply?.data;
      if(row?.companyId!==companyId||row?.invoiceId!==id||
        row?.mode!=="synthetic-invoice-review-only"||row?.currency!=="EUR"||
        row?.approved!==true||row?.proposalReviewed!==true||row?.postingAllowed!==false||
        !Array.isArray(row.lines)||row.lines.length<2||row.lines.length>100||
        !row.lines.every(line=>typeof line.accountId==="string"&&/^SYN-ACC-[0-9]{4,6}$/.test(line.accountId)&&
          Number.isSafeInteger(line.debitCents)&&Number.isSafeInteger(line.creditCents)&&
          ((line.debitCents>0&&line.creditCents===0)||(line.creditCents>0&&line.debitCents===0)))||
        !Number.isSafeInteger(row.totalDebitCents)||row.totalDebitCents<=0||
        row.totalDebitCents!==row.totalCreditCents||
        row.lines.reduce((sum,line)=>sum+line.debitCents,0)!==row.totalDebitCents||
        row.lines.reduce((sum,line)=>sum+line.creditCents,0)!==row.totalCreditCents)
        throw new Error("Invalid synthetic response");
      setData(row);setState("ready");
    }catch(error){
      if(token!==generation.current)return;
      setData(null);setState(error.status===401||error.status===403?"denied":"unavailable");
    }
  };
  return <section className="companyContext" aria-label="Sintetični pregled prejetega računa">
    <h2>Prejeti račun – pilot R3.1</h2>
    <p>Le že odobreni sintetični računi s potrjenim predlogom. Brez knjiženja.</p>
    <div aria-live="polite">
      {listState==="loading"&&<p>Nalagam seznam …</p>}
      {listState==="denied"&&<p>Dostop do seznama ni dovoljen.</p>}
      {listState==="unavailable"&&<p>Seznam ni na voljo v tem okolju.</p>}
      {listState==="ready"&&candidates.length===0&&<p>Na tej strani ni pripravljenih sintetičnih računov.</p>}
    </div>
    <div style={{display:"flex",gap:8,flexWrap:"wrap"}}>
      <button type="button" disabled={listState==="loading"} onClick={()=>loadCandidates()}>Osveži seznam</button>
      {nextAfter!==null&&<button type="button" onClick={()=>loadCandidates(nextAfter)}>Naslednjih 50</button>}
    </div>
    <form onSubmit={submit}>
      <label>Izberi sintetični račun<select style={{width:"100%",minHeight:44,color:"inherit",background:"#121524"}} required
        disabled={listState!=="ready"} value={invoiceId}
        onChange={event=>{generation.current++;setInvoiceId(event.target.value);setData(null);setState("idle");}}>
        <option value="">Izberi račun …</option>
        {candidates.map(row=><option key={row.invoiceId} value={row.invoiceId}>{row.reference}</option>)}
      </select></label>
      <button type="submit" disabled={state==="loading"||!invoiceId||listState!=="ready"}>Preveri predlog</button>
    </form>
    <div aria-live="polite">
      {state==="loading"&&<p>Preverjam odobritev in temeljnico …</p>}
      {state==="denied"&&<p>Dostop ni dovoljen. Ponovno preveri sejo in podjetje.</p>}
      {state==="unavailable"&&<p>Pregled ni na voljo v tem okolju ali račun še ni pripravljen.</p>}
      {state==="ready"&&data&&<>
        <p><b>{data.reference}</b> · odobreno · predlog potrjen</p>
        <div style={{overflowX:"auto"}}><table style={{width:"100%",fontSize:12}}>
          <thead><tr><th scope="col">Konto</th><th scope="col">Breme</th><th scope="col">Dobro</th></tr></thead>
          <tbody>{data.lines.map((line,i)=><tr key={i}><td>{line.accountId}</td><td>{money(line.debitCents)}</td><td>{money(line.creditCents)}</td></tr>)}</tbody>
          <tfoot><tr><th scope="row">Skupaj</th><td>{money(data.totalDebitCents)}</td><td>{money(data.totalCreditCents)}</td></tr></tfoot>
        </table></div>
        <p>Uravnotežen predogled. Knjiženje ni dovoljeno.</p>
      </>}
    </div>
  </section>;
}
