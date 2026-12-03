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
