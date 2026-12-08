"use client";
import {useEffect,useRef,useState} from "react";
import {createCrmCommercialClient} from "./crmCommercialClient.mjs";
const money=c=>(c/100).toLocaleString("sl-SI",{style:"currency",currency:"EUR"});
const labels={awaiting_journal:"Čaka na temeljnico",open:"Odprto",partial:"Delno razporejeno",settled:"Testno poravnano"};
export default function CrmCommercialQaPanel({companyId,deal,disabled}){
 const [partner,setPartner]=useState(""),[date,setDate]=useState("2026-11-10"),[until,setUntil]=useState("2026-11-30"),[tax,setTax]=useState("220");
 const [invoice,setInvoice]=useState(""),[asOf,setAsOf]=useState("2026-11-30"),[result,setResult]=useState(null),[notice,setNotice]=useState(""),[busy,setBusy]=useState(false);
 const mounted=useRef(false),pending=useRef(false);
 useEffect(()=>{mounted.current=true;return()=>{mounted.current=false}},[]);
 const run=async(kind)=>{
  if(disabled||pending.current)return;
  pending.current=true;setBusy(true);setResult(null);setNotice("");
  try{
   const client=createCrmCommercialClient();
   const data=kind==="quote"?await client.createQuote(companyId,deal,Number(partner),date,until,Number(tax)):await client.settlement(companyId,Number(invoice),asOf);
   if(mounted.current)setResult({kind,data});
  }catch(e){if(mounted.current)setNotice(e.message+" Preveri izolirano testno sejo; zahteva se ne ponovi samodejno.")}
  finally{pending.current=false;if(mounted.current)setBusy(false)}
 };
 const blocked=disabled||busy;
 const field={padding:6,background:"var(--bg2)",color:"var(--text)",border:"1px solid var(--line)",borderRadius:6,width:"100%"};
 return <section style={{border:"1px solid var(--line)",borderRadius:10,padding:12,marginTop:10}}>
 <h4>CRM → komercialni dokumenti · lokalni QA</h4>
 <p style={{fontSize:11,color:"var(--muted)"}}>Samo namenski testni proces SQLite :memory: z vnaprej pripravljenimi podatki. Običajna spletna namestitev ni povezana; osnutek ni dejanska ponudba. Izbrana priložnost: {deal?.id??"—"}.</p>
 <div style={{display:"grid",gridTemplateColumns:"repeat(auto-fit,minmax(150px,1fr))",gap:8}}>
 <label>ID sintetičnega partnerja<input type="number" min="1" step="1" style={field} value={partner} disabled={blocked} onChange={e=>setPartner(e.target.value)}/></label>
 <label>Datum ponudbe<input type="date" style={field} value={date} disabled={blocked} onChange={e=>setDate(e.target.value)}/></label>
 <label>Veljavnost<input type="date" style={field} value={until} disabled={blocked} onChange={e=>setUntil(e.target.value)}/></label>
 <label>Testna stopnja<select style={field} value={tax} disabled={blocked} onChange={e=>setTax(e.target.value)}><option value="0">0 %</option><option value="95">9,5 %</option><option value="220">22 %</option></select></label>
 </div>
 <button type="button" className="secondary" disabled={blocked||!partner||!["Ponudba","Pogajanja","Pridobljeno"].includes(deal?.stage)} onClick={()=>run("quote")}>Ustvari vezani QA osnutek ponudbe</button>
 <div style={{display:"grid",gridTemplateColumns:"repeat(auto-fit,minmax(150px,1fr))",gap:8,marginTop:12}}>
 <label>ID izdanega QA računa<input type="number" min="1" step="1" style={field} value={invoice} disabled={blocked} onChange={e=>setInvoice(e.target.value)}/></label>
 <label>Referenčni datum<input type="date" style={field} value={asOf} disabled={blocked} onChange={e=>setAsOf(e.target.value)}/></label>
 </div>
 <button type="button" className="secondary" disabled={blocked||!invoice} onClick={()=>run("settlement")}>Preveri CRM izvor in terjatev</button>
 {result?.kind==="quote"&&<p role="status">QA osnutek #{result.data.documentId} · {result.data.requiresApproval?"zahteva odobritev":"neposredna politika"}. Brez pošiljanja.</p>}
 {result?.kind==="settlement"&&<div role="status"><p>{result.data.dealId} → ponudba #{result.data.quoteId} → naročilo #{result.data.salesOrderId} → dobavnica #{result.data.deliveryId} → račun #{result.data.invoiceId}</p><p>{labels[result.data.status]} · bruto {money(result.data.grossCents)} · razporejeno {money(result.data.allocatedCents)} · preostanek {money(result.data.remainingCents)}</p><small>Brez bančne potrditve ali dejanskega knjiženja.</small></div>}
 {notice&&<p role="alert">{notice}</p>}
 </section>;
}
