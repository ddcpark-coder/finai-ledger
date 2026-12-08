"use client";
import {useState} from "react";
import {ASSET_REFERENCE,ASSET_LOCATIONS,assetDemo} from "./demoFixedAssets.mjs";
const money=c=>(c/100).toLocaleString("sl-SI",{style:"currency",currency:"EUR"});
const grid={gridTemplateColumns:"repeat(auto-fit,minmax(140px,1fr))"};
const field={padding:8,background:"var(--bg2)",color:"var(--text)",border:"1px solid var(--line)",borderRadius:8};
function Metrics({rows}){return <div className="accMetric" style={grid}>{rows.map(([label,value])=><div key={label}><small>{label}</small><b>{money(value)}</b></div>)}</div>}
export default function FixedAssetsDemo({view="Register"}){
 const [months,setMonths]=useState(1),[disposition,setDisposition]=useState("active"),[location,setLocation]=useState(ASSET_LOCATIONS[0]),[observed,setObserved]=useState(true),[extra,setExtra]=useState(false);
 const r=assetDemo({postedMonths:months,disposition,location,observed:[...(observed?[ASSET_REFERENCE]:[]),...(extra?["SYN-FA-99"]:[])]});
 return <article className="accCard"><div className="accHead"><h3>Osnovna sredstva · DEMO</h3><span className="periodState open">Samo simulacija</span></div><div className="accBody">
 <p style={{fontSize:11,color:"var(--muted)"}}>Neodvisen lokalni primer, enak za vsa demo podjetja. Ni povezan z registrom na strežniku; spremembe se ne shranijo.</p>
 <div style={{display:"flex",gap:10,flexWrap:"wrap",marginBottom:12}}>
 <label>Simulirano stanje <select style={field} value={disposition} onChange={e=>setDisposition(e.target.value)}><option value="active">Aktivno</option><option value="writeoff">Izločeno brez iztržka</option><option value="sale">Prodano za 80 EUR</option></select></label>
 <label>Obračunani meseci <select style={field} value={months} onChange={e=>setMonths(Number(e.target.value))}>{[0,1,2,3].map(n=><option key={n} value={n}>{n}</option>)}</select></label>
 </div>
 <Metrics rows={[["Nabavna vrednost",r.grossCents],["Aktivni popravek vrednosti",r.activeAccumulatedCents],["Knjigovodska vrednost",r.bookValueCents]]}/>
 {view==="Register"&&<><h4>{r.reference} · Testna oprema</h4><p>Pridobitev: 10. 1. 2026 · {r.status==="active"?"Aktivno":"Izločeno"} · Preostala vrednost: {money(r.residualCents)}</p><label>Demo lokacija <select style={field} value={location} onChange={e=>setLocation(e.target.value)} disabled={r.status!=="active"}>{ASSET_LOCATIONS.map(x=><option key={x}>{x}</option>)}</select></label><p style={{fontSize:11,color:"var(--muted)"}}>Sprememba lokacije je samo lokalna simulacija, ne trajna evidenca premikov.</p></>}
 {view==="Amortizacija"&&<div style={{overflowX:"auto"}}><table style={{width:"100%",borderCollapse:"collapse",fontSize:12,textAlign:"right"}}><thead><tr>{["Mesec","Obrok","Skupaj","Vrednost po načrtu","Status"].map(x=><th key={x} scope="col" style={{padding:8}}>{x}</th>)}</tr></thead><tbody>{r.schedule.map(x=><tr key={x.month}>{[["Februar","Marec","April"][x.month-1],money(x.amountCents),money(x.accumulatedCents),money(x.bookValueCents),({posted:"Demo knjiženo",planned:"Načrt",cancelled:"Ustavljeno"})[x.state]].map((v,i)=><td key={i} style={{padding:8,borderTop:"1px solid var(--line)"}}>{v}</td>)}</tr>)}</tbody></table></div>}
 {view==="Inventura"&&<><label><input type="checkbox" checked={observed} onChange={e=>setObserved(e.target.checked)}/> Opazovano SYN-FA-1</label><p><label><input type="checkbox" checked={extra} onChange={e=>setExtra(e.target.checked)}/> Opazovano neregistrirano SYN-FA-99</label></p>{[["Ujemanje",r.inventory.matched],["Manjkajoče",r.inventory.missing],["Izven aktivnega registra",r.inventory.unregisteredObservations]].map(([label,list])=><p key={label}>{label}: {list.join(", ")||"—"}</p>)}</>}
 {view==="Izločitve"&&<>{r.disposal?<Metrics rows={[["Iztržek",r.disposal.proceedsCents],["Vrednost ob izločitvi",r.disposal.bookValueAtDisposalCents],["Dobiček / izguba",r.disposal.gainLossCents]]}/>:<p>Izberi simulirano izločitev ali prodajo za predogled rezultata.</p>}<p style={{fontSize:11,color:"var(--muted)"}}>Dejanska izločitev ali prodaja se ne izvrši.</p></>}
 <button type="button" className="secondary" style={{marginTop:10}} onClick={()=>{setMonths(1);setDisposition("active");setLocation(ASSET_LOCATIONS[0]);setObserved(true);setExtra(false)}}>Ponastavi demo</button>
 </div></article>;
}
