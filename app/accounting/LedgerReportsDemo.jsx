"use client";
import PlatformAdminAcademyPanel from "../components/PlatformAdminAcademyPanel";
import {useState} from "react";
import {PERIODS,demoLedgerReport,ledgerDemoCsv} from "./demoLedgerReports.mjs";
const money=c=>(c/100).toLocaleString("sl-SI",{style:"currency",currency:"EUR"});
const cols=[["openingDebitCents","Začetni D"],["openingCreditCents","Začetni K"],["periodDebitCents","Promet D"],["periodCreditCents","Promet K"],["closingDebitCents","Končni D"],["closingCreditCents","Končni K"]];
const tableStyle={width:"100%",borderCollapse:"collapse",fontSize:11,fontVariantNumeric:"tabular-nums"};
const cell={padding:"9px 8px",borderBottom:"1px solid var(--line)",textAlign:"right",whiteSpace:"nowrap"};
const left={...cell,textAlign:"left"};
function Table({headers,rows,footer}){
 return <div style={{overflowX:"auto"}}><table style={tableStyle}><thead><tr>{headers.map((h,i)=><th key={i} scope="col" style={i===0?left:cell}>{h}</th>)}</tr></thead><tbody>{rows.map((r,i)=><tr key={i}>{r.map((v,j)=><td key={j} style={j===0?left:cell}>{v}</td>)}</tr>)}</tbody>{footer&&<tfoot><tr>{footer.map((v,i)=><th key={i} style={i===0?left:cell}>{v}</th>)}</tr></tfoot>}</table></div>;
}
export default function LedgerReportsDemo(){
 const [period,setPeriod]=useState("feb"),[view,setView]=useState("Bruto bilanca"),[account,setAccount]=useState("1000");
 const r=demoLedgerReport(period),a=r.accounts.find(x=>x.code===account),b=r.balanceSheet,p=r.income;
 const download=()=>{const url=URL.createObjectURL(new Blob(["\uFEFF",ledgerDemoCsv(period)],{type:"text/csv;charset=utf-8"}));const link=document.createElement("a");link.href=url;link.download="FINAI-DEMO-bruto-bilanca-"+period+".csv";document.body.appendChild(link);link.click();link.remove();setTimeout(()=>URL.revokeObjectURL(url),1000);};
 const metric=(label,value)=><div key={label}><small>{label}</small><b>{money(value)}</b></div>;
 return <article className="accCard">
  <div className="accHead" style={{flexWrap:"wrap"}}><div><h3>Računovodski izkazi · DEMO</h3><small style={{color:"var(--muted)"}}>Lokalni sintetični primer · brez povezave s poslovno bazo</small></div><span className="periodState open">Samo predogled</span></div>
  <div className="accBody">
   <div style={{display:"flex",gap:10,alignItems:"center",flexWrap:"wrap",marginBottom:12}}><label>Obdobje <select className="companySwitch" value={period} onChange={e=>setPeriod(e.target.value)}>{PERIODS.map(x=><option key={x.id} value={x.id}>{x.label}</option>)}</select></label><button className="secondary" type="button" onClick={download}>Izvozi bruto bilanco (CSV)</button></div>
   <div className="accMetric" style={{gridTemplateColumns:"repeat(auto-fit,minmax(140px,1fr))"}}>{[metric("Promet v breme",r.totals.periodDebitCents),metric("Promet v dobro",r.totals.periodCreditCents),metric("Poslovni izid obdobja",p.periodProfit)]}</div>
   <div className="accountingTabs" aria-label="Vrsta poročila">{["Bruto bilanca","Kartica konta","Dnevnik","Bilanca stanja","Poslovni izid"].map(v=><button type="button" key={v} className={view===v?"on":""} aria-pressed={view===v} onClick={()=>setView(v)}>{v}</button>)}</div>
   {view==="Bruto bilanca"&&<Table headers={["Konto",...cols.map(c=>c[1])]} rows={r.accounts.map(x=>[<button type="button" className="secondary" onClick={()=>{setAccount(x.code);setView("Kartica konta")}}>{x.code} · {x.name}</button>,...cols.map(([k])=>money(x[k]))])} footer={["Skupaj",...cols.map(([k])=>money(r.totals[k]))]}/>}
   {view==="Kartica konta"&&<><label>Konto <select className="companySwitch" value={account} onChange={e=>setAccount(e.target.value)}>{r.accounts.map(x=><option key={x.code} value={x.code}>{x.code} · {x.name}</option>)}</select></label><div className="accMetric">{[metric("Začetni neto saldo",a.openingDebitCents-a.openingCreditCents),metric("Končni neto saldo",a.balance)]}</div><Table headers={["Datum","Temeljnica","Debet","Kredit","Tekoči saldo (D − K)"]} rows={a.card.map(l=>[l.date,l.number,money(l.debitCents),money(l.creditCents),money(l.runningNetCents)])}/>{a.card.length===0&&<p>V obdobju ni prometa.</p>}</>}
   {view==="Dnevnik"&&<Table headers={["Datum","Temeljnica","Opis","Konto","Debet","Kredit"]} rows={r.journal.flatMap(j=>j.lines.map(l=>[j.date,j.number,j.description,l.code,money(l.debitCents),money(l.creditCents)]))}/>}
   {view==="Bilanca stanja"&&<Table headers={["Kontrolna skupina","Vrednost"]} rows={[["Sredstva",money(b.assets)],["Obveznosti",money(b.liabilities)],["Kapital pred rezultatom",money(b.equity)],["Rezultat leta",money(b.profit)],["Obveznosti in kapital z rezultatom",money(b.liabilities+b.equityIncludingProfit)]]} footer={["Bilančna razlika",money(b.difference)]}/>}
   {view==="Poslovni izid"&&<Table headers={["Postavka","Obdobje","Od začetka leta"]} rows={[["Prihodki",money(p.periodRevenue),money(p.ytdRevenue)],["Odhodki",money(p.periodExpense),money(p.ytdExpense)]]} footer={["Poslovni izid",money(p.periodProfit),money(p.ytdProfit)]}/>}
   <p style={{fontSize:11,color:"var(--muted)",lineHeight:1.6}}>Izmišljene številke iz kontrolnega scenarija. Storno prodaje je knjižen marca; februarski promet ostane nespremenjen. Izvoz je označen DEMO in ni uradni izkaz.</p>
  </div>
  <PlatformAdminAcademyPanel />
 </article>;
}
