"use client";

import {useEffect,useRef,useState} from "react";
import {fetchApprovedInvoiceReview} from "../lib/authGateway";

const money=cents=>(cents/100).toLocaleString("sl-SI",{minimumFractionDigits:2,maximumFractionDigits:2})+" EUR";

export default function ApprovedInvoiceReview({companyId}){
  const [invoiceId,setInvoiceId]=useState("");
  const [state,setState]=useState("idle");
  const [data,setData]=useState(null);
  const generation=useRef(0);
  useEffect(()=>()=>{generation.current++;},[]);
  const submit=async event=>{
    event.preventDefault();
    const id=Number(invoiceId);
    if(!Number.isSafeInteger(id)||id<1||!/^[1-9][0-9]*$/.test(invoiceId))return;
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
    <form onSubmit={submit}>
      <label>ID testnega računa<input inputMode="numeric" pattern="[1-9][0-9]*" maxLength={15} required
        value={invoiceId} onChange={event=>{generation.current++;setInvoiceId(event.target.value);setData(null);setState("idle");}}/></label>
      <button type="submit" disabled={state==="loading"}>Preveri predlog</button>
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
