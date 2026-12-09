"use client";
import {useState} from "react";
import sample from "../../tests/fixtures/r60-purchase-case.json";
import {reviewPurchaseCase} from "./offlinePurchaseReview.mjs";
const names={partial_receipt:"Delni prevzem",same_total_variance:"Odstopanje pri enakem znesku",matched:"Usklajeno naročilo",partial_payment:"Delna poravnava",settled:"Celotna poravnava"};
const status={variance:"Odstopanje",awaiting_receipts:"Čaka na prevzeme",matched:"Ujemanje"};
const money=n=>(n/100).toLocaleString("sl-SI",{style:"currency",currency:"EUR"});
export default function OfflinePurchaseReview(){
 const [stage,setStage]=useState("partial_receipt");
 const review=reviewPurchaseCase(sample,stage);
 return <section className="card panel" aria-label="Offline nabavni testni pregled" style={{marginTop:16,padding:16,border:"1px solid currentColor",borderRadius:12}}>
  <h2>Offline nabavni pregled</h2><p>Vgrajen sintetični učni primer, brez omrežja, brez dostopa do poslovne baze. Izberi fazo in preveri količine ter zneske.</p>
  <label>Faza primera<select value={stage} onChange={e=>setStage(e.target.value)} style={{width:"100%",minHeight:48,padding:8,background:"#13263a",color:"#ecf6ff"}}>{Object.entries(names).map(([k,v])=><option key={k} value={k}>{v}</option>)}</select></label>
  <p role="status"><strong>{status[review.status]} · {money(review.grossCents)}</strong></p>
  {review.lines.map(l=><div key={l.lineNo} style={{padding:"10px 0",borderTop:"1px solid currentColor",fontSize:13}}><b>Postavka {l.lineNo}</b> · naročeno {l.ordered} / prevzeto {l.received} / račun {l.invoiced}<div>Neto {money(l.netCents)} · DDV {money(l.taxCents)} · {l.variance?"Odstopanje":l.received!==l.ordered?"Delni prevzem":"Ujemanje"}</div></div>)}
  <p>Razporejeno: {money(review.allocatedCents)} · Preostanek: {review.remainingCents===null?"še ni registrirane obveznosti":money(review.remainingCents)}</p>
  <small>Samo simulacija. Knjiženje, plačevanje in sinhronizacija niso na voljo.</small>
 </section>;
}
