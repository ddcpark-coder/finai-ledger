"use client";
import {useEffect,useRef,useState} from "react";
import {fetchIssuedPilot,fetchIssuedPilotDraft,createIssuedPilotDraft,createIssuedPilotFromDelivery,editIssuedPilotDraft,confirmIssuedPilotAction} from "../lib/authGateway";

const positive=n=>Number.isSafeInteger(n)&&n>0;
const refOK=v=>typeof v==="string"&&/^SYN-OUT-[0-9]{1,12}$/.test(v);
const hashOK=v=>typeof v==="string"&&/^[a-f0-9]{64}$/.test(v);
const dateOK=v=>typeof v==="string"&&/^20[0-9]{2}-[0-9]{2}-[0-9]{2}$/.test(v);
const amountOK=v=>typeof v==="string"&&/^[0-9]{1,14}\.[0-9]{2}$/.test(v);
const emptyItem=()=>({quantity:1,unitCents:10000,taxPermille:220});
const itemOK=i=>positive(i.quantity)&&i.quantity<=10000&&positive(i.unitCents)&&i.unitCents<=100000000&&[0,95,220].includes(i.taxPermille);
const money=v=>Number(v).toLocaleString("sl-SI",{minimumFractionDigits:2,maximumFractionDigits:2})+" EUR";

