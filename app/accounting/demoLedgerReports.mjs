// Local fixture only, NOT an API client or a statutory report.
// Matches the amounts and dated reversal scenario of SyntheticLedgerReportsTest.
export const ACCOUNTS=Object.freeze([
  ["1000","Denarna sredstva","asset"],["1001","Kapital","equity"],["1002","Prihodki","revenue"],
  ["1003","Obračunani DDV","liability"],["1004","Odhodki","expense"],["1005","Odbitni DDV","asset"],
  ["1006","Obveznosti do dobaviteljev","liability"]
].map(([code,name,group])=>Object.freeze({code,name,group})));
const records=[
 ["SYN-GL-J-1","2026-01-05","Začetni vložek",[["1000",100000,0],["1001",0,100000]]],
 ["SYN-GL-J-2","2026-02-15","Prodaja",[["1000",12200,0],["1002",0,10000],["1003",0,2200]]],
 ["SYN-GL-J-3","2026-02-20","Nabava",[["1004",5000,0],["1005",1100,0],["1006",0,6100]]],
 ["SYN-GL-REV-1","2026-03-01","Storno prodaje",[["1000",0,12200],["1002",10000,0],["1003",2200,0]]]
];
export const PERIODS=Object.freeze([
 {id:"feb",label:"Februar 2026",start:"2026-02-01",end:"2026-02-28"},
 {id:"mar",label:"Marec 2026",start:"2026-03-01",end:"2026-03-31"},
 {id:"q1",label:"1. četrtletje 2026",start:"2026-01-01",end:"2026-03-31"}
].map(Object.freeze));
const keys=["openingDebitCents","openingCreditCents","periodDebitCents","periodCreditCents","closingDebitCents","closingCreditCents"];
const zero=()=>Object.fromEntries(keys.map(k=>[k,0]));
const split=(a,p,n)=>{a[p+"DebitCents"]=Math.max(0,n);a[p+"CreditCents"]=Math.max(0,-n)};
export function demoLedgerReport(periodId="feb"){
 const period=PERIODS.find(p=>p.id===periodId);
 if(!period) throw new Error("Nepodprto demo obdobje.");
 const accounts=ACCOUNTS.map(a=>({...a,...zero(),card:[],balance:0}));
 const lookup=new Map(accounts.map(a=>[a.code,a]));
 const journal=[];let ytdRevenue=0,ytdExpense=0,periodRevenue=0,periodExpense=0;
 for(const [number,date,description,lines] of records){
  if(date>period.end) continue;
  const before=date<period.start;
  const d=lines.reduce((s,l)=>s+l[1],0),c=lines.reduce((s,l)=>s+l[2],0);
  if(d!==c) throw new Error("Neuravnotežena demo temeljnica.");
  if(!before) journal.push({number,date,description,debitCents:d,creditCents:c,lines:lines.map(([code,debitCents,creditCents])=>({code,debitCents,creditCents}))});
  for(const [code,debitCents,creditCents] of lines){
   const a=lookup.get(code),delta=debitCents-creditCents;
   a.balance+=delta;
   if(!before){
    a.periodDebitCents+=debitCents;a.periodCreditCents+=creditCents;
    a.card.push({number,date,description,debitCents,creditCents,runningNetCents:a.balance});
   }
   if(a.group==="revenue"){ytdRevenue-=delta;if(!before)periodRevenue-=delta;}
   if(a.group==="expense"){ytdExpense+=delta;if(!before)periodExpense+=delta;}
  }
 }
 const totals=zero();let assets=0,liabilities=0,equity=0;
 for(const a of accounts){
  split(a,"opening",a.balance-a.periodDebitCents+a.periodCreditCents);split(a,"closing",a.balance);
  for(const k of keys)totals[k]+=a[k];
  if(a.group==="asset")assets+=a.balance;
  if(a.group==="liability")liabilities-=a.balance;
  if(a.group==="equity")equity-=a.balance;
 }
 const profit=ytdRevenue-ytdExpense;
 if(["opening","period","closing"].some(k=>totals[k+"DebitCents"]!==totals[k+"CreditCents"])||assets!==liabilities+equity+profit)
  throw new Error("Demo poročilo ni usklajeno.");
 return {period,accounts,totals,journal,income:{periodRevenue,periodExpense,periodProfit:periodRevenue-periodExpense,ytdRevenue,ytdExpense,ytdProfit:profit},
  balanceSheet:{assets,liabilities,equity,profit,equityIncludingProfit:equity+profit,difference:0},syntheticOnly:true,officialStatements:false};
}
export function ledgerDemoCsv(periodId){
 const r=demoLedgerReport(periodId);
 const euro=c=>(c/100).toFixed(2).replace(".",",");
 const row=a=>[a.code,a.name,...keys.map(k=>euro(a[k]))].join(";");
 return ["FINAI DEMO - NI URADNI IZKAZ;"+r.period.start+";"+r.period.end,
  "Konto;Naziv;Začetni debet;Začetni kredit;Promet debet;Promet kredit;Končni debet;Končni kredit",
  ...r.accounts.map(row),row({code:"SKUPAJ",name:"Kontrolna vsota",...r.totals})].join("\r\n")+"\r\n";
}
