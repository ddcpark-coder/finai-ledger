"use client";
import {useState} from "react";
import {INITIAL_TRIP,travelPreview,travelTransition} from "./demoTravel.mjs";
const money=c=>(c/100).toLocaleString("sl-SI",{style:"currency",currency:"EUR"});
const labels={draft:"Osnutek",requested:"Čaka na odobritev naloga",approved:"Nalog odobren",rejected:"Nalog zavrnjen",submitted:"Obračun oddan",claimApproved:"Obračun odobren",journalMatched:"Demo temeljnica usklajena",settlementMatched:"Demo poravnava usklajena"};
const actions={draft:[["request","Oddaj demo nalog"]],requested:[["approve","Simuliraj odobritev"],["reject","Simuliraj zavrnitev"]],approved:[["submit","Oddaj demo obračun"]],submitted:[["approveClaim","Simuliraj odobritev obračuna"]],claimApproved:[["matchJournal","Simuliraj ujemanje temeljnice"]],journalMatched:[["matchSettlement","Simuliraj poravnavo"]]};
const fields=[["distanceMeters","Razdalja (m)",1,10000000],["rateCentsPerKm","Tarifa (cent/km)",1,200],["days","Dnevi",1,30],["dailyCents","Dnevnica (cent)",1,20000],["extraCents","Dodatni stroški (cent)",1,30000000],["advanceCents","Predplačilo (cent)",1,100000000],["budgetCents","Proračun (cent)",1,100000000],["maxDistanceMeters","Dovoljena razdalja (m)",1,10000000]];
const grid={display:"grid",gridTemplateColumns:"repeat(auto-fit,minmax(170px,1fr))",gap:10};
export default function TravelDemo({view="Nalogi"}){
 const [input,setInput]=useState({...INITIAL_TRIP}),[status,setStatus]=useState("draft"),[error,setError]=useState("");
 const r=travelPreview(input);
 return <article className="accCard"><div className="accHead"><h3>Potni nalogi · DEMO</h3><span className="periodState open">{labels[status]}</span></div><div className="accBody">
 <p style={{fontSize:12,color:"var(--muted)"}}>Lokalni sintetični primer SYN-TRIP-1. Ni povezan s strežnikom, ne potrjuje uporabniških pravic, zakonitih tarif, dokazil ali dejanskih plačil.</p>
 {view==="Nalogi"&&<p>Destinacija: SYN-DEST-1 · namen: SYN-PURPOSE-1 · deklarirano potovanje: 2.–3. 11. 2026</p>}
 {view!=="Poravnave"&&<div style={grid}>{fields.map(([key,label,step,max])=><label key={key} style={{display:"grid",gap:5}}>{label}<input type="number" min={key==="days"?1:0} max={max} step={step} disabled={status!=="draft"} value={input[key]} style={{padding:8,border:"1px solid var(--line)",borderRadius:7,background:"var(--bg2)",color:"var(--text)",width:"100%",boxSizing:"border-box"}} onChange={e=>{const n=Number(e.target.value);if(Number.isSafeInteger(n)&&n>=(key==="days"?1:0)&&n<=max)setInput(old=>({...old,[key]:n}))}}/></label>)}</div>}
 <div className="accMetric" style={{gridTemplateColumns:"repeat(auto-fit,minmax(145px,1fr))",marginTop:12}}>{[["Kilometrina",r.mileageCents],["Dnevnice",r.dailyAllowanceCents],["Skupaj",r.totalCents],["Za povračilo",r.payableCents],["Za vračilo",r.refundDueCents]].map(([label,v])=><div key={label}><small>{label}</small><b>{money(v)}</b></div>)}</div>
 <p role="status">{r.withinBudget?"Demo omejitve so izpolnjene.":"Znesek ali razdalja zunaj odobrenih omejitev."}</p>
 <div style={{display:"flex",gap:8,flexWrap:"wrap"}}>{(actions[status]??[]).map(([action,label])=><button type="button" className="secondary" key={action} disabled={["request","submit"].includes(action)&&!r.withinBudget} onClick={()=>{try{setStatus(travelTransition(status,action,input));setError("")}catch(e){setError(e.message)}}}>{label}</button>)}<button type="button" className="secondary" onClick={()=>{setInput({...INITIAL_TRIP});setStatus("draft");setError("")}}>Ponastavi demo</button></div>
 {error&&<p role="alert">{error}</p>}
 {view==="Poravnave"&&<p>Preostanek v simulaciji: {money(status==="settlementMatched"?0:r.payableCents||r.refundDueCents)}. Knjiženje in plačila niso omogočena.</p>}
 </div></article>;
}
