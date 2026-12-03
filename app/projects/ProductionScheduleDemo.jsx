"use client";
import {useMemo,useState} from "react";
import {demoResources,demoDates,initialDemoSchedule,moveDemoOperation,demoCapacity,minuteLabel,demoStopReasons,recordDemoExecution,demoExecutionSummary} from "./demoProductionSchedule.mjs";

export default function ProductionScheduleDemo(){
  const [ops,setOps]=useState(initialDemoSchedule);
  const [date,setDate]=useState(demoDates[0]);
  const [machine,setMachine]=useState("all");
  const [selected,setSelected]=useState(null);
  const [draft,setDraft]=useState(null);
  const [notice,setNotice]=useState("");
  const [execution,setExecution]=useState([]);
  const [actual,setActual]=useState({running:"",stopped:"0",reason:""});
  const summary=useMemo(()=>demoExecutionSummary(ops,execution,date,machine),[ops,execution,date,machine]);
  const money=cents=>(cents/100).toLocaleString("sl-SI",{style:"currency",currency:"EUR"});
  const capacity=useMemo(()=>demoCapacity(ops,date,machine),[ops,date,machine]);
  const operation=ops.find(o=>o.reference===selected);
  const choose=o=>{setSelected(o.reference);setDraft({date:o.date,machine:o.machine,start:o.start});const r=execution.find(r=>r.reference===o.reference);setActual(r?{running:String(r.running),stopped:String(r.stopped),reason:r.reason}:{running:"",stopped:"0",reason:""});setNotice("");};
  const move=e=>{
    e.preventDefault();
    try{
      if(execution.some(r=>r.reference===selected))throw new Error("Operacija z evidentirano izvedbo ni več premična. Za ponastavitev uporabite Ponastavi demo.");
      const next=moveDemoOperation(ops,selected,draft);
      setOps(next);setDate(draft.date);setMachine("all");setNotice("Demo termin je spremenjen samo v trenutni seji.");
    }catch(error){setNotice(error.message);}
  };
  const record=e=>{
    e.preventDefault();
    try{
      if(actual.running.trim()===""||actual.stopped.trim()==="")throw new Error("Vnesite obe količini minut.");
      setExecution(recordDemoExecution(ops,execution,selected,{running:Number(actual.running),stopped:Number(actual.stopped),reason:actual.reason}));
      setNotice("Sintetična izvedba je evidentirana v trenutni seji.");
    }catch(error){setNotice(error.message);}
  };
  return <section className="finai-production-demo" aria-label="Demonstracijski proizvodni koledar">
    <style>{`
      .finai-production-demo{border:1px solid var(--line);border-radius:15px;background:var(--panel);padding:16px;margin:12px 0;color:var(--text);min-width:0}
      .finai-production-demo h3{margin:0;font-size:15px}.fp-intro{font-size:11px;color:var(--muted);line-height:1.55}.fp-tools{display:flex;flex-wrap:wrap;gap:12px;margin:12px 0;align-items:end}
      .fp-tools label{display:grid;gap:5px;font-size:11px}.fp-tools select,.fp-tools input{padding:9px;border:1px solid var(--line);background:var(--bg2);color:var(--text);border-radius:8px;font:inherit}
      .fp-kpis{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:8px}.fp-kpis>div{padding:11px;border:1px solid var(--line);border-radius:10px;background:var(--panel2)}.fp-kpis small,.fp-kpis b{display:block}.fp-kpis small{color:var(--muted);font-size:10px}.fp-kpis b{font-size:20px;margin-top:6px}
      .fp-scroll{overflow-x:auto;margin-top:16px}.fp-gantt{min-width:680px}.fp-row{display:grid;grid-template-columns:120px minmax(0,1fr);align-items:center;gap:8px;margin:6px 0}.fp-hours{display:grid;grid-template-columns:repeat(8,1fr);font-size:10px;color:var(--muted)}
      .fp-label{font-size:11px}.fp-label small{display:block;color:var(--muted);margin-top:4px}.fp-track{position:relative;height:48px;border:1px solid var(--line);border-radius:8px;background:var(--bg2);overflow:hidden}.fp-shift{position:absolute;inset-block:0;background:color-mix(in srgb,var(--accent) 8%,var(--panel2))}
      .fp-operation{position:absolute;top:7px;bottom:7px;border:1px solid var(--accent2);background:color-mix(in srgb,var(--accent2) 28%,var(--panel));color:var(--text);border-radius:5px;overflow:hidden;font-size:10px;cursor:pointer;text-overflow:ellipsis;white-space:nowrap;padding:3px}.fp-operation[aria-pressed=true]{border:2px solid var(--accent);background:color-mix(in srgb,var(--accent) 20%,var(--panel))}
      .fp-operation:focus-visible{outline:2px solid var(--text);outline-offset:-3px}.fp-detail{margin-top:14px;padding:12px;border:1px solid var(--line);border-radius:10px}.fp-detail p{font-size:11px;color:var(--muted)}.fp-list{width:100%;border-collapse:collapse;font-size:11px;margin-top:12px}.fp-list th,.fp-list td{text-align:left;padding:8px;border-bottom:1px solid var(--line)}
      .fp-list button{color:var(--text);background:var(--panel2);border:1px solid var(--line);border-radius:7px;padding:6px;cursor:pointer}.fp-notice{font-size:12px;line-height:1.5;color:var(--text)}
      @media(max-width:760px){.fp-kpis{grid-template-columns:repeat(2,minmax(0,1fr))}.finai-production-demo{padding:12px}.fp-kpis b{font-size:17px}}
    `}</style>
    <h3>Proizvodni koledar · Gantt</h3>
    <p className="fp-intro">SINTETIČNI DEMO · UTC · brez povezave s poslovno evidenco. Spremembe veljajo samo v trenutni seji. Prikaz načrtovanih, ne dejanskih kapacitet.</p>
    <div className="fp-tools">
      <label>Datum<select value={date} onChange={e=>setDate(e.target.value)}>{demoDates.map(d=><option key={d}>{d}</option>)}</select></label>
      <label>Stroj<select value={machine} onChange={e=>setMachine(e.target.value)}><option value="all">Vsi stroji</option>{demoResources.map(r=><option key={r.code} value={r.code}>{r.label}</option>)}</select></label>
      <button type="button" className="secondary" onClick={()=>{setOps(initialDemoSchedule());setExecution([]);setSelected(null);setDraft(null);setNotice("Demo razpored je ponastavljen.");}}>Ponastavi demo</button>
    </div>
    <div className="fp-kpis">
      {[[ "Operacije",capacity.operationCount],["Kapaciteta",capacity.capacity+" min"],["Prosto",capacity.free+" min"],["Zasedenost",capacity.utilization.toLocaleString("sl-SI")+" %"]].map(([label,value])=><div key={label}><small>{label}</small><b>{value}</b></div>)}
    </div>
    <div className="fp-scroll" tabIndex={0} aria-label="Časovni razpored, vodoravno pomikanje">
      <div className="fp-gantt">
        <div className="fp-row"><span className="fp-label">Stroj / UTC</span><div className="fp-hours">{Array.from({length:8},(_,i)=><span key={i}>{minuteLabel(480+i*60)}</span>)}</div></div>
        {capacity.rows.map(r=><div className="fp-row" key={r.code}>
          <div className="fp-label">{r.label}<small>{r.utilization.toLocaleString("sl-SI")} %</small></div>
          <div className="fp-track">
            {r.shifts.map(s=><div key={s.start} className="fp-shift" style={{left:(s.start-480)/4.8+"%",width:(s.end-s.start)/4.8+"%"}}/>)}
            {r.operations.map(o=><button type="button" className="fp-operation" key={o.reference} aria-pressed={selected===o.reference} title={o.order+" · "+minuteLabel(o.start)+"–"+minuteLabel(o.end)} onClick={()=>choose(o)} style={{left:(o.start-480)/4.8+"%",width:(o.end-o.start)/4.8+"%"}}>{o.reference}</button>)}
          </div>
        </div>)}
      </div>
    </div>
    <p className="fp-intro">Odmor: 12:00–13:00. Izberite operacijo za spremembo termina.</p>
    <div className="fp-scroll"><table className="fp-list"><thead><tr><th>Operacija</th><th>Delovni nalog</th><th>Stroj</th><th>Termin UTC</th></tr></thead><tbody>
      {capacity.rows.flatMap(r=>r.operations.map(o=><tr key={o.reference}><td><button type="button" onClick={()=>choose(o)}>{o.reference}</button></td><td>{o.order}</td><td>{r.label}</td><td>{minuteLabel(o.start)}–{minuteLabel(o.end)}</td></tr>))}
      {capacity.operationCount===0&&<tr><td colSpan={4}>Za izbrani pogled ni operacij.</td></tr>}
    </tbody></table></div>
    {operation&&draft&&<div className="fp-detail">
      <b>{operation.reference} · {operation.order}</b>
      <p>Trajanje: {operation.end-operation.start} min. Preverjanje izmen in prekrivanja pred shranjevanjem.</p>
      <form className="fp-tools" onSubmit={move}>
        <label>Novi datum<select value={draft.date} onChange={e=>setDraft({...draft,date:e.target.value})}>{demoDates.map(d=><option key={d}>{d}</option>)}</select></label>
        <label>Novi stroj<select value={draft.machine} onChange={e=>setDraft({...draft,machine:e.target.value})}>{demoResources.map(r=><option key={r.code} value={r.code}>{r.label}</option>)}</select></label>
        <label>Začetek UTC<select value={draft.start} onChange={e=>setDraft({...draft,start:Number(e.target.value)})}>{Array.from({length:32},(_,i)=>480+i*15).map(m=><option key={m} value={m}>{minuteLabel(m)}</option>)}</select></label>
        <button type="submit" className="primary">Premakni demo operacijo</button>
        <button type="button" className="secondary" onClick={()=>{setSelected(null);setDraft(null);setNotice("");}}>Zapri</button>
      </form>
    </div>}
    {operation&&<div className="fp-detail">
      <b>Evidenca izvedbe · {operation.reference}</b>
      <p>Vnesite izključno sintetične minute. Načrtovani strošek in izvedbeni strošek sta izračunana po enotni ilustrativni tarifi stroja.</p>
      <form className="fp-tools" onSubmit={record}>
        <label>Minute dela<input type="number" min="0" max="1440" step="1" required value={actual.running} onChange={e=>setActual({...actual,running:e.target.value})}/></label>
        <label>Minute zastoja<input type="number" min="0" max="1440" step="1" required value={actual.stopped} onChange={e=>setActual({...actual,stopped:e.target.value,reason:Number(e.target.value)===0?"":actual.reason})}/></label>
        <label>Razlog<select value={actual.reason} onChange={e=>setActual({...actual,reason:e.target.value})}><option value="">Brez zastoja</option>{demoStopReasons.map(r=><option key={r}>{r}</option>)}</select></label>
        <button type="submit" className="primary">Shrani demo izvedbo</button>
      </form>
    </div>}
    <div className="fp-detail">
      <h3>Načrt in realizacija · demo</h3>
      <p>Evidentirano {summary.recorded} operacij · brez evidence {summary.unrecorded}. Odstopanja samo za evidentirane operacije, ne za celoten načrt.</p>
      <div className="fp-kpis">
        {[[ "Minute dela",summary.running],["Zastoji",summary.stopped+" min"],["Vzdrževanje",summary.maintenance+" min"],["Časovno odstopanje",summary.timeVariance+" min"]].map(([label,value])=><div key={label}><small>{label}</small><b>{value}</b></div>)}
      </div>
      <p>Načrtovani strošek: {money(summary.plannedCostCents)} · izvedbeni: {money(summary.actualCostCents)} · odstopanje: {money(summary.costVarianceCents)}</p>
      <div className="fp-scroll"><table className="fp-list"><thead><tr><th>Operacija</th><th>Načrt / izvedba (min)</th><th>Zastoj / razlog</th><th>Odstopanje stroška</th></tr></thead><tbody>
        {summary.rows.map(r=><tr key={r.reference}><td>{r.reference}</td><td>{r.planned} / {r.elapsed}</td><td>{r.stopped} · {r.reason||"—"}</td><td>{money(r.actualCostCents-r.plannedCostCents)}</td></tr>)}
        {!summary.recorded&&<tr><td colSpan={4}>Za izbrani pogled še ni demo evidence izvedbe.</td></tr>}
      </tbody></table></div>
    </div>
    {notice&&<p role="status" className="fp-notice">{notice}</p>}
  </section>;
}
