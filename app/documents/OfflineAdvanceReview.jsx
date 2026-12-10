"use client";
import {useState} from "react";
import sample from "../../tests/fixtures/r66-advance-clearing.json";
import {reviewAdvanceCase} from "./offlineAdvanceReview.mjs";
const titles=["Prvotni račun","Obračun avansa","Poravnava preostanka","Storno obračuna","Dodatna poravnava"];
const types={clear:"Obračun avansa",payment:"Razporeditev plačila",reverse:"Storno obračuna"};
const money=n=>(n/100).toLocaleString("sl-SI",{style:"currency",currency:"EUR"});
export default function OfflineAdvanceReview(){
 const [step,setStep]=useState(0);
 const review=reviewAdvanceCase(sample,step);
 return <section className="card panel" aria-label="Offline pregled avansa in storna" style={{marginTop:16,padding:16,border:"1px solid currentColor",borderRadius:12}}>
  <h2>Offline pregled avansa in storna</h2>
  <p>Vgrajen sintetični primer; brez dostopa do poslovne baze ali omrežja.</p>
  <label>Faza primera<select value={step} onChange={e=>setStep(Number(e.target.value))} style={{width:"100%",minHeight:48,padding:8,background:"#13263a",color:"#ecf6ff"}}>{titles.map((v,i)=><option key={i} value={i}>{v}</option>)}</select></label>
  <p role="status"><strong>Preostala terjatev: {money(review.remainingCents)}</strong></p>
  <div>Račun {money(review.grossCents)} · obračunan avans {money(review.clearedCents)} · razporejena plačila {money(review.paidCents)}</div>
  {review.history.map(s=><div key={s.step} style={{padding:"10px 0",borderTop:"1px solid currentColor",fontSize:13}}><b>{types[s.kind]}</b> · {money(s.amountCents)}<div>Preostanek {money(s.remainingCents)}</div></div>)}
  <small>Storno ne pomeni vračila denarja. Knjiženje, plačevanje in sinhronizacija niso na voljo.</small>
 </section>;
}
