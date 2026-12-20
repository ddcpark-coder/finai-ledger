import {templates,scans} from "./demoQuantityScans.mjs";
import {deliverySample} from "./demoDeliveryProof.mjs";

// Restricted to the three fixed-width digits on each demo quantity slip.
export function readQuantity(rows){
 if(!Array.isArray(rows)||rows.length!==24||rows.some(row=>typeof row!=="string"||!/^[01]{48}$/.test(row)))
  throw new Error("Napačna oblika slike.");
 let result=0;
 for(const start of [0,16,32]){
  const scores=templates.map((glyph,digit)=>{
   const errors=[-1,0,1].map(offset=>{
    let count=0;
    for(let y=0;y<24;y++)for(let x=0;x<16;x++)
     if(rows[y][start+x]!== (glyph[y+offset]?.[x]??"0"))count++;
    return count;
   });
   return {digit,error:Math.min(...errors)};
  }).sort((a,b)=>a.error-b.error);
  if(scores[0].error>8||scores[1].error-scores[0].error<10)
   throw new Error("Nejasna številka. Preglej izvirnik.");
  result=result*10+scores[0].digit;
 }
 return result;
}
export function proposeQuantities(companyId){
 const doc=deliverySample(companyId);
 return {companyId,documentId:doc.id,quantities:scans[companyId].map(readQuantity)};
}
export function approveQuantities(proposal,companyId,confirmed){
 const doc=deliverySample(companyId);
 const expected=proposeQuantities(companyId);
 if(confirmed!==true||proposal?.companyId!==companyId||proposal.documentId!==doc.id||
    JSON.stringify(proposal.quantities)!==JSON.stringify(expected.quantities)||
    expected.quantities.length!==doc.lines.length||
    doc.lines.some((line,i)=>line.quantity!==expected.quantities[i]))
  throw new Error("Predlog ni potrjen ali se razlikuje od dobavnice.");
 return {...expected,reviewed:true};
}
