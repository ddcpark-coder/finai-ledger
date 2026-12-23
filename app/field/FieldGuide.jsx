"use client";
import {useState} from "react";
import {createSyntheticSyncClient,fieldSelection,retainLicensedModules} from "../documents/syntheticSyncClient.mjs";

const names={B04:"Poslovni partnerji",B11:"Dokumenti",B05:"Prodaja",D03:"Terensko delo"};
const next={
 queued:"Dogodek čaka na pošiljanje. Ohrani lokalno kopijo in po prijavi uporabi ročno pošiljanje. Ob prekinitvi ponovi z istim dogodkom.",
 conflict:"Različici sta različni. Z lokalno frazo primerjaj dokazili. Pred izbiro preveri čas, podpisnika in kontrolno vsoto. Ne briši vrste.",
 matched:"Kopiji se ujemata, potrditev za ta UUID pa manjka. Ne sklepaj, da je bil dogodek obdelan.",
 acknowledged:"Hramba je potrjena. Za navezavo na izdano listino preglej količine in preveri številko dobavnice ter lokalno dokazilo."
};

export function FieldGuide({companyId,queued,proof,reviewed,online,enabled}){
 const [level,setLevel]=useState(0);
 return <details className="card">
  <summary>FinAI Academy · pomoč pri dobavi</summary>
  <div className="row">{["Osnovno","Običajno","Napredno"].map((item,i)=>
   <button type="button" className={level===i?"":"secondary"} key={item} aria-pressed={level===i} onClick={()=>setLevel(i)}>{item}</button>)}</div>
  <p>{next[queued?.state]??(proof?"Zaključen podpis shrani z lokalno testno frazo. Za prenos uporabi šifriran izvoz.":"Začni z izbiro testnega podjetja in preveri postavke. Uporabi samo izmišljene podatke.")}</p>
  <p>{reviewed?"Količine so potrjene za ta pogled.":"Odpri pregled količin. Primerjaj predlog z vsako prikazano sliko in ga potrdi ali zavrni."}</p>
  <p>{!online?"Brez omrežja lahko pripraviš in šifrirano shraniš dokazilo.":enabled?"Ročna sinhronizacija zahteva veljavno lokalno sejo.":"V tej izdaji je povezava s testnim strežnikom izključena."}</p>
  <details><summary>Pregled količin / Quantity review</summary>
   <p>Popravi samo napačno prebrane številke. Za 5 m² lahko vpišeš 50000 cm². Če se izvirnik razlikuje od dobavnice, zavrni predlog in zahtevaj popravek listine.</p>
   <p lang="en">Correct recognition errors only. For 5 m² enter 50000 cm² or 5 m². Reject any discrepancy with the signed delivery note. Confirming storage never posts an invoice.</p>
   {level>0&&<p lang="en">Export encrypted evidence and keep the passphrase separate. On another device select the same company, import and verify the signature before discarding the original.</p>}
   {level===2&&<p lang="en">On conflict compare the event ID, revision and SHA256. Preserve both copies until the review is complete.</p>}
  </details>
  {level>0&&<>
   <h3>Prenos na drugo napravo</h3>
   <ol>
    <li>Shrani šifrirano dokazilo. Frazo hrani ločeno od datoteke.</li>
    <li>Uvrsti dokazilo v čakalno vrsto. Izvozi šifrirani paket pred menjavo naprave.</li>
    <li>Na drugi napravi izberi isto podjetje. Preveri, da je vrsta prazna, vnesi frazo in uvozi paket.</li>
    <li>Preveri številko dokumenta in stanje vrste. Ohrani izvirnik, dokler obnove ne preveriš.</li>
   </ol>
   <p>{companyId===1?"Za povezavo preveri 2 kos in 5 m² po vrstnem redu na izdani dobavnici. Potrditev ne knjiži.":"Za povezavo potrebuješ potrjeno hrambo in eno izdano dobavnico z ustreznimi količinami."}</p>
  </>}
  {level===2&&<p>Vsak dogodek ima UUID in pričakovano revizijo. Potrditev hrambe preveri tudi SHA256 ovojnice. Povezava z listino ponovno preveri različico in prstni odtis vira. Ta postopek ne knjiži računa in ne potrjuje pravne veljavnosti podpisa.</p>}
 </details>;
}

