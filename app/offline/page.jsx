"use client";
import OfflinePurchaseReview from "../procurement/OfflinePurchaseReview";
import OfflineAdvanceReview from "../documents/OfflineAdvanceReview";
import OfflineProductionReview from "../documents/OfflineProductionReview";

import { useEffect, useRef, useState } from "react";

import BusinessBriefCompact from "../next11/BusinessBriefCompact";

const protocol = "finai.offline.v1";
const modules = [["overview","Nadzorna plošča","▦"],["drafts","Dokumenti in osnutki","▤"],["delivery","Dobavnice in mobilni uvoz","⇄"],["purchase","Nabava","↓"],["advance","Avansi","€"],["production","Proizvodnja","⚙"],["ledger","Računovodstvo","≡"],["sales","Prodaja","↗"],["stock","Zaloge","□"],["crm","CRM","◇"]];
const css = [
  ".offline{min-height:100vh;color:var(--finai-offline-text);background:radial-gradient(ellipse at 85% 0%,#1b466450,transparent 45%),var(--finai-offline-bg);font-family:Inter,system-ui,Segoe UI,sans-serif;padding:40px 24px}",
  ".offline{display:grid;grid-template-columns:224px minmax(0,1fr);gap:24px;padding:20px}.offline.collapsed{grid-template-columns:56px minmax(0,1fr)}.offline .sidebar{position:sticky;top:16px;align-self:start;display:flex;flex-direction:column;gap:6px;border-right:1px solid var(--finai-offline-line);padding-right:10px}.offline .sidebar button{text-align:left;background:transparent;color:var(--finai-offline-text);padding:11px 9px;border-radius:4px;display:flex;gap:10px;align-items:center}.offline .sidebar button[aria-current=page]{background:var(--finai-offline-button);color:var(--finai-offline-button-text)}.offline .sidebar button:focus-visible{outline:2px solid var(--finai-offline-accent)}.offline .sidebar .nav-icon{min-width:20px;text-align:center}.offline .wrap{width:100%;min-width:0}.offline .bar{margin-bottom:24px!important}.offline [hidden]{display:none!important}@media(max-width:750px){.offline{grid-template-columns:56px minmax(0,1fr);gap:10px;padding:10px}.offline .nav-label{display:none}}",
  ".offline.light{--finai-offline-bg:#f3f6f8;--finai-offline-text:#172d3a;--finai-offline-accent:#14676b;--finai-offline-brand:#14676b;--finai-offline-intro:#365564;--finai-offline-panel-start:#ffffff;--finai-offline-panel-end:#edf3f5;--finai-offline-line:#c5d5dc;--finai-offline-input:#ffffff;--finai-offline-input-line:#a9bec8;--finai-offline-button:#17636a;--finai-offline-button-text:#ffffff;--finai-offline-muted:#405e6c;background:#f3f6f8}.offline.light label,.offline.light .draft p,.offline.light .draft .meta,.offline.light .footer,.offline.light .message,.offline.light .pill,.offline.light button.ghost{color:#294c59}.offline.light .pill{border-color:#9bb9bd}",
  ".offline *{box-sizing:border-box}.offline a{color:var(--finai-offline-accent);text-decoration:none}",
  ".offline .wrap{max-width:1040px;margin:0 auto}.offline .bar{display:flex;align-items:center;justify-content:space-between;gap:16px;margin-bottom:66px}",
  ".offline .brand{font-size:22px;font-weight:760;letter-spacing:-.6px}.offline .brand em{color:var(--finai-offline-brand);font-style:normal}",
  ".offline .pill{border:1px solid #497665;color:#95e9d8;border-radius:40px;padding:9px 14px;font-size:12px}",
  ".offline h1{font-size:clamp(36px,5vw,60px);line-height:1.05;letter-spacing:-.05em;margin:12px 0 20px}",
  ".offline .intro{color:var(--finai-offline-intro);max-width:670px;line-height:1.75;font-size:15px}",
  ".offline .eyebrow{font-size:12px;text-transform:uppercase;letter-spacing:.16em;color:var(--finai-offline-accent);font-weight:750}",
  ".offline .grid{margin-top:38px;display:grid;grid-template-columns:1fr 1fr;gap:20px}",
  ".offline .panel{background:linear-gradient(140deg,var(--finai-offline-panel-start),var(--finai-offline-panel-end));border:1px solid var(--finai-offline-line);border-radius:17px;padding:27px}",
  ".offline h2{font-size:19px;letter-spacing:-.4px;margin:0 0 16px}.offline label{display:block;color:#cfe5ef;font-size:12px;font-weight:700;margin:20px 0 8px}",
  ".offline input,.offline textarea{width:100%;background:var(--finai-offline-input);color:var(--finai-offline-text);border:1px solid var(--finai-offline-input-line);border-radius:9px;font:inherit;font-size:14px;padding:13px;outline-color:#87ebd6}",
  ".offline textarea{resize:vertical;min-height:132px}.offline button{border:0;cursor:pointer;background:var(--finai-offline-button);color:var(--finai-offline-button-text);border-radius:9px;font:inherit;font-size:13px;font-weight:750;padding:13px 18px}",
  ".offline button:disabled{opacity:.55;cursor:not-allowed}.offline button.ghost{padding:7px 10px;border:1px solid #506877;color:#cde4ec;background:transparent}",
  ".offline .draft{border-top:1px solid #294b5b;padding:17px 0}.offline .draft strong{font-size:14px}.offline .draft p{white-space:pre-wrap;overflow-wrap:anywhere;font-size:13px;line-height:1.65;color:#a7bed0}",
  ".offline .draft .meta{display:flex;justify-content:space-between;align-items:center;gap:12px;font-size:11px;color:#8ba7b6}.offline .muted{color:var(--finai-offline-muted);font-size:13px;line-height:1.7}",
  ".offline .message{margin-top:20px;color:#9cebd9;font-size:13px;min-height:20px}",
  ".offline .footer{margin-top:45px;border-top:1px solid #294351;padding-top:22px;color:#849fae;font-size:12px;line-height:1.6}",
  "@media(max-width:750px){.offline .grid{grid-template-columns:1fr}.offline .bar{margin-bottom:42px}.offline .panel{padding:20px}}"
].join("");

