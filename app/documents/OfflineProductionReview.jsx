"use client";
import {useState} from "react";
import sample from "../../tests/fixtures/r82-production-review.json";
import {reviewProductionCase} from "./offlineProductionReview.mjs";
const money=n=>(n/100).toLocaleString("sl-SI",{style:"currency",currency:"EUR"});
export default function OfflineProductionReview(){
 const [comp,setComp]=useState(false),r=reviewProductionCase(sample,comp);
 const roles={material_stock:"Material",work_in_progress:"WIP",finished_goods:"Končni izdelki",labor_absorption:"Delo",overhead_absorption:"Režija"};
 return <section className="card panel" aria-label="Offline pregled proizvodnje" style={{marginTop:16,padding:16,border:"1px solid currentColor",borderRadius:12}}>
  <h2>Offline proizvodnja in storno · QA</h2><p>Vgrajen sintetični primer; brez omrežja ali poslovne baze.</p>
  <label>Stanje<select value={comp?"compensated":"posted"} onChange={e=>setComp(e.target.value==="compensated")} style={{width:"100%",minHeight:48,padding:8,background:"#13263a",color:"#ecf6ff"}}><option value="posted">Zaključena proizvodnja</option><option value="compensated">Predstavitev izvedenega storna</option></select></label>
  <p role="status">Material {money(r.materialCents)} · izdelki {money(r.outputCents)} · količina izdelkov {r.finishedPieces}</p>
  {r.positions.map((p,i)=><div key={i}>Material {i+1}: stanje {p.remainingPieces} kos</div>)}
  <div style={{overflowX:"auto"}}><table style={{width:"100%",fontSize:12,textAlign:"left"}}><thead><tr><th>Kontna vloga</th><th>Neto EUR</th></tr></thead><tbody>{r.rows.map(x=><tr key={x.role}><td>{roles[x.role]}</td><td>{money(x.netCents)}</td></tr>)}</tbody></table></div>
  <small>Le pregled. Knjiženje, sprememba zalog in sinhronizacija niso na voljo.</small>
 </section>;
}