export function FieldModules({companyId,busy,online,perform}){
 const [state,setState]=useState(null);
 const [chosen,setChosen]=useState([]);
 const [message,setMessage]=useState("");
 const missing=state?fieldSelection(state,chosen):[];
 const disabled=!online||busy;
 function refresh(save){
  perform(async()=>{
   if(disabled)return;
   setMessage("");
   if(save&&(!state||missing.length||!window.confirm("Testno podjetje "+companyId+" · shranim terenski izbor: "+(chosen.join(", ")||"izključeno")+"?")))return;
   try{
    const result=await createSyntheticSyncClient().fieldModules(companyId,save?{enabled:chosen,version:state.version}:null);
    setState(result);setChosen(result.enabled);
    setMessage(save?"Izbor je shranjen.":"Prikazan je trenutni izbor.");
   }catch(error){
    setState(null);setChosen([]);
    setMessage(error.status===409?"Izbor se je spremenil. Ponovno preberi nastavitve.":error.message);
   }
  });
 }
 return <details className="card">
  <summary>Terenski moduli · skrbniški preizkus</summary>
  <p>Izbor za testno podjetje {companyId} velja za povezovanje dobavnic. Potrebna sta dvostopenjska prijava in dovoljenje za nastavitve.</p>
  <button type="button" className="secondary" disabled={disabled} onClick={()=>refresh(false)}>Preberi nastavitve modulov</button>
  {state&&<>
   <p>Različica {state.version}. Izključi odvisne module pred odstranitvijo njihovih pogojev.</p>
   {Object.keys(names).map(id=><label key={id} className="check"><input type="checkbox"
    checked={chosen.includes(id)} disabled={disabled||(!state.licensed.includes(id)&&!chosen.includes(id))}
    onChange={e=>setChosen(e.target.checked?[...chosen,id]:chosen.filter(x=>x!==id))}/>
    {id} · {names[id]}{state.licensed.includes(id)?"":" · ni upravičenja"}</label>)}
   {missing.length>0&&<p role="alert">Preveri odvisnosti ali licenco za {missing.join(", ")}.</p>}
   {missing.length>0&&<button type="button" disabled={disabled} onClick={()=>{
    setChosen(retainLicensedModules(state,chosen));
    setMessage("Predlog očiščen. Pred shranjevanjem preveri preostale module.");
   }}>Iz predloga odstrani module brez licence ali pogojev</button>}
   <button type="button" disabled={disabled||missing.length>0||[...chosen].sort().join()===state.enabled.join()} onClick={()=>refresh(true)}>Shrani izbor modulov</button>
  </>}
  <p role="status">{message}</p>
 </details>;
}

export function FieldJournal({companyId,busy,online,perform}){
 const [id,setId]=useState("");
 const [status,setStatus]=useState("");
 function review(){
  perform(async()=>{
   setStatus("");
   try{
    const journal=await createSyntheticSyncClient().reviewJournal(companyId,Number(id),r=>
     window.confirm([
      "Potrditev testne knjižbe · podjetje "+r.company+" · pregledovalec "+r.actor,
      r.document+" · dobavnica "+r.delivery+" · dokazilo v"+r.receipt_version,
      "SHA256 "+r.receipt_digest,
      "Račun "+r.number+" · obdobje "+r.period,
      "Terjatev 9104 "+r.gross+" EUR · prihodek 9105 "+r.net+" EUR · DDV 9106 "+r.vat+" EUR",
      "Potrjujem pregled in knjiženje v testno glavno knjigo?"
     ].join("\n")));
    setStatus(journal===null?"Pregled preklican.":"Testna temeljnica "+journal+" je knjižena.");
   }catch(error){setStatus(error.message+" Pred ponovitvijo preveri dnevnik.")}
  });
 }
 return <details className="card">
  <summary>Pregled knjiženja · ločen preizkus</summary>
  <p>Za drugega pregledovalca v pomnilniškem testnem okolju. Samo izdani računi v kosih s povezanim dokazilom. Brez samodejnega pošiljanja.</p>
  <label>ID izdanega računa QA<input value={id} disabled={busy} inputMode="numeric" maxLength={12}
    onChange={event=>{setId(event.target.value);setStatus("")}}/></label>
  <button type="button" disabled={busy||!online||companyId===1||!/^[1-9]\d{0,11}$/.test(id)} onClick={review}>Preglej pred knjiženjem</button>
  <p role="status">{companyId===1?"Mešane enote še niso podprte za knjiženje.":status}</p>
 </details>;
}