/** Offline-only first proof: native host owns encrypted SQLite; no remote calls. */
export default function OfflinePage() {
  const [connected, setConnected] = useState(false);
  const [activeModule,setActiveModule] = useState("overview");
  const [collapsed,setCollapsed] = useState(false);
  const [theme,setTheme] = useState("dark");
  useEffect(()=>{try{setTheme(localStorage.getItem("finai.desktop.theme")==="light"?"light":"dark");}catch{}},[]);
  function toggleTheme(){const next=theme==="dark"?"light":"dark";setTheme(next);try{localStorage.setItem("finai.desktop.theme",next);}catch{}}
  useEffect(()=>{try{setCollapsed(localStorage.getItem("finai.desktop.nav.collapsed")==="1");}catch{}},[]);
  function toggleMenu(){const next=!collapsed;setCollapsed(next);try{localStorage.setItem("finai.desktop.nav.collapsed",next?"1":"0");}catch{}}
  function openProtected(){send("workspace.open-protected",{module:activeModule}).then(result=>{if(!result.ok)throw new Error("Rejected");}).catch(()=>setMessage("Zaščitenega okna ni mogoče odpreti."));}
  const [drafts, setDrafts] = useState([]);
  const [title, setTitle] = useState("");
  const [note, setNote] = useState("");
  const [message, setMessage] = useState("");
  const [queueCompany,setQueueCompany] = useState("1");
  const [queueItems,setQueueItems] = useState([]);
  const [queueBusy,setQueueBusy] = useState(false);
  const [queueMessage,setQueueMessage] = useState("");
  const [importedMobile,setImportedMobile] = useState(null);
  const pending = useRef(new Map());

  function send(type, data = {}) {
    const api = typeof window !== "undefined" ? window.chrome?.webview : undefined;
    if (!api) return Promise.reject(new Error("Namizna aplikacija ni aktivna."));
    const requestId = (globalThis.crypto?.randomUUID?.() ?? String(Date.now()) + String(Math.random())).replaceAll("-", "");
    return new Promise((resolve, reject) => {
      pending.current.set(requestId, { resolve, reject });
      api.postMessage({ protocol, requestId, type, ...data });
    });
  }

  async function refresh() {
    try {
      const response = await send("draft.list");
      if (!response.ok) throw new Error("Read failed");
      setDrafts(response.drafts ?? []);
      setMessage("");
    } catch {
      setMessage("Lokalni osnutki trenutno niso dosegljivi.");
    }
  }

  async function refreshQueue(companyId) {
    try{
      const result=await send("queue.list",{companyId});
      if(!result.ok)throw new Error("Local queue unavailable");
      setQueueItems(result.entries??[]);
    }catch{
      setQueueItems([]);
      setQueueMessage("Testna vrsta ni dosegljiva.");
    }
  }
  async function refreshImported(companyId){
    try{
      const result=await send("queue.imported-list",{companyId});
      if(!result.ok)throw new Error("Import unreadable");
      setImportedMobile(result.entry??null);
    }catch{setImportedMobile(null);setQueueMessage("Uvožene mobilne kopije ni mogoče preveriti.");}
  }
  async function importEncryptedMobile(){
    if(queueBusy)return;
    setQueueBusy(true);setQueueMessage("");
    try{
      const result=await send("queue.import-mobile",{companyId:queueCompany});
      if(!result.ok)throw new Error("Native import rejected");
      if(!result.cancelled){
        await refreshImported(queueCompany);
        setQueueMessage("Šifrirana sintetična mobilna ovojnica je ročno uvožena in zaščitena z Windows DPAPI. Ni dešifrirana ali poslana v oblak.");
      }
    }catch{setQueueMessage("Uvoz je zavrnjen. Dovoljeni so samo pravilni šifrirani demo dogodki izbranega podjetja.");}
    finally{setQueueBusy(false);}
  }
  async function removeImportedMobile(){
    if(!importedMobile||!window.confirm("Odstranim samo Windows kopijo uvoženega šifriranega dogodka?"))return;
    try{
      const result=await send("queue.imported-delete",{companyId:queueCompany,eventId:importedMobile.EventId});
      if(!result.ok||!result.deleted)throw new Error("Remove rejected");
      await refreshImported(queueCompany);
      setQueueMessage("Uvožena šifrirana mobilna kopija je odstranjena samo iz Windows shrambe.");
    }catch{setQueueMessage("Uvožene kopije ni mogoče odstraniti.");}
  }
  async function addQueueItem(){
    if(queueBusy)return;
    setQueueBusy(true);setQueueMessage("");
    try{
      const result=await send("queue.create",{companyId:queueCompany});
      if(!result.ok)throw new Error("Queue refused");
      await refreshQueue(queueCompany);
      setQueueMessage("Sintetična dobavnica je šifrirano shranjena samo na tej napravi. Samodejne sinhronizacije ni.");
    }catch{setQueueMessage("Shranjevanje testne dobavnice ni uspelo.");}
    finally{setQueueBusy(false);}
  }
  async function removeQueueItem(id){
    if(!window.confirm("Izbrišem to lokalno sintetično dobavnico iz vrste?"))return;
    try{
      const result=await send("queue.delete",{companyId:queueCompany,id});
      if(!result.ok)throw new Error("Delete refused");
      await refreshQueue(queueCompany);
      setQueueMessage("Odstranjena je samo testna dobavnica izbranega podjetja.");
    }catch{setQueueMessage("Brisanje testne dobavnice ni uspelo.");}
  }
  useEffect(() => {
    const bridge = window.chrome?.webview;
    if (!bridge) return;
    const onMessage = (event) => {
      const result = event.data;
      if (!result || result.protocol !== protocol) return;
      const callback = pending.current.get(result.requestId);
      if (!callback) return;
      pending.current.delete(result.requestId);
      callback.resolve(result.payload);
    };
    bridge.addEventListener("message", onMessage);
    setConnected(true);
    send("offline.status").then((result) => {
      if (result?.ok && result.local) return Promise.all([refresh(),refreshQueue("1"),refreshImported("1")]);
      setMessage("Lokalno shranjevanje ni pripravljeno.");
    }).catch(() => setMessage("Lokalno shranjevanje ni dosegljivo."));
    return () => {
      bridge.removeEventListener("message", onMessage);
      for (const item of pending.current.values()) item.reject(new Error("Okno zaprto"));
      pending.current.clear();
    };
  // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  async function create(event) {
    event.preventDefault();
    if (!title.trim() || title.length > 120 || note.length > 4000) {
      setMessage("Vnesi naslov do 120 znakov in besedilo do 4000 znakov.");
      return;
    }
    try {
      const response = await send("draft.create", { title, note });
      if (!response.ok) throw new Error("Save refused");
      setTitle("");
      setNote("");
      await refresh();
      setMessage("Osnutek je varno shranjen lokalno, brez internetne povezave.");
    } catch {
      setMessage("Shranjevanje ni uspelo. Podatki niso bili poslani na strežnik.");
    }
  }

  async function remove(id) {
    if (!window.confirm("Želiš trajno izbrisati ta lokalni testni osnutek?")) return;
    try {
      const response = await send("draft.delete", { id });
      if (!response.ok) throw new Error("Delete refused");
      await refresh();
      setMessage("Lokalni osnutek je izbrisan.");
    } catch {
      setMessage("Brisanje ni uspelo.");
    }
  }

  return (
    <main className={`offline${collapsed?" collapsed":""}${theme==="light"?" light":""}`}>
      <style>{css}</style>
      <nav className="sidebar" aria-label="Namizni moduli">
        <button type="button" aria-label={collapsed?"Razširi meni":"Strni meni"} aria-expanded={!collapsed} onClick={toggleMenu}>☰ {!collapsed&&<span className="nav-label">Moduli</span>}</button>
        <button type="button" onClick={toggleTheme} aria-label={theme==="dark"?"Svetla tema":"Temna tema"}><span className="nav-icon" aria-hidden="true">{theme==="dark"?"☀":"☾"}</span>{!collapsed&&<span className="nav-label">{theme==="dark"?"Svetla tema":"Temna tema"}</span>}</button>
        {modules.map(([id,label,icon])=><button key={id} type="button" title={label} aria-label={label} aria-current={activeModule===id?"page":undefined} onClick={()=>setActiveModule(id)}><span className="nav-icon" aria-hidden="true">{icon}</span>{!collapsed&&<span className="nav-label">{label}</span>}</button>)}
      </nav>
      <div className="wrap">
        <header className="bar">
          <div className="brand">e-<em>integrator</em> <span style={{fontWeight:400,color:"#90adbf",fontSize:13}}> / FinAI</span></div>
          <div className="pill">{connected ? "● Lokalna povezava aktivna" : "Predogled · namizni način"}</div>
        </header>
        {["ledger","sales","stock","purchase","advance","production"].includes(activeModule)&&<div className="panel" style={{marginBottom:16}}><button type="button" disabled={!connected} onClick={openProtected}>Odpri zaščiteno lokalno poslovno okolje</button><p className="muted">Potrebna je lokalna prijava in izbira podjetja. Samo sintetični podatki.</p></div>}
        <section hidden={activeModule!=="overview"}>
        <div className="eyebrow">Samostojna namizna različica · OFFLINE-01</div>
        <h1>Nadzorna plošča</h1>
        <p className="intro">To je prvi lokalni prototip. Osnutki se shranjujejo v SQLite zbirko na tvojem računalniku in so zaščiteni s šifriranjem Windows. Za njihovo ustvarjanje, ponovno odpiranje in brisanje ni potrebna internetna povezava.</p>
        <BusinessBriefCompact key={queueCompany} companyId={Number(queueCompany)} mode="windows"/>
        </section>
        <div className="grid" hidden={activeModule!=="drafts"}>
          <section className="panel">
            <h2>Nov lokalni osnutek</h2>
            <p className="muted">Za zdaj samo preizkusni zapiski. Knjižbe, računi, davčna poročila in sinhronizacija bodo omogočeni po ločenih varnostnih in računovodskih testih.</p>
            <form onSubmit={create}>
              <label htmlFor="draft-title">Naslov</label>
              <input id="draft-title" value={title} onChange={e=>setTitle(e.target.value)} maxLength={120} required placeholder="Primer: testni osnutek" disabled={!connected}/>
              <label htmlFor="draft-note">Besedilo osnutka</label>
              <textarea id="draft-note" value={note} onChange={e=>setNote(e.target.value)} maxLength={4000} placeholder="Zapiši preizkusno besedilo..." disabled={!connected}/>
              <div style={{marginTop:20}}><button type="submit" disabled={!connected}>Shrani lokalno</button></div>
            </form>
            <div role="status" className="message">{message}</div>
          </section>
          <section className="panel">
            <h2>Shranjeni osnutki ({drafts.length})</h2>
            {!connected && <p className="muted">Ta funkcija potrebuje namizni program za Windows; običajni spletni brskalnik ne more dostopati do lokalne zbirke.</p>}
            {connected && drafts.length === 0 && <p className="muted">Ni lokalnih osnutkov. Shrani prvega, zapri aplikacijo in jo ponovno odpri: osnutek bo ostal na računalniku.</p>}
            {drafts.map(draft => <article className="draft" key={draft.Id}>
              <strong>{draft.Title}</strong>
              <p>{draft.Note}</p>
              <div className="meta"><span>{new Date(draft.UpdatedAt).toLocaleString("sl-SI")}</span><button type="button" className="ghost" onClick={()=>remove(draft.Id)}>Izbriši</button></div>
            </article>)}
          </section>
        </div>
        <section hidden={activeModule!=="delivery"} className="panel" aria-label="Šifrirana lokalna vrsta dobavnic" style={{marginTop:20}}>
          <h2>Terenska dobavnica – lokalna testna vrsta</h2>
          <p className="muted">Primer za Windows namizno aplikacijo. Dobavnice so sintetične in šifrirane z DPAPI.
            Ni prenosa v oblak, podpisovanja, izdaje računa ali sinhronizacije.
            Za vsako podjetje je na voljo ločen vzorec.</p>
          <label htmlFor="queue-company">Demonstracijsko podjetje</label>
          <select id="queue-company" aria-label="Podjetje testne dobavnice" value={queueCompany}
            disabled={!connected||queueBusy}
            onChange={async e=>{
              const companyId=e.target.value;
              setQueueCompany(companyId);setQueueItems([]);setImportedMobile(null);setQueueMessage("");
              await Promise.all([refreshQueue(companyId),refreshImported(companyId)]);
            }} style={{padding:"12px",background:"var(--finai-offline-input)",color:"var(--finai-offline-text)",border:"1px solid var(--finai-offline-input-line)",borderRadius:9,minWidth:180}}>
            <option value="1">Podjetje A</option>
            <option value="2">Podjetje B</option>
            <option value="3">Podjetje C</option>
          </select>
          <div style={{marginTop:12}}>
            <button type="button" disabled={!connected||queueBusy} onClick={addQueueItem}>
              {queueBusy?"Shranjujem …":"Dodaj sintetično dobavnico v vrsto"}
            </button>
          </div>
          <div role="status" className="message">{queueMessage}</div>
          {queueItems.length===0&&<p className="muted">Za izbrano podjetje v testni vrsti ni dobavnic.</p>}
          {queueItems.map(item=><article className="draft" key={item.Id}>
            <strong>{item.DocumentId}</strong>
            <p>Čaka samo lokalno · brez avtomatskega prenosa</p>
            <div className="meta">
              <span>{new Date(item.CreatedUtc).toLocaleString("sl-SI")}</span>
              <button type="button" className="ghost" onClick={()=>removeQueueItem(item.Id)}>Odstrani iz vrste</button>
            </div>
          </article>)}
          <div style={{marginTop:22,paddingTop:18,borderTop:"1px solid #294b5b"}}>
            <h3>Uvoz šifriranega mobilnega demo dogodka</h3>
            <p className="muted">Prenesi šifrirano vrsto iz mobilnega /field/ in jo ročno izberi v Windows aplikaciji. Uvoz je omejen na sintetično podjetje; shramba je zaščitena z DPAPI. To ni preverjen elektronski podpis ali sinhronizacija.</p>
            <button type="button" disabled={!connected||queueBusy} onClick={importEncryptedMobile}>Uvozi šifrirano mobilno vrsto (JSON)</button>
            {importedMobile?<article className="draft">
              <strong>{importedMobile.DocumentId}</strong>
              <p>Uvoženo, a brez dešifriranja · {importedMobile.State} · UUID: {importedMobile.EventId}</p>
              <button type="button" className="ghost" disabled={queueBusy} onClick={removeImportedMobile}>Odstrani uvoženi dogodek</button>
            </article>:<p className="muted">Za izbrano podjetje ni uvoženega mobilnega dogodka.</p>}
          </div>
        </section>
        <section hidden={activeModule!=="purchase"}><OfflinePurchaseReview/></section>
        <section hidden={activeModule!=="advance"}><OfflineAdvanceReview/></section>
        <section hidden={activeModule!=="production"}><OfflineProductionReview/></section>
        {["ledger","sales","stock","crm"].includes(activeModule)&&<section className="panel"><h2>{modules.find(m=>m[0]===activeModule)?.[1]}</h2><p className="muted">{activeModule==="crm"?"Lokalni CRM še ni integriran.":"Razpoložljive sintetične poslovne funkcije odpri v zaščitenem Windows oknu Šifrirani osnutki v zgornji vrstici. Ta modul še nima samostojne delovne površine."}</p></section>}

        <p className="footer">Offline-first zasnova · Testni osnutki se ne pošiljajo na strežnik · Produkcijsko knjiženje še ni omogočeno.</p>
      </div>
    </main>
  );
}
