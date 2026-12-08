"use client";
import {useState} from "react";
import {EMPLOYEES,initialPayroll,payrollPreview,payrollTransition} from "./demoPayroll.mjs";
const money=c=>(c/100).toLocaleString("sl-SI",{style:"currency",currency:"EUR"});
const labels={draft:"Osnutek vira",sourceRegistered:"Demo vir potrjen",submitted:"Oddano",approved:"Demo odobreno",rejected:"Demo zavrnjeno",matched:"Demo temeljnica usklajena"};
const actions={draft:[["registerSource","Simuliraj potrditev vira"]],sourceRegistered:[["submit","Oddaj demo evidenco"]],submitted:[["approve","Simuliraj odobritev"],["reject","Simuliraj zavrnitev"]],approved:[["match","Simuliraj uskladitev temeljnice"]]};
const inputStyle={width:"100%",boxSizing:"border-box",padding:7,border:"1px solid var(--line)",borderRadius:6,background:"var(--bg2)",color:"var(--text)"};
const columns=[["scheduledMinutes","Urnik"],["regularMinutes","Redno"],["paidAbsenceMinutes","Plačana ods."],["unpaidAbsenceMinutes","Neplačana ods."],["overtimeMinutes","Nadure"]];
export default function PayrollDemo({view="Zaposleni"}){
 const [p,setP]=useState(()=>initialPayroll()),[status,setStatus]=useState("draft"),[error,setError]=useState("");
 let result=null,validation="";
 try{result=payrollPreview(p)}catch(e){validation=e.message}
 const reset=employee=>{setP(initialPayroll(employee));setStatus("draft");setError("")};
 const setNumber=(key,value)=>{if(value==="")return;const n=Number(value);if(Number.isSafeInteger(n))setP(old=>({...old,[key]:n}))};
 const updateDay=(i,key,value)=>{
  if(value==="")return;const n=Number(value);if(!Number.isSafeInteger(n)||n<0||n>1440)return;
  setP(old=>({...old,days:old.days.map((d,j)=>j!==i?d:key==="scheduledMinutes"?{...d,scheduledMinutes:n,regularMinutes:n,paidAbsenceMinutes:0,unpaidAbsenceMinutes:0}:({...d,[key]:n}))}));
 };
 const shown=columns.filter(([key])=>view==="Odsotnosti"?["regularMinutes","paidAbsenceMinutes","unpaidAbsenceMinutes"].includes(key):true);
 return <article className="accCard"><div className="accHead"><h3>Kadri in plače · DEMO</h3><span className="periodState open">{labels[status]}</span></div><div className="accBody">
 <p style={{fontSize:12,color:"var(--muted)"}}>Izključno lokalna simulacija. Vloge, urnik, tarife in odobritve so izmišljeni; ni API povezave, trajne evidence, neto plače, prispevkov, REK-O ali izplačila.</p>
 <div style={{display:"grid",gridTemplateColumns:"repeat(auto-fit,minmax(170px,1fr))",gap:10}}>
 <label>Zaposleni<select style={inputStyle} value={p.employee} disabled={status!=="draft"} onChange={e=>reset(e.target.value)}>{EMPLOYEES.map(v=><option key={v}>{v}</option>)}</select></label>
 <label>Obdobje<input style={inputStyle} readOnly value={p.month}/></label>
 <label>Urna postavka (cent)<input style={inputStyle} type="number" min={1} max={100000} step={1} value={p.hourlyCents} disabled={status!=="draft"} onChange={e=>setNumber("hourlyCents",e.target.value)}/></label>
 <label>Faktor nadur (10000 = 100 %)<input style={inputStyle} type="number" min={10000} max={30000} step={1} value={p.overtimeFactorBps} disabled={status!=="draft"} onChange={e=>setNumber("overtimeFactorBps",e.target.value)}/></label>
 </div>
 {["Delovni čas","Odsotnosti"].includes(view)&&<div style={{overflowX:"auto",marginTop:12}}><table style={{width:"100%",minWidth:480,borderCollapse:"collapse"}}><thead><tr><th scope="col">Dan</th>{shown.map(([k,label])=><th key={k} scope="col">{label} (min)</th>)}</tr></thead><tbody>{p.days.map((d,i)=><tr key={d.date}><th scope="row">{d.date.slice(-2)}.</th>{shown.map(([k,label])=><td key={k}><input aria-label={d.date+" "+label} style={inputStyle} type="number" min={0} max={1440} step={1} value={d[k]} disabled={k==="scheduledMinutes"?status!=="draft":status!=="sourceRegistered"} onChange={e=>updateDay(i,k,e.target.value)}/></td>)}</tr>)}</tbody></table></div>}
 {result&&<div className="accMetric" style={{gridTemplateColumns:"repeat(auto-fit,minmax(145px,1fr))",marginTop:12}}>{[["Redno delo",result.totals.regularMinutes+" min"],["Plačana odsotnost",result.totals.paidAbsenceMinutes+" min"],["Neplačana odsotnost",result.totals.unpaidAbsenceMinutes+" min"],["Nadure",result.totals.overtimeMinutes+" min"],["Osnova",money(result.baseCents)],["Nadure",money(result.overtimeCents)],["Ilustrativni bruto",money(result.grossCents)]].map(([label,v],i)=><div key={i}><small>{label}</small><b>{v}</b></div>)}</div>}
 {view==="Obračuni"&&result&&<p>Kontrolni predlog: strošek {money(result.grossCents)} / obveznost {money(result.grossCents)}. {status==="matched"?"Simulirano ujemanje.":"Brez dejanskega knjiženja."}</p>}
 <p style={{fontSize:12}}>Najprej v pogledu Delovni čas nastavi urnik, nato potrdi demo vir. Po potrditvi vnesi redne minute, odsotnosti in nadure; vsota rednih minut in odsotnosti mora biti enaka urniku.</p>
 {validation&&<p role="alert">{validation}</p>}{error&&<p role="alert">{error}</p>}
 <div style={{display:"flex",gap:8,flexWrap:"wrap"}}>{(actions[status]??[]).map(([a,label])=><button type="button" className="secondary" key={a} disabled={!result||(a==="match"&&result.grossCents===0)} onClick={()=>{try{setStatus(payrollTransition(status,a,p));setError("")}catch(e){setError(e.message)}}}>{label}</button>)}<button type="button" className="secondary" onClick={()=>reset(p.employee)}>Ponastavi demo</button></div>
 </div></article>;
}
