// Pure offline review of bounded, cent-exact synthetic whole-batch fixture; no I/O.
export function reviewProductionCase(f,compensated=false){
 const fail=()=>{throw Error("Neveljaven sintetični proizvodni primer")};
 const n=(v,max=100000000)=>Number.isSafeInteger(v)&&v>=0&&v<=max;
 if(f?.schema!=="finai.production.review.qa.v1"||f.syntheticOnly!==true||f.currency!=="EUR"||
  typeof compensated!=="boolean"||!Array.isArray(f.materials)||f.materials.length<1||f.materials.length>40||
  !n(f.plannedPieces,10000)||!n(f.goodPieces,10000)||f.goodPieces<1||!n(f.scrapPieces,10000)||
  f.goodPieces+f.scrapPieces!==f.plannedPieces||!n(f.laborCents)||!n(f.overheadCents))fail();
 let material=0;
 const positions=f.materials.map(m=>{
  if(!n(m.openingPieces,10000)||!n(m.consumedPieces,10000)||m.consumedPieces<1||m.consumedPieces>m.openingPieces||!n(m.unitCostCents))fail();
  material+=m.consumedPieces*m.unitCostCents;
  return {openingPieces:m.openingPieces,consumedPieces:m.consumedPieces,remainingPieces:compensated?m.openingPieces:m.openingPieces-m.consumedPieces};
 });
 const output=material+f.laborCents+f.overheadCents,journal=2*output;
 if(!Number.isSafeInteger(journal)||journal<=0||material!==f.expectedMaterialCents||output!==f.expectedOutputCents||journal!==f.expectedJournalCents)fail();
 const rows=[["material_stock",0,material],["work_in_progress",output,output],["finished_goods",output,0],
  ["labor_absorption",0,f.laborCents],["overhead_absorption",0,f.overheadCents]].map(([role,debitCents,creditCents])=>({
   role,debitCents,creditCents,compensationDebitCents:compensated?creditCents:0,compensationCreditCents:compensated?debitCents:0,
   netCents:compensated?0:debitCents-creditCents}));
 return {positions,rows,materialCents:material,outputCents:output,originalDebitCents:journal,originalCreditCents:journal,
  compensationDebitCents:compensated?journal:0,compensationCreditCents:compensated?journal:0,
  finishedPieces:compensated?0:f.goodPieces,wipCents:0,compensated,syntheticOnly:true,postingAllowed:false,stockChanged:false};
}
