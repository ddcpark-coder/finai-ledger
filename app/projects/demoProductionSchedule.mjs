// Fixed synthetic fixture, no real data, API or persistence.
export const demoResources = [
  {code:"SYN-M-1",center:"SYN-WC-1",label:"CO₂ laser",shifts:[{start:480,end:720},{start:780,end:960}]},
  {code:"SYN-M-2",center:"SYN-WC-2",label:"Digitalni tisk",shifts:[{start:480,end:720},{start:780,end:960}]},
  {code:"SYN-M-3",center:"SYN-WC-3",label:"CNC rezkalnik",shifts:[{start:480,end:720},{start:780,end:960}]}
];
export const demoDates=["2026-12-03","2026-12-04","2026-12-07"];
export function initialDemoSchedule(){
  return [
    {reference:"SYN-OP-101",order:"SYN-VAL-WO-101",date:demoDates[0],machine:"SYN-M-1",start:480,end:600},
    {reference:"SYN-OP-102",order:"SYN-VAL-WO-102",date:demoDates[0],machine:"SYN-M-1",start:780,end:900},
    {reference:"SYN-OP-103",order:"SYN-VAL-WO-101",date:demoDates[0],machine:"SYN-M-2",start:600,end:720},
    {reference:"SYN-OP-104",order:"SYN-VAL-WO-103",date:demoDates[0],machine:"SYN-M-3",start:480,end:660},
    {reference:"SYN-OP-105",order:"SYN-VAL-WO-104",date:demoDates[1],machine:"SYN-M-2",start:780,end:960},
    {reference:"SYN-OP-106",order:"SYN-VAL-WO-105",date:demoDates[2],machine:"SYN-M-3",start:480,end:600},
  ];
}
function resource(code){return demoResources.find(r=>r.code===code);}
export function moveDemoOperation(operations,reference,{date,machine,start}){
  const current=operations.find(o=>o.reference===reference);
  const target=resource(machine);
  if(!current||!target||!demoDates.includes(date)||!Number.isInteger(start))
    throw new Error("Neveljavna operacija ali termin.");
  const end=start+current.end-current.start;
  if(!target.shifts.some(s=>start>=s.start&&end<=s.end))
    throw new Error("Operacija mora biti v celoti znotraj ene izmene.");
  const collision=operations.some(o=>o.reference!==reference&&o.date===date&&start<o.end&&o.start<end&&
    (o.machine===machine||resource(o.machine)?.center===target.center||o.order===current.order));
  if(collision)throw new Error("Termin se prekriva s strojem, centrom ali delovnim nalogom.");
  return operations.map(o=>o.reference===reference?{...o,date,machine,start,end}:o);
}
export function demoCapacity(operations,date,machine="all"){
  const resources=demoResources.filter(r=>machine==="all"||r.code===machine);
  const rows=resources.map(r=>{
    const assigned=operations.filter(o=>o.date===date&&o.machine===r.code).sort((a,b)=>a.start-b.start);
    const capacity=r.shifts.reduce((n,s)=>n+s.end-s.start,0);
    const busy=assigned.reduce((n,o)=>n+o.end-o.start,0);
    return {...r,operations:assigned,capacity,busy,free:capacity-busy,utilization:Math.round(busy*10000/capacity)/100};
  });
  const capacity=rows.reduce((n,r)=>n+r.capacity,0),busy=rows.reduce((n,r)=>n+r.busy,0);
  return {rows,capacity,busy,free:capacity-busy,utilization:capacity?Math.round(busy*10000/capacity)/100:0,
    operationCount:rows.reduce((n,r)=>n+r.operations.length,0)};
}
export function minuteLabel(minute){
  return String(Math.floor(minute/60)).padStart(2,"0")+":"+String(minute%60).padStart(2,"0");
}

export const demoStopReasons=["Okvara","Vzdrževanje","Čakanje na material","Nastavitev stroja"];
const demoRates={"SYN-M-1":80,"SYN-M-2":100,"SYN-M-3":120}; // illustrative EUR cents per elapsed minute
export function recordDemoExecution(operations,records,reference,{running,stopped,reason}){
  const op=operations.find(o=>o.reference===reference);
  if(!op||!Number.isInteger(running)||running<0||!Number.isInteger(stopped)||stopped<0||
    running+stopped<1||running+stopped>1440||
    (stopped>0?!demoStopReasons.includes(reason):reason!==""))
    throw new Error("Vnesite veljavne minute in razlog zastoja.");
  const rate=demoRates[op.machine],planned=op.end-op.start;
  const entry={reference,date:op.date,machine:op.machine,planned,running,stopped,reason,
    elapsed:running+stopped,plannedCostCents:planned*rate,actualCostCents:(running+stopped)*rate};
  return [...records.filter(r=>r.reference!==reference),entry];
}
export function demoExecutionSummary(operations,records,date,machine="all"){
  const scoped=operations.filter(o=>o.date===date&&(machine==="all"||o.machine===machine));
  const rows=records.filter(r=>scoped.some(o=>o.reference===r.reference&&o.date===r.date&&o.machine===r.machine&&o.end-o.start===r.planned));
  const total=rows.reduce((t,r)=>({planned:t.planned+r.planned,running:t.running+r.running,stopped:t.stopped+r.stopped,
    elapsed:t.elapsed+r.elapsed,plannedCostCents:t.plannedCostCents+r.plannedCostCents,actualCostCents:t.actualCostCents+r.actualCostCents,
    maintenance:t.maintenance+(r.reason==="Vzdrževanje"?r.stopped:0)}),
    {planned:0,running:0,stopped:0,elapsed:0,plannedCostCents:0,actualCostCents:0,maintenance:0});
  return {...total,recorded:rows.length,unrecorded:scoped.length-rows.length,
    timeVariance:total.elapsed-total.planned,costVarianceCents:total.actualCostCents-total.plannedCostCents,rows};
}
