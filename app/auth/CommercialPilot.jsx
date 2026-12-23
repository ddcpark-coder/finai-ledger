"use client";
import {useEffect,useRef,useState} from "react";
import DeliveryScreenEvidence from "./DeliveryScreenEvidence";
import {fetchCommercialPilot,fetchCommercialDetail,saveCommercialDraft,deriveCommercialDraft,commercialAction,fetchDeliveryProgress,createPartialDelivery,cancelPartialDraft,revisePartialDraft,fetchOrderInvoiceProgress} from "../lib/authGateway";

const types=[
  {kind:"quote",label:"Ponudbe",prefix:"SYN-Q-",write:"quotes.write",approve:"quotes.approve"},
  {kind:"proforma_invoice",label:"Predračuni",prefix:"SYN-PF-",write:"quotes.write",approve:"quotes.approve",parent:"quote",read:"quotes.read"},
  {kind:"sales_order",label:"Prodajna naročila",prefix:"SYN-SO-",write:"orders.write",approve:"orders.approve",parent:"quote",read:"quotes.read"},
  {kind:"delivery_note",label:"Dobavnice",prefix:"SYN-DN-",write:"orders.write",approve:"orders.approve",parent:"sales_order",read:"orders.read"},
  {kind:"purchase_order",label:"Nabavna naročila",prefix:"SYN-PO-",write:"procurement.write",approve:"procurement.approve"},
];
const positive=n=>Number.isSafeInteger(n)&&n>0;
const dateOK=v=>typeof v==="string"&&/^20[0-9]{2}-[0-9]{2}-[0-9]{2}$/.test(v);
const hashOK=v=>typeof v==="string"&&/^[a-f0-9]{64}$/.test(v);
const numberOK=(v,t)=>typeof v==="string"&&v.startsWith(t.prefix)&&/^[0-9]{1,16}$/.test(v.slice(t.prefix.length));
const statuses={synthetic_draft:"Osnutek",synthetic_released:"Testno izdano",synthetic_accepted:"Sprejem simuliran",synthetic_cancelled:"Preklican"};
const unitOK=i=>i?.unit===undefined||i.unit==="kos"||i.unit==="m²";
const itemOK=i=>unitOK(i)&&positive(i?.quantity)&&i.quantity<=10000&&positive(i.unitCents)&&i.unitCents<=100000000&&[0,95,220].includes(i.taxPermille);
const money=v=>Number(v).toLocaleString("sl-SI",{minimumFractionDigits:2,maximumFractionDigits:2})+" EUR";
const amountOK=v=>typeof v==="string"&&/^[0-9]{1,14}\.[0-9]{2}$/.test(v);
const emptyItem=()=>({quantity:1,unitCents:10000,taxPermille:220});

