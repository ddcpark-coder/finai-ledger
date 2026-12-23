const positive=n=>Number.isSafeInteger(n)&&n>0;
const hashOK=x=>typeof x==="string"&&/^[a-f0-9]{64}$/.test(x);
export function validStrokes(strokes){
 if(!Array.isArray(strokes)||strokes.length<1||strokes.length>16)return false;
 let points=0,distance=0;
 for(const stroke of strokes){
  if(!Array.isArray(stroke)||stroke.length<2)return false;
  let previous=null;
  for(const point of stroke){
   if(!Array.isArray(point)||point.length!==2||!point.every(n=>Number.isSafeInteger(n)&&n>=0&&n<=1000)||++points>512)return false;
   if(previous)distance+=Math.abs(previous[0]-point[0])+Math.abs(previous[1]-point[1]);
   previous=point;
  }
 }
 return distance>=80;
}
export function validDocument(d,companyId,deliveryId){
 return d?.companyId===companyId&&d.deliveryId===deliveryId&&positive(companyId)&&positive(deliveryId)&&positive(d.salesOrderId)&&
  typeof d.number==="string"&&/^SYN-DN-[0-9]{1,16}$/.test(d.number)&&typeof d.date==="string"&&/^20[0-9]{2}-[0-9]{2}-[0-9]{2}$/.test(d.date)&&
  Array.isArray(d.quantities)&&d.quantities.length>=1&&d.quantities.length<=100&&d.quantities.every(q=>positive(q)&&q<=10000)&&hashOK(d.sourceFingerprint)&&
  (Object.hasOwn(d,"units")
    ?Object.keys(d).length===8&&Array.isArray(d.units)&&d.units.length===d.quantities.length&&
      d.units.includes("m²")&&Array.from(d.units).every(unit=>unit==="kos"||unit==="m²")
    :Object.keys(d).length===7);
}
export async function verifyScreenEvidence(e,d){
 if(!validDocument(d,d?.companyId,d?.deliveryId)||!e||e.format!=="finai-synthetic-screen-mark-v1"||
  !positive(e.actorId)||typeof e.recordedAt!=="string"||!/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/.test(e.recordedAt)||
  !Number.isFinite(Date.parse(e.recordedAt))||e.syntheticOnly!==true||e.receiptSigned!==false||e.qualified!==false||
  !validStrokes(e.strokes)||!hashOK(e.evidenceSha256)||Object.keys(e).length!==9||
  JSON.stringify(e.document)!==JSON.stringify(d)||!globalThis.crypto?.subtle)return false;
 const {evidenceSha256,...meta}=e;
 const digest=await crypto.subtle.digest("SHA-256",new TextEncoder().encode(JSON.stringify(meta).replaceAll("²","\\u00b2")));
 return Array.from(new Uint8Array(digest),v=>v.toString(16).padStart(2,"0")).join("")===evidenceSha256;
}
export async function buildScreenEvidencePdf(e,d){
 if(!await verifyScreenEvidence(e,d))throw Error("Invalid synthetic evidence.");
 const {PDFDocument,StandardFonts,rgb}=await import("pdf-lib");
 const pdf=await PDFDocument.create(),font=await pdf.embedFont(StandardFonts.Helvetica),bold=await pdf.embedFont(StandardFonts.HelveticaBold);
 pdf.setTitle("FinAI testna dobavnica "+d.number);
 pdf.setSubject("Synthetic screen mark only - NOT a legally or cryptographically signed PDF");
 pdf.setKeywords(["synthetic-only","proof="+e.evidenceSha256]);
 const pages=Math.ceil(d.quantities.length/25);
 for(let i=0;i<pages;i++){
  const p=pdf.addPage([595.28,841.89]);
  const text=(s,y,size=11,heavy=false)=>p.drawText(s,{x:44,y,size,font:heavy?bold:font,color:rgb(.13,.18,.27)});
  text("FinAI / TESTNA DOBAVNICA - BREZ PRAVNEGA PODPISA",800,13,true);
  text(d.number+" | Narocilo ID "+d.salesOrderId+" | "+d.date,775);
  text("Testna evidenca; ne predstavlja dejanskega prevzema.",754);
  text("Postavka / kolicina",728,12,true);
  d.quantities.slice(i*25,(i+1)*25).forEach((q,j)=>text(String(i*25+j+1)+"  /  "+q+" "+(d.units?.[i*25+j]??"kos"),706-j*18));
  text("Narisani testni znak (ni podpis kupca):",230,10,true);
  p.drawRectangle({x:44,y:130,width:250,height:90,borderColor:rgb(.55,.6,.65),borderWidth:1});
  for(const stroke of e.strokes)for(let k=1;k<stroke.length;k++){
   const point=v=>({x:49+v[0]*.24,y:135+(1000-v[1])*.08});
   p.drawLine({start:point(stroke[k-1]),end:point(stroke[k]),thickness:1.6,color:rgb(.1,.2,.4)});
  }
  text("Zabelezeno UTC: "+e.recordedAt,111,9);
  text("SHA-256 dokumenta: "+d.sourceFingerprint,93,8);
  text("SHA-256 dokazila: "+e.evidenceSha256,77,8);
  text("Brez preverjene identitete ali digitalnega podpisa. Stran "+(i+1)+"/"+pages,50,9);
 }
 return pdf.save();
}
