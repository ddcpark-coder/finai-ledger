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
 return {companyId,documentId:doc.id,units:doc.lines.map(line=>line.unit),quantities:scans[companyId].map(readQuantity)};
}
export function approveQuantities(proposal,companyId,confirmed){
 const doc=deliverySample(companyId);
 const expected=proposeQuantities(companyId);
 if(confirmed!==true||proposal?.companyId!==companyId||proposal.documentId!==doc.id||
    JSON.stringify(proposal.units)!==JSON.stringify(expected.units)||
    JSON.stringify(proposal.quantities)!==JSON.stringify(expected.quantities)||
    expected.quantities.length!==doc.lines.length||
    doc.lines.some((line,i)=>line.quantity!==expected.quantities[i]))
  throw new Error("Predlog ni potrjen ali se razlikuje od dobavnice.");
 return {...expected,reviewed:true};
}

// Input must be a tight crop of the synthetic 3-digit test slip. Keep no file,
// photo metadata or colour pixels after recognition. Reject low contrast.
export function quantityPixels(rgba){
 if(!(rgba instanceof Uint8ClampedArray)||rgba.length!==48*24*4)
  throw new Error("Napačna velikost slike.");
 const gray=Array.from({length:48*24},(_,i)=>{
  const k=i*4;
  if(rgba[k+3]!==255)throw new Error("Prosojna slika ni dovoljena.");
  return (rgba[k]*299+rgba[k+1]*587+rgba[k+2]*114)/1000;
 });
 const lo=Math.min(...gray),hi=Math.max(...gray);
 if(hi-lo<100)throw new Error("Premalo kontrasta za prepoznavo.");
 return Array.from({length:24},(_,y)=>gray.slice(y*48,y*48+48).map(x=>x<(lo+hi)/2?"1":"0").join(""));
}

// Compare in integer square centimetres. The signed document remains immutable.
export function reviewedQuantity(input,unit,target){
 const value=String(input);
 if(unit==="kos"&&target==="kos"&&/^[1-9]\d{0,2}$/.test(value))return Number(value);
 if(target==="m²"){
  if(unit==="cm²"&&/^[1-9]\d{0,6}$/.test(value))return Number(value)/10000;
  if(unit==="m²"&&/^(0|[1-9]\d{0,2})([.,]\d{1,4})?$/.test(value)){
   const [whole,part=""]=value.split(/[.,]/);
   const area=Number(whole)*10000+Number(part.padEnd(4,"0"));
   if(area>0)return area/10000;
  }
 }
 throw new Error("Preveri enoto in pozitivno količino. Pri m² so dovoljena največ štiri decimalna mesta.");
}