export default function CommercialPilot({companyId,permissions}){
  const has=p=>permissions.includes(p);
  const available=types.filter(t=>has(t.write)||has(t.approve));
  const [kind,setKind]=useState(available[0]?.kind??"");
  const t=available.find(x=>x.kind===kind)??available[0];
  const [approveView,setApproveView]=useState(false);
  const canWrite=!!t&&has(t.write),canApprove=!!t&&has(t.approve);
  const view=canWrite&&(!approveView||!canApprove)?"write":"approve";
  const [rows,setRows]=useState([]),[partners,setPartners]=useState([]),[detail,setDetail]=useState(null),[form,setForm]=useState(null);
  const [busy,setBusy]=useState(false),[notice,setNotice]=useState(""),[progress,setProgress]=useState(null),[invoiceProgress,setInvoiceProgress]=useState(null);
  const generation=useRef(0),lock=useRef(false);
  const run=async fn=>{
    if(lock.current||!t)return;
    lock.current=true;setBusy(true);setNotice("");
    const token=++generation.current,valid=()=>generation.current===token;
    try{await fn(valid);}
    catch{if(valid()){setDetail(null);setForm(null);setNotice("Dejanje ni potrjeno. Osveži seznam; ne ponavljaj izdaje na slepo.");}}
    finally{if(valid()){lock.current=false;setBusy(false);}}
  };
  const load=async valid=>{
    const d=(await fetchCommercialPilot(companyId,t.kind,view))?.data;
    if(!valid())return;
    if(d?.companyId!==companyId||d.kind!==t.kind||d.syntheticOnly!==true||
       !Array.isArray(d.partnerIds)||d.partnerIds.length>50||!d.partnerIds.every(positive)||
       !Array.isArray(d.documents)||d.documents.length>100||!d.documents.every(r=>positive(r.documentId)&&
       numberOK(r.number,t)&&d.partnerIds.includes(r.partnerId)&&Object.hasOwn(statuses,r.status)&&
       (r.status!=="synthetic_accepted"||t.kind==="quote")&&(r.status!=="synthetic_cancelled"||t.kind==="delivery_note")))throw Error("Invalid commercial workspace");
    setRows(d.documents);setPartners(d.partnerIds);setDetail(null);setForm(null);setProgress(null);setInvoiceProgress(null);
  };
  useEffect(()=>{
    generation.current++;lock.current=false;setRows([]);setPartners([]);setDetail(null);setForm(null);setProgress(null);setInvoiceProgress(null);
    if(t)run(load);
    return()=>{generation.current++;lock.current=false;};
  },[companyId,t?.kind,view]);
  const inspect=async(id,valid)=>{
    const d=(await fetchCommercialDetail(companyId,t.kind,id,view))?.data;
    if(!valid())return;
    if(d?.companyId!==companyId||d.kind!==t.kind||d.documentId!==id||d.syntheticOnly!==true||
       !numberOK(d.number,t)||!Object.hasOwn(statuses,d.status)||!positive(d.partnerId)||!dateOK(d.date)||
       (d.until!==null&&!dateOK(d.until))||typeof d.editable!=="boolean"||typeof d.approvalRecorded!=="boolean"||
       (d.partialAllocation!==null&&(t.kind!=="delivery_note"||!Array.isArray(d.partialAllocation)||d.partialAllocation.length<1||d.partialAllocation.length>100||!d.partialAllocation.every(q=>Number.isSafeInteger(q)&&q>=0&&q<=10000)||!d.partialAllocation.some(q=>q>0)))||
       (d.replacesId!==null&&(t.kind!=="delivery_note"||!positive(d.replacesId)))||
       (t.parent?!positive(d.sourceId):d.sourceId!==null)||d.sent!==false||d.posted!==false||
       (d.status==="synthetic_draft"?(!hashOK(d.snapshot)||typeof d.requiresApproval!=="boolean"):
         (d.snapshot!==null||d.requiresApproval!==null))||
       !Array.isArray(d.items)||d.items.length<1||d.items.length>100||
       (t.kind==="delivery_note"?(d.totals!==null||!d.items.every(i=>unitOK(i)&&positive(i.quantity)&&i.quantity<=10000)):
        (!d.items.every(itemOK)||!d.totals||!["net_amount","tax_amount","gross_amount"].every(k=>amountOK(d.totals[k])))))
      throw Error("Invalid commercial detail");
    setDetail(d);setForm(null);setProgress(null);setInvoiceProgress(null);
  };
  const create=()=>{
    setDetail(null);setNotice("");
    setForm(t.parent?{derive:true,sourceId:"",date:""}:{partnerId:partners[0],reference:"",date:"",until:"",items:[emptyItem()]});
  };
  const partial=()=>{
    setDetail(null);setProgress(null);setInvoiceProgress(null);setNotice("");
    setForm({partial:true,sourceId:"",reference:"",date:"",allocation:null});
  };
  const readProgress=(id,forForm=false)=>run(async valid=>{
    if(!positive(id))throw Error("Invalid order");
    const d=(await fetchDeliveryProgress(companyId,id))?.data;
    if(!valid())return;
    if(d?.companyId!==companyId||d.salesOrderId!==id||d.syntheticOnly!==true||
       ![null,"whole","partial"].includes(d.mode)||!Array.isArray(d.lines)||d.lines.length<1||d.lines.length>100||
       !d.lines.every((l,i)=>l.lineNo===i+1&&positive(l.ordered)&&l.ordered<=10000&&
          [l.reservedDraft,l.released,l.remaining,l.notYetReleased].every(n=>Number.isSafeInteger(n)&&n>=0)&&
          l.reservedDraft+l.released+l.remaining===l.ordered&&l.notYetReleased===l.ordered-l.released))
      throw Error("Invalid progress");
    setProgress(d);
    if(forForm)setForm(f=>f?.partial&&Number(f.sourceId)===id?{...f,allocation:d.lines.map(()=>0)}:null);
  });
  const readInvoiceProgress=()=>run(async valid=>{
    const id=detail.documentId;
    const d=(await fetchOrderInvoiceProgress(companyId,id))?.data;
    if(!valid())return;
    if(d?.companyId!==companyId||d.salesOrderId!==id||d.syntheticOnly!==true||
       ![d.releasedDeliveries,d.draftInvoices,d.issuedInvoices,d.withoutInvoice].every(n=>Number.isSafeInteger(n)&&n>=0&&n<=100)||
       d.draftInvoices+d.issuedInvoices+d.withoutInvoice!==d.releasedDeliveries||
       !Array.isArray(d.invoices)||d.invoices.length!==d.draftInvoices+d.issuedInvoices||
       !d.invoices.every(x=>positive(x.invoiceId)&&positive(x.deliveryId)&&["draft","issued"].includes(x.status)&&
         typeof x.reference==="string"&&/^SYN-OUT-[0-9]{1,12}$/.test(x.reference)&&
         (x.status==="draft"?x.number===null:typeof x.number==="string"&&/^SYN-OUT-[0-9]{1,12}$/.test(x.number))))
       throw Error("Invalid invoice progress");
    setInvoiceProgress(d);
  });
  const revise=()=>run(async valid=>{
    const old=detail;
    const d=(await fetchDeliveryProgress(companyId,old.sourceId))?.data;
    if(!valid())return;
    if(d?.companyId!==companyId||d.salesOrderId!==old.sourceId||d.syntheticOnly!==true||d.mode!=="partial"||
       !Array.isArray(d.lines)||d.lines.length!==old.partialAllocation.length||
       !d.lines.every((l,i)=>l.lineNo===i+1&&positive(l.ordered)&&l.ordered<=10000&&
          [l.remaining,l.reservedDraft,l.released].every(n=>Number.isSafeInteger(n)&&n>=0)&&
          l.remaining+l.reservedDraft+l.released===l.ordered&&l.reservedDraft>=old.partialAllocation[i]))
       throw Error("Invalid revision progress");
    setProgress({...d,lines:d.lines.map((l,i)=>({...l,remaining:l.remaining+old.partialAllocation[i]}))});
    setForm({partial:true,revisionId:old.documentId,snapshot:old.snapshot,sourceId:String(old.sourceId),
      reference:"",date:old.date,allocation:[...old.partialAllocation]});
  });
  const cancelDraft=()=>run(async valid=>{
    const id=detail.documentId;
    const d=(await cancelPartialDraft(companyId,id,detail.snapshot,"no_longer_needed"))?.data;
    if(!valid())return;
    if(d?.companyId!==companyId||d.documentId!==id||d.kind!=="delivery_note"||d.status!=="synthetic_cancelled"||
       d.syntheticOnly!==true||d.sent!==false||d.posted!==false)throw Error("Unconfirmed cancellation");
    await load(valid);if(valid())setNotice("Osnutek preklican. Količine so sproščene; revizijska sled je ohranjena.");
  });
  const edit=()=>{
    setNotice("");
    setForm({id:detail.documentId,snapshot:detail.snapshot,date:detail.date,until:detail.until,items:detail.items.map(i=>({...i}))});
  };
  const update=(key,value)=>setForm(f=>({...f,[key]:value}));
  const save=e=>{
    e.preventDefault();
    run(async valid=>{
      let d;
      if(form.partial){
        if(!progress||progress.salesOrderId!==Number(form.sourceId)||progress.mode==="whole"||!Array.isArray(form.allocation)||
          form.allocation.length!==progress.lines.length||!form.allocation.every((q,i)=>Number.isSafeInteger(q)&&q>=0&&q<=progress.lines[i].remaining))throw Error("Invalid allocation");
        d=(await (form.revisionId?revisePartialDraft(companyId,form.revisionId,form.snapshot,form.reference,form.date,form.allocation):createPartialDelivery(companyId,Number(form.sourceId),form.reference,form.date,form.allocation)))?.data;
        if(form.revisionId&&d?.replacesId!==form.revisionId)throw Error("Unconfirmed revision");
      }else if(form.derive){
        d=(await deriveCommercialDraft(companyId,t.kind,Number(form.sourceId),form.date))?.data;
      }else{
        const {id,...payload}=form;
        if(!dateOK(payload.date)||!dateOK(payload.until)||payload.until<payload.date||
          !Array.isArray(payload.items)||!payload.items.length||payload.items.length>100||!payload.items.every(itemOK)||
          (id?!hashOK(payload.snapshot):!partners.includes(payload.partnerId)||!/^[0-9]{1,12}$/.test(payload.reference)))
          throw Error("Invalid draft");
        d=(await saveCommercialDraft(companyId,t.kind,id??null,payload))?.data;
      }
      if(!valid())return;
      if(d?.companyId!==companyId||d.kind!==t.kind||!positive(d.documentId)||d.syntheticOnly!==true||
        (form.id&&d.documentId!==form.id)||!hashOK(d.snapshot))throw Error("Unconfirmed save");
      await load(valid);if(valid()){await inspect(d.documentId,valid);if(valid())setNotice("Sintetični osnutek shranjen.");}
    });
  };
  const action=kindAction=>run(async valid=>{
    const id=detail.documentId,snapshot=kindAction==="simulate_acceptance"?null:detail.snapshot;
    const d=(await commercialAction(companyId,t.kind,id,kindAction,snapshot))?.data;
    if(!valid())return;
    const expected={approve:"approved",release:"synthetic_released",simulate_acceptance:"synthetic_accepted"}[kindAction];
    if(d?.companyId!==companyId||d.kind!==t.kind||d.documentId!==id||d.syntheticOnly!==true||d.sent!==false||
       d.posted!==false||d.status!==expected)throw Error("Unconfirmed action");
    await load(valid);if(valid())setNotice(kindAction==="approve"?"Odobritev shranjena. Ponovno odpri dokument.":
      kindAction==="release"?"Testna izdaja potrjena. Dokument ni poslan.":"Sprejem simuliran; ne gre za dejanski sprejem kupca.");
  });
  if(!t)return null;
  return <section className="companyContext" aria-label="Sintetični poslovni dokumenti">
    <h2>Poslovni dokumenti · testni način</h2>
    <p>Ponudba → predračun ali naročilo → dobavnica → račun. Brez dejanske dostave, podpisa in knjiženja.</p>
    <label>Vrsta dokumenta<select disabled={busy} value={t.kind} onChange={e=>{setKind(e.target.value);setApproveView(false);}}>{available.map(x=><option key={x.kind} value={x.kind}>{x.label}</option>)}</select></label>
    {canWrite&&canApprove&&<label>Pogled<select disabled={busy} value={view} onChange={e=>setApproveView(e.target.value==="approve")}><option value="write">Izdelava in izdaja</option><option value="approve">Odobritve</option></select></label>}
    <div style={{display:"flex",gap:8,flexWrap:"wrap"}}>
      <button type="button" disabled={busy} onClick={()=>run(load)}>Osveži seznam</button>
      {view==="write"&&<button type="button" disabled={busy||(t.parent?!has(t.read):!partners.length)} onClick={create}>{t.parent?"Izdelaj iz vira":"Nov osnutek"}</button>}
    </div>
    {view==="write"&&t.kind==="delivery_note"&&has("orders.read")&&<button type="button" disabled={busy} onClick={partial}>Nova delna dobavnica</button>}
    <div style={{display:"grid",gap:6,marginTop:12,maxHeight:240,overflow:"auto"}}>
      {rows.map(r=><button type="button" key={r.documentId} disabled={busy} aria-pressed={detail?.documentId===r.documentId} onClick={()=>run(v=>inspect(r.documentId,v))}>{r.number} · ID {r.documentId} · {statuses[r.status]}</button>)}
      {!rows.length&&!busy&&<p>Ni testnih dokumentov za ta pogled.</p>}
    </div>
    {form?.partial&&<form onSubmit={save}>
      <label>ID naročila<input required type="number" step={1} min={1} max={Number.MAX_SAFE_INTEGER} disabled={busy||!!form.revisionId} value={form.sourceId} onChange={e=>{setProgress(null);setInvoiceProgress(null);setForm(f=>({...f,sourceId:e.target.value,allocation:null}));}}/></label>
      <button type="button" disabled={busy||!!form.revisionId||!positive(Number(form.sourceId))} onClick={()=>readProgress(Number(form.sourceId),true)}>Preveri preostale količine</button>
      <label>Številčni del testne reference<input required maxLength={12} pattern="[0-9]{1,12}" disabled={busy} value={form.reference} onChange={e=>update("reference",e.target.value)}/></label>
      <label>Datum dobavnice<input type="date" required disabled={busy} value={form.date} onChange={e=>update("date",e.target.value)}/></label>
      {progress?.mode==="whole"&&<p>Naročilo že ima celotno dobavnico.</p>}
      {progress&&form.allocation&&progress.mode!=="whole"&&progress.lines.map((l,i)=><label key={l.lineNo}>Postavka {l.lineNo} (razpoložljivo {l.remaining})<input type="number" min={0} max={l.remaining} step={1} required disabled={busy} value={form.allocation[i]} onChange={e=>update("allocation",form.allocation.map((q,j)=>i===j?Number(e.target.value):q))}/></label>)}
      <button type="submit" className="primary" disabled={busy||!form.allocation?.some(q=>q>0)||progress?.mode==="whole"}>{form.revisionId?"Potrdi nadomestni osnutek":"Potrdi delno dobavnico"}</button>
      <button type="button" disabled={busy} onClick={()=>{setForm(null);setProgress(null);setInvoiceProgress(null);}}>Prekliči</button>
    </form>}
    {form&&!form.partial&&<form onSubmit={save}>
      {form.derive?<label>ID izvornega dokumenta ({types.find(x=>x.kind===t.parent)?.label})<input required type="number" step={1} min={1} max={Number.MAX_SAFE_INTEGER} value={form.sourceId} onChange={e=>update("sourceId",e.target.value)}/></label>:
      !form.id&&<><label>Številčni del testne reference<input required maxLength={12} pattern="[0-9]{1,12}" value={form.reference} onChange={e=>update("reference",e.target.value)}/></label>
      <label>Sintetični partner<select required value={form.partnerId} onChange={e=>update("partnerId",Number(e.target.value))}>{partners.map(id=><option key={id} value={id}>Testni partner #{id}</option>)}</select></label></>}
      <label>Datum dokumenta<input type="date" required value={form.date} onChange={e=>update("date",e.target.value)}/></label>
      {!form.derive&&<>
        <label>Veljavnost / pričakovana dobava<input type="date" required value={form.until} onChange={e=>update("until",e.target.value)}/></label>
        {form.items.map((item,i)=><fieldset key={i} style={{minWidth:0,border:"1px solid currentColor",margin:"8px 0",borderRadius:8}}>
          <legend>Postavka {i+1}</legend>
          {["quantity","unitCents"].map(k=><label key={k}>{k==="quantity"?"Količina":"Cena enote v centih"}<input required type="number" min={1} step={1} max={k==="quantity"?10000:100000000} value={item[k]} onChange={e=>update("items",form.items.map((x,j)=>i===j?{...x,[k]:Number(e.target.value)}:x))}/></label>)}
          {t.kind==="quote"&&<label>Merska enota<select value={item.unit??"kos"} onChange={e=>update("items",form.items.map((x,j)=>i===j?{...x,unit:e.target.value}:x))}>
            <option value="kos">kos</option><option value="m²">m²</option>
          </select></label>}
          <label>Testni DDV<select value={item.taxPermille} onChange={e=>update("items",form.items.map((x,j)=>i===j?{...x,taxPermille:Number(e.target.value)}:x))}><option value={0}>0 %</option><option value={95}>9,5 %</option><option value={220}>22 %</option></select></label>
          <button type="button" disabled={busy||form.items.length===1} onClick={()=>update("items",form.items.filter((_,j)=>j!==i))}>Odstrani postavko</button>
        </fieldset>)}
        <button type="button" disabled={busy||form.items.length>=100} onClick={()=>update("items",[...form.items,emptyItem()])}>Dodaj postavko</button>
      </>}
      <button type="submit" className="primary" disabled={busy}>{form.derive?"Potrdi izdelavo iz vira":"Shrani osnutek"}</button>
      <button type="button" disabled={busy} onClick={()=>setForm(null)}>Prekliči</button>
    </form>}
    {!form&&detail&&<div>
      <h3>{detail.number} · {statuses[detail.status]}</h3>
      <p>ID {detail.documentId} · Partner #{detail.partnerId} · {detail.date}{detail.until?" – "+detail.until:""}</p>
      {detail.sourceId&&<p>Izvorni dokument #{detail.sourceId}</p>}
      {detail.replacesId&&<p>Nadomešča osnutek #{detail.replacesId}</p>}
      <div style={{overflowX:"auto"}}><table><thead><tr><th>Postavka</th><th>Količina</th>{detail.totals&&<><th>Cena/enoto</th><th>Testni DDV</th></>}</tr></thead><tbody>
        {detail.items.map((item,i)=><tr key={i}><td>{i+1}</td><td>{item.quantity} {item.unit??"kos"}</td>{detail.totals&&<><td>{money(item.unitCents/100)}</td><td>{item.taxPermille/10} %</td></>}</tr>)}
      </tbody></table></div>
      {detail.items.some(x=>x.unit==="m²")&&<p>Pregled mešanih enot omogoča povezavo dokazila. Knjiženje v kosovno zalogo in pretvorba v račun sta za m² izključena.</p>}
      {detail.totals&&<p>Neto {money(detail.totals.net_amount)} · DDV {money(detail.totals.tax_amount)} · skupaj {money(detail.totals.gross_amount)}</p>}
      {detail.status==="synthetic_draft"&&<><p>{detail.requiresApproval?(detail.approvalRecorded?"Odobritev zabeležena.":"Zahtevana notranja odobritev."):"Neposredna izdaja brez dodatne odobritve."}</p>
        {view==="write"&&t.kind==="delivery_note"&&detail.partialAllocation&&has("orders.read")&&<div style={{display:"flex",gap:8,flexWrap:"wrap"}}><button type="button" disabled={busy} onClick={revise}>Pripravi nadomestni osnutek</button><button type="button" disabled={busy} onClick={cancelDraft}>Potrdi preklic osnutka</button></div>}
        {view==="write"&&detail.editable&&<button type="button" disabled={busy} onClick={edit}>Uredi osnutek</button>}
        {canApprove&&detail.requiresApproval&&!detail.approvalRecorded&&<button type="button" disabled={busy} onClick={()=>action("approve")}>Potrdi odobritev</button>}
        {view==="write"&&(!detail.requiresApproval||detail.approvalRecorded)&&<button type="button" disabled={busy} onClick={()=>action("release")}>Potrdi testno izdajo</button>}
      </>}
      {view==="write"&&t.kind==="quote"&&detail.status==="synthetic_released"&&<button type="button" disabled={busy} onClick={()=>action("simulate_acceptance")}>Simuliraj sprejem kupca</button>}
      {view==="write"&&t.kind==="sales_order"&&detail.status==="synthetic_released"&&has("orders.read")&&<button type="button" disabled={busy} onClick={()=>readProgress(detail.documentId)}>Pregled realizacije količin</button>}
      {progress&&t.kind==="sales_order"&&progress.salesOrderId===detail.documentId&&<div style={{overflowX:"auto"}}><table><thead><tr><th>Postavka</th><th>Naročeno</th><th>Osnutki</th><th>Testno izdano</th><th>Prosto</th></tr></thead><tbody>{progress.lines.map(l=><tr key={l.lineNo}><td>{l.lineNo}</td><td>{l.ordered}</td><td>{l.reservedDraft}</td><td>{l.released}</td><td>{l.remaining}</td></tr>)}</tbody></table></div>}
      {view==="write"&&t.kind==="sales_order"&&detail.status==="synthetic_released"&&has("orders.read")&&has("invoices.write")&&<button type="button" disabled={busy} onClick={readInvoiceProgress}>Pregled fakturiranja</button>}
      {invoiceProgress&&t.kind==="sales_order"&&invoiceProgress.salesOrderId===detail.documentId&&<div>
        <p>Testno izdane dobavnice: {invoiceProgress.releasedDeliveries} · Osnutki računov: {invoiceProgress.draftInvoices} · Izdani testni računi: {invoiceProgress.issuedInvoices} · Brez računa: {invoiceProgress.withoutInvoice}</p>
        <div style={{display:"flex",height:8,borderRadius:4,overflow:"hidden",background:"#666"}} aria-hidden="true">
          {invoiceProgress.releasedDeliveries>0&&<><span style={{background:"#238636",width:(100*invoiceProgress.issuedInvoices/invoiceProgress.releasedDeliveries)+"%"}}/><span style={{background:"#d29922",width:(100*invoiceProgress.draftInvoices/invoiceProgress.releasedDeliveries)+"%"}}/></>}
        </div>
        <ul>{invoiceProgress.invoices.map(x=><li key={x.invoiceId}>Dobavnica #{x.deliveryId} → {x.number??x.reference} · {x.status==="draft"?"Osnutek":"Testno izdan račun"}</li>)}</ul>
      </div>}
      {view==="write"&&t.kind==="delivery_note"&&detail.status==="synthetic_released"&&has("orders.read")&&
        <DeliveryScreenEvidence key={companyId+":"+detail.documentId} companyId={companyId} deliveryId={detail.documentId}/>}
      {view==="write"&&t.kind==="delivery_note"&&detail.status==="synthetic_released"&&<p>V modulu Izdani računi uporabi »Račun iz dobavnice« in ID {detail.documentId}.</p>}
    </div>}
    <p aria-live="polite">{busy?"Preverjam …":notice}</p>
  </section>;
}
