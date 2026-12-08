// Independent local QA scenario, NOT company balances or a bank connection.
export const DENOMINATIONS=Object.freeze([1,2,5,10,20,50,100,200,500,1000,2000,5000,10000,20000]);
export const INITIAL_COUNTS=Object.freeze({10000:2,2000:2,500:1});
const items=Object.freeze([
 Object.freeze({id:"SYN-OI-1",partner:"SYN-PART-1",direction:"receivable",days:-16,remainingCents:4000}),
 Object.freeze({id:"SYN-OI-2",partner:"SYN-PART-2",direction:"receivable",days:-16,remainingCents:0}),
 Object.freeze({id:"SYN-OI-3",partner:"SYN-PART-3",direction:"payable",days:-6,remainingCents:3000})
]);
export function financeControl({horizon=30,collection=75,reserve=7000}={}){
 if(![14,30,60,90].includes(horizon)||![50,75,100].includes(collection)||!Number.isSafeInteger(reserve)||reserve<0||reserve>10000)throw Error("Neveljaven demo scenarij.");
 const openingCents=10000;
 const active=items.filter(x=>x.remainingCents>0);
 const receipts=active.filter(x=>x.direction==="receivable"&&x.days<=horizon).reduce((s,x)=>s+Math.floor((x.remainingCents*collection+50)/100),0);
 const payables=active.filter(x=>x.direction==="payable"&&x.days<=horizon).reduce((s,x)=>s+x.remainingCents,0);
 let cash=openingCents,blocked=false;
 const proposals=active.filter(x=>x.direction==="payable"&&x.days<=0).sort((a,b)=>a.days-b.days||a.id.localeCompare(b.id)).map(x=>{
  const eligible=!blocked&&cash-x.remainingCents>=reserve;
  if(eligible)cash-=x.remainingCents;else blocked=true;
  return {...x,proposedCents:eligible?x.remainingCents:0};
 });
 const reminders=active.filter(x=>x.direction==="receivable"&&x.days<0).map(x=>({...x,daysOverdue:-x.days}));
 return {openingCents,receipts,payables,closingCents:openingCents+receipts-payables,proposals,reminders,
   paymentTotalCents:openingCents-cash,bankAfterProposalsCents:cash,syntheticOnly:true,paymentAllowed:false};
}
export function cashCount(counts){
 if(!counts||typeof counts!=="object"||Array.isArray(counts))throw Error("Neveljaven popis.");
 let countedCents=0;
 for(const [key,n] of Object.entries(counts)){
  const value=Number(key);
  if(String(value)!==key||!DENOMINATIONS.includes(value)||!Number.isSafeInteger(n)||n<0||n>100000)throw Error("Neveljaven apoen ali količina.");
  countedCents+=value*n;
 }
 const openingCents=20000,receiptsCents=7500,disbursementsCents=3000,closingCents=24500;
 return {openingCents,receiptsCents,disbursementsCents,closingCents,countedCents,differenceCents:countedCents-closingCents,syntheticOnly:true,postingAllowed:false};
}
export function paymentControlCsv(options){
 const r=financeControl(options);
 const eligible=r.proposals.filter(x=>x.proposedCents>0);
 if(!eligible.length)throw Error("Ni pokritih predlogov.");
 return ["FINAI DEMO - NOT FOR SUBMISSION","Postavka;Partner;Znesek EUR",...eligible.map(x=>[x.id,x.partner,(x.proposedCents/100).toFixed(2)].join(";")),"SKUPAJ;;"+(r.paymentTotalCents/100).toFixed(2)].join("\r\n")+"\r\n";
}