export default function IssuedInvoicePilot({companyId,canWrite,canApprove,canReadOrders=false}){
  const view=canWrite?"write":"approve";
  const [rows,setRows]=useState([]),[partners,setPartners]=useState([]),[selected,setSelected]=useState(null);
  const [detail,setDetail]=useState(null),[form,setForm]=useState(null),[busy,setBusy]=useState(false),[notice,setNotice]=useState("");
  const generation=useRef(0),locked=useRef(false);
  const run=async fn=>{
    if(locked.current)return;
    locked.current=true;setBusy(true);setNotice("");
    const token=++generation.current,valid=()=>generation.current===token;
    try{await fn(valid);}
    catch{if(valid()){setDetail(null);setForm(null);setSelected(null);setNotice("Dejanje ni potrjeno. Osveži seznam; ne ponavljaj izdaje na slepo.");}}
    finally{if(valid()){locked.current=false;setBusy(false);}}
  };
  const load=async valid=>{
    const d=(await fetchIssuedPilot(companyId,view))?.data;
    if(!valid())return;
    if(d?.companyId!==companyId||d.syntheticOnly!==true||!Array.isArray(d.partnerIds)||d.partnerIds.length>50||
      !d.partnerIds.every(positive)||!Array.isArray(d.invoices)||d.invoices.length>100||
      !d.invoices.every(r=>positive(r.invoiceId)&&refOK(r.reference)&&d.partnerIds.includes(r.partnerId)&&
        (r.status==="draft"?r.number===null:r.status==="issued"&&refOK(r.number))))throw Error("Invalid workspace");
    setRows(d.invoices);setPartners(d.partnerIds);setSelected(null);setDetail(null);setForm(null);
  };
  useEffect(()=>{locked.current=false;run(load);return()=>{generation.current++;locked.current=false;};},[companyId,view]);
  const inspect=async(id,valid)=>{
    const d=(await fetchIssuedPilotDraft(companyId,id,view))?.data;
    if(!valid())return;
    if(d?.companyId!==companyId||d.invoiceId!==id||d.syntheticOnly!==true||d.status!=="draft"||
      !refOK(d.reference)||!hashOK(d.snapshot)||!positive(d.partnerId)||!dateOK(d.issueDate)||!dateOK(d.dueDate)||
      typeof d.requiresApproval!=="boolean"||typeof d.approvalRecorded!=="boolean"||typeof d.sourceLinked!=="boolean"||
      !Array.isArray(d.items)||d.items.length<1||d.items.length>100||!d.items.every(itemOK)||
      ![d.net,d.tax,d.gross].every(amountOK))throw Error("Invalid draft");
    setSelected(id);setDetail(d);setForm(null);
  };
  const choose=row=>run(async valid=>{
    setDetail(null);setForm(null);setSelected(row.invoiceId);
    if(row.status==="draft")await inspect(row.invoiceId,valid);
  });
  const create=()=>{
    setSelected(null);setDetail(null);setNotice("");
    setForm({partnerId:partners[0],reference:"",issueDate:"",dueDate:"",items:[emptyItem()]});
  };
  const createLinked=()=>{
    setSelected(null);setDetail(null);setNotice("");
    setForm({linked:true,deliveryId:"",reference:"",issueDate:"",dueDate:""});
  };
  const edit=()=>{
    setNotice("");
    setForm({partnerId:detail.partnerId,issueDate:detail.issueDate,dueDate:detail.dueDate,
      items:detail.items.map(i=>({...i})),snapshot:detail.snapshot,invoiceId:detail.invoiceId});
  };
  const save=e=>{
    e.preventDefault();
    run(async valid=>{
      if(form.linked){
        const d=(await createIssuedPilotFromDelivery(companyId,Number(form.deliveryId),form.reference,form.issueDate,form.dueDate))?.data;
        if(!valid())return;
        if(d?.companyId!==companyId||!positive(d.invoiceId)||d.syntheticOnly!==true||d.sourceLinked!==true||d.status!=="draft")throw Error("Unconfirmed conversion");
        await load(valid);if(valid()){await inspect(d.invoiceId,valid);if(valid())setNotice("Osnutek iz dobavnice je shranjen; postavke so prevzete s strežnika.");}
        return;
      }
      const {invoiceId,...payload}=form;
      if(!partners.includes(payload.partnerId)||!dateOK(payload.issueDate)||!dateOK(payload.dueDate)||
        payload.dueDate<payload.issueDate||!payload.items.length||!payload.items.every(itemOK)||
        (invoiceId?!hashOK(payload.snapshot):!refOK(payload.reference)))throw Error("Invalid form");
      const d=(await (invoiceId?editIssuedPilotDraft(companyId,invoiceId,payload):createIssuedPilotDraft(companyId,payload)))?.data;
      if(!valid())return;
      if(d?.companyId!==companyId||!positive(d.invoiceId)||(invoiceId&&d.invoiceId!==invoiceId)||d.syntheticOnly!==true||d.status!=="draft")throw Error("Unconfirmed save");
      await load(valid);if(valid()){await inspect(d.invoiceId,valid);if(valid())setNotice("Sintetični osnutek je shranjen.");}
    });
  };
  const action=(kind,id,snapshot=null)=>run(async valid=>{
    setForm(null);setDetail(null);
    const d=(await confirmIssuedPilotAction(companyId,id,kind,snapshot))?.data;
    if(!valid())return;
    const expected={approve:"approved",issue:"issued",simulate_delivery:"simulated"}[kind];
    if(d?.companyId!==companyId||d.invoiceId!==id||d.syntheticOnly!==true||d.status!==expected||d.sent!==false||d.posted!==false)throw Error("Unconfirmed action");
    await load(valid);
    if(valid())setNotice(kind==="approve"?"Odobritev je zabeležena. Ponovno odpri osnutek.":kind==="issue"?"Sintetični račun je izdan. Knjiženje ni izvedeno.":"Dostava simulirana. E-pošta ni poslana.");
  });
  const update=(key,value)=>setForm(f=>({...f,[key]:value}));
  const row=rows.find(r=>r.invoiceId===selected);
  return <section className="companyContext" aria-label="Sintetični izdani računi">
    <h2>Izdani računi · testni način</h2>
    <p>Izolirani osnutki na strežniku. Brez dejanske dostave, uradnih listin ali knjiženja.</p>
    <div style={{display:"flex",gap:8,flexWrap:"wrap"}}>
      <button type="button" disabled={busy} onClick={()=>run(load)}>Osveži seznam</button>
      {canWrite&&<button type="button" disabled={busy||!partners.length} onClick={create}>Nov testni račun</button>}
      {canWrite&&canReadOrders&&<button type="button" disabled={busy} onClick={createLinked}>Račun iz dobavnice</button>}
    </div>
    {!partners.length&&<p>Ni pripravljenega sintetičnega partnerja. Potrebna je lokalna testna priprava.</p>}
    <div style={{display:"grid",gap:6,marginTop:12,maxHeight:240,overflow:"auto"}}>
      {rows.map(r=><button type="button" key={r.invoiceId} disabled={busy} aria-pressed={selected===r.invoiceId} onClick={()=>choose(r)}>{r.reference} · {r.status==="draft"?"Osnutek":r.number}</button>)}
    </div>
    {form?.linked&&<form onSubmit={save}>
      <p>Partnerja in postavke prevzame strežnik iz celotne preverjene testne dobavnice.</p>
      <label>ID sintetične dobavnice<input required type="number" step={1} min={1} max={Number.MAX_SAFE_INTEGER} value={form.deliveryId} onChange={e=>update("deliveryId",e.target.value)}/></label>
      <label>Testna referenca (SYN-OUT-123)<input required maxLength={20} value={form.reference} onChange={e=>update("reference",e.target.value)}/></label>
      <label>Datum izdaje<input type="date" required value={form.issueDate} onChange={e=>update("issueDate",e.target.value)}/></label>
      <label>Rok plačila<input type="date" required value={form.dueDate} onChange={e=>update("dueDate",e.target.value)}/></label>
      <button type="submit" className="primary" disabled={busy}>Potrdi izdelavo iz dobavnice</button>
      <button type="button" disabled={busy} onClick={()=>setForm(null)}>Prekliči</button>
    </form>}
    {form&&!form.linked&&<form onSubmit={save}>
      {!form.invoiceId&&<label>Testna referenca (SYN-OUT-123)<input required maxLength={20} value={form.reference} onChange={e=>update("reference",e.target.value)}/></label>}
      <label>Testni partner<select required value={form.partnerId} disabled={busy} onChange={e=>update("partnerId",Number(e.target.value))}>{partners.map(id=><option key={id} value={id}>Sintetični partner #{id}</option>)}</select></label>
      <label>Datum izdaje<input type="date" required value={form.issueDate} onChange={e=>update("issueDate",e.target.value)}/></label>
      <label>Rok plačila<input type="date" required value={form.dueDate} onChange={e=>update("dueDate",e.target.value)}/></label>
      {form.items.map((item,i)=><fieldset key={i} style={{minWidth:0,border:"1px solid #50536b",margin:"8px 0",borderRadius:8}}>
        <legend>Postavka {i+1}</legend>
        {["quantity","unitCents","taxPermille"].map(key=><label key={key}>{({quantity:"Količina",unitCents:"Cena enote v centih",taxPermille:"Testni DDV (promili)"})[key]}
          {key==="taxPermille"?<select value={item[key]} onChange={e=>update("items",form.items.map((it,j)=>i===j?{...it,[key]:Number(e.target.value)}:it))}><option value={0}>0 %</option><option value={95}>9,5 %</option><option value={220}>22 %</option></select>:
          <input required type="number" step={1} min={1} max={key==="quantity"?10000:100000000} value={item[key]} onChange={e=>update("items",form.items.map((it,j)=>i===j?{...it,[key]:Number(e.target.value)}:it))}/>}
        </label>)}
        <button type="button" disabled={busy||form.items.length===1} onClick={()=>update("items",form.items.filter((_,j)=>j!==i))}>Odstrani postavko</button>
      </fieldset>)}
      <button type="button" disabled={busy||form.items.length>=100} onClick={()=>update("items",[...form.items,emptyItem()])}>Dodaj postavko</button>
      <button type="submit" className="primary" disabled={busy}>Shrani osnutek</button>
      <button type="button" disabled={busy} onClick={()=>setForm(null)}>Prekliči</button>
    </form>}
    {!form&&detail&&<div>
      <h3>{detail.reference}</h3>
      <p>Datum: {detail.issueDate} · Rok: {detail.dueDate}</p>
      <p>Neto {money(detail.net)} · testni DDV {money(detail.tax)} · skupaj {money(detail.gross)}</p>
      <p>{detail.requiresApproval?(detail.approvalRecorded?"Odobritev trenutnega osnutka je zabeležena.":"Zahtevana je notranja odobritev."):"Neposredna izdaja brez dodatne odobritve."}</p>
      <div style={{display:"grid",gap:8}}>
        {detail.sourceLinked===true&&<p>Osnutek je vezan na dobavnico; v tem pilotu ga ni mogoče urejati.</p>}
        {canWrite&&detail.sourceLinked===false&&<button type="button" disabled={busy} onClick={edit}>Uredi osnutek</button>}
        {canApprove&&detail.requiresApproval&&!detail.approvalRecorded&&<button type="button" disabled={busy} onClick={()=>action("approve",detail.invoiceId,detail.snapshot)}>Potrdi odobritev</button>}
        {canWrite&&(!detail.requiresApproval||detail.approvalRecorded)&&<button type="button" disabled={busy} onClick={()=>action("issue",detail.invoiceId,detail.snapshot)}>Potrdi testno izdajo</button>}
      </div>
    </div>}
    {!form&&row?.status==="issued"&&canWrite&&<button type="button" disabled={busy} onClick={()=>action("simulate_delivery",row.invoiceId)}>Potrdi simulacijo dostave</button>}
    <p aria-live="polite">{busy?"Preverjam …":notice}</p>
  </section>;
}
