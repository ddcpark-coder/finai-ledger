// Local synthetic fixture only; not a connection to the server register.
export const ASSET_REFERENCE="SYN-FA-1";
export const ASSET_LOCATIONS=Object.freeze(["Delavnica A","Delavnica B","Skladišče"]);
export function depreciationSchedule(grossCents,residualCents,months){
 if(!Number.isSafeInteger(grossCents)||grossCents<=0||grossCents>100000000000||
    !Number.isSafeInteger(residualCents)||residualCents<0||residualCents>=grossCents||
    !Number.isInteger(months)||months<1||months>120)throw Error("Neveljavne amortizacijske vrednosti.");
 const base=grossCents-residualCents;
 let prev=0;
 return Array.from({length:months},(_,i)=>{
  const accumulatedCents=Math.floor((base*(i+1)+Math.floor(months/2))/months);
  const amountCents=accumulatedCents-prev;prev=accumulatedCents;
  return {month:i+1,amountCents,accumulatedCents,bookValueCents:grossCents-accumulatedCents};
 });
}
export function assetDemo({postedMonths=1,disposition="active",proceedsCents=8000,location=ASSET_LOCATIONS[0],observed=[ASSET_REFERENCE]}={}){
 if(!Number.isInteger(postedMonths)||postedMonths<0||postedMonths>3||
   !["active","writeoff","sale"].includes(disposition)||!Number.isSafeInteger(proceedsCents)||proceedsCents<0||proceedsCents>100000000000||
   (disposition==="sale"&&proceedsCents===0)||!ASSET_LOCATIONS.includes(location)||!Array.isArray(observed)||
   observed.length>100||observed.some(x=>typeof x!=="string"||!/^SYN-FA-[1-9][0-9]{0,11}$/.test(x))||
   new Set(observed).size!==observed.length)throw Error("Neveljaven demo register.");
 const grossCents=10000,residualCents=1000,schedule=depreciationSchedule(grossCents,residualCents,3);
 const accumulatedCents=postedMonths?schedule[postedMonths-1].accumulatedCents:0;
 const book=grossCents-accumulatedCents,active=disposition==="active",proceeds=disposition==="sale"?proceedsCents:0;
 const known=active?[ASSET_REFERENCE]:[];
 return {reference:ASSET_REFERENCE,location,status:active?"active":"disposed",grossCents,residualCents,accumulatedCents,
  bookValueCents:active?book:0,activeGrossCents:active?grossCents:0,activeAccumulatedCents:active?accumulatedCents:0,
  schedule:schedule.map(x=>({...x,state:x.month<=postedMonths?"posted":active?"planned":"cancelled"})),
  disposal:active?null:{proceedsCents:proceeds,bookValueAtDisposalCents:book,gainLossCents:proceeds-book},
  inventory:{matched:known.filter(x=>observed.includes(x)),missing:known.filter(x=>!observed.includes(x)),
  unregisteredObservations:observed.filter(x=>!known.includes(x))},syntheticOnly:true,postingAllowed:false};
}
