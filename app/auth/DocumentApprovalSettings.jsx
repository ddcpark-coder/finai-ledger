"use client";
import {useEffect,useRef,useState} from "react";
import {fetchDocumentApprovalSettings,saveDocumentApprovalSettings} from "../lib/authGateway";

const labels={incoming_invoice:"Prejeti računi",issued_invoice:"Izdani računi",credit_note:"Dobropisi",advance_invoice:"Avansni računi",quote:"Ponudbe",proforma_invoice:"Predračuni",sales_order:"Prodajna naročila",purchase_order:"Nabavna naročila",delivery_note:"Dobavnice",receipt_note:"Prevzemnice",stock_transfer:"Medskladiščnice",inventory_count:"Inventurni dokumenti",work_order:"Delovni nalogi",production_order:"Proizvodni nalogi",expense_claim:"Potni in stroškovni zahtevki",contract:"Pogodbe",other_document:"Drugi dokumenti"};
const modes=["direct","approval_required"];
function valid(row,companyId){
  return row?.companyId===companyId&&Number.isSafeInteger(row.version)&&row.version>=0&&modes.includes(row.defaultMode)&&
    Array.isArray(row.documentTypes)&&row.documentTypes.every(t=>Object.hasOwn(labels,t))&&
    row.overrides!==null&&typeof row.overrides==="object"&&!Array.isArray(row.overrides)&&
    Object.entries(row.overrides).every(([t,m])=>row.documentTypes.includes(t)&&modes.includes(m));
}
export default function DocumentApprovalSettings({companyId}){
  const [policy,setPolicy]=useState(null),[notice,setNotice]=useState(""),[busy,setBusy]=useState(false);
  const generation=useRef(0),locked=useRef(false);
  const run=async fn=>{
    if(locked.current)return;
    locked.current=true;setBusy(true);setNotice("");
    const token=++generation.current;
    try{
      const data=await fn();
      if(token!==generation.current)return;
      if(!valid(data,companyId))throw new Error("Invalid policy");
      setPolicy(data);
      return true;
    }catch(error){
      if(token!==generation.current)return;
      setPolicy(null);setNotice(error.status===409?"Nastavitve so bile spremenjene drugje. Osveži in ponovi izbiro.":"Nastavitve niso na voljo ali dostop ni dovoljen.");
    }finally{if(token===generation.current){locked.current=false;setBusy(false);}}
  };
  const load=()=>run(async()=>{setPolicy(null);return (await fetchDocumentApprovalSettings(companyId))?.data;});
  useEffect(()=>{locked.current=false;load();return()=>{generation.current++;locked.current=false;};},[companyId]);
  const save=()=>run(async()=>{
    const reply=await saveDocumentApprovalSettings(companyId,{defaultMode:policy.defaultMode,overrides:policy.overrides,expectedVersion:policy.version});
    return reply?.data;
  });
  const selectStyle={width:"100%",minHeight:44,color:"inherit",background:"#121524"};
  return <section className="companyContext" aria-label="Nastavitve odobritev dokumentov">
    <h2>Odobritve dokumentov</h2>
    <p>Izberi notranji postopek za podjetje. Pravice, knjiženje in zakonske kontrole niso del te nastavitve.</p>
    <p>Razvojni pilot: nastavitev se shrani, posamezni moduli jo bodo upoštevali po vključitvi in preverjanju.</p>
    {policy&&<>
      <label>Privzeti način<select style={selectStyle} disabled={busy} value={policy.defaultMode}
        onChange={e=>setPolicy(p=>({...p,defaultMode:e.target.value}))}>
        <option value="direct">Brez dodatne odobritve</option><option value="approval_required">Z odobritvijo</option>
      </select></label>
      <details><summary>Izjeme po vrstah dokumentov</summary>
        {policy.documentTypes.map(type=><label key={type}>{labels[type]}<select style={selectStyle} disabled={busy}
          value={policy.overrides[type]??"inherit"} onChange={e=>{const value=e.target.value;setPolicy(p=>{
            const overrides={...p.overrides};if(value==="inherit")delete overrides[type];else overrides[type]=value;return {...p,overrides};
          });}}>
          <option value="inherit">Privzeti način podjetja</option><option value="direct">Brez dodatne odobritve</option>
          <option value="approval_required">Z odobritvijo</option>
        </select></label>)}
      </details>
      <button type="button" className="primary" disabled={busy} onClick={save}>Shrani nastavitve</button>
    </>}
    <button type="button" disabled={busy} onClick={load}>Ponovno naloži</button>
    <p aria-live="polite">{busy?"Preverjam …":notice||(policy?"Revizija nastavitve: "+policy.version:"")}</p>
  </section>;
}
