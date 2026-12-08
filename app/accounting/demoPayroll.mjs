// Local synthetic scenario, deliberately not a legal payroll or authorization service.
export const EMPLOYEES=Object.freeze(["SYN-EMPLOYEE-1","SYN-EMPLOYEE-2"]);
export const MONTH="2026-11";
const keys=["scheduledMinutes","regularMinutes","paidAbsenceMinutes","unpaidAbsenceMinutes","overtimeMinutes"];
export function initialPayroll(employee=EMPLOYEES[0]){
 if(!EMPLOYEES.includes(employee))throw Error("Neveljaven demo zaposleni.");
 const days=Array.from({length:30},(_,i)=>{
  const weekday=new Date(Date.UTC(2026,10,i+1)).getUTCDay();
  const scheduledMinutes=weekday===0||weekday===6?0:480;
  return {date:MONTH+"-"+String(i+1).padStart(2,"0"),scheduledMinutes,regularMinutes:scheduledMinutes,paidAbsenceMinutes:0,unpaidAbsenceMinutes:0,overtimeMinutes:0};
 });
 return {employee,month:MONTH,hourlyCents:1000,overtimeFactorBps:15000,days};
}
export function payrollPreview(p){
 if(!p||!EMPLOYEES.includes(p.employee)||p.month!==MONTH||!Number.isSafeInteger(p.hourlyCents)||p.hourlyCents<1||p.hourlyCents>100000||
 !Number.isSafeInteger(p.overtimeFactorBps)||p.overtimeFactorBps<10000||p.overtimeFactorBps>30000||!Array.isArray(p.days)||p.days.length!==30)throw Error("Neveljavni demo podatki.");
 const totals=Object.fromEntries(keys.map(k=>[k,0])),seen=new Set();
 for(const d of p.days){
  if(!d||!/^2026-11-(0[1-9]|[12][0-9]|30)$/.test(d.date)||seen.has(d.date)||keys.some(k=>!Number.isSafeInteger(d[k])||d[k]<0||d[k]>1440)||
    d.regularMinutes+d.paidAbsenceMinutes+d.unpaidAbsenceMinutes!==d.scheduledMinutes||d.scheduledMinutes+d.overtimeMinutes>1440)throw Error("Neusklajena dnevna evidenca.");
  seen.add(d.date);for(const k of keys)totals[k]+=d[k];
 }
 const baseCents=Math.floor(((totals.regularMinutes+totals.paidAbsenceMinutes)*p.hourlyCents+30)/60);
 const overtimeCents=Math.floor((totals.overtimeMinutes*p.hourlyCents*p.overtimeFactorBps+300000)/600000);
 return {totals,baseCents,overtimeCents,grossCents:baseCents+overtimeCents,syntheticOnly:true,postingAllowed:false,paymentAllowed:false};
}
export function payrollTransition(status,action,p){
 const next={draft:{registerSource:"sourceRegistered"},sourceRegistered:{submit:"submitted"},submitted:{approve:"approved",reject:"rejected"},approved:{match:"matched"}};
 if(!next[status]?.[action])throw Error("Nedovoljen demo prehod.");
 const r=payrollPreview(p);
 if(action==="match"&&r.grossCents===0)throw Error("Ničelna demo temeljnica ni podprta.");
 return next[status][action];
}
